# Pipeline concurrency audit — 2026-12-03

## Verified

`host/pipeline-concurrency-test.php` loads the actual candidate claim/receipt functions and rewrites their SQL references to an isolated `verify_concurrency_*` namespace. Its source check refuses unmapped SQL table references or unexpected includes. It also extracts the candidate shared facet resolver and directs it to an isolated dictionary. No production control, game, metric, history or facet rows are mutated.

The host run used **60 logical workers through eight concurrent PHP/database connections**, 120 batches and 6,000 synthetic games. It verified:

- disjoint batch allocation and exactly one committed effect per game;
- exact replay returning the saved receipt without repeating writes;
- expired-lease reclamation and rejection of the original token;
- rollback of an injected failure after a database effect;
- concurrent resolution of 20 existing and five new shared facet labels, with opposite provider input orders and exactly 25 dictionary identities;
- unchanged production active-cycle and maximum-game-ID boundaries before/after the fixture.

All passed. The final combined run took **0.535 seconds**, with batch-plus-replay latency median **21.2 ms**, p95 **45.6 ms**, maximum **90.7 ms**. Maximum measured PHP worker allocation was **2 MiB**. These are a small isolated fixture's observations, not full canonical-writer, internet/provider, or 60-simultaneous-session capacity claims. Test tables are dropped in `finally`.

Tested claim source SHA256: `8f2d4731d78a7397c7dd0ab7bf324bdfeb1838422b2813c47e448253247c6aee`.

## Query plans and findings

The pending-lease query uses the intended `pending_claim` range index. Initial Steam allocation uses the games primary key and filters platform while scanning to the first Windows ID (1,313,704 in the observed catalog). The bounded 50-ID read measured **454.8 ms** for the first Steam page versus **1.1 ms** for the first mobile page. Later Steam allocations resume beyond that initial gap. A compact `(platform,id)` index could reduce this one-time startup scan, but none was added during this audit; index storage and other query needs should be considered before adding it.

The shared facet dictionary formerly used `INSERT ... ON DUPLICATE KEY UPDATE` on every existing label in provider order, creating unnecessary exclusive locks and possible reverse-order deadlocks. This was reported to the writer agent, who replaced it with deterministic label lookup/insertion; the combined fixture above verified that candidate helper.

The run authorization/control lock order had an inversion (`run -> control` in a claim request versus `control -> run` when rotating a dispatch). This was reported to the controller agent. Its final locking identity check is safe for the inspected worker protocol because those operations write only transactional MariaDB data; indexing and provider I/O are outside that protocol.

`host/pipeline-auth-race-test.php` verified the corrected actual authorization, registration and claim functions using two independent connections and isolated `verify_concurrency_fence_*` tables. Connection A performs nonlocking preauthorization; B rotates the dispatch ticket and commits; A writes a fixture effect, then its final current locking authorization rejects the stale identity and rolls the effect back. A second test pauses the cycle between preauthorization and final authorization and likewise proves rollback. A normal authenticated claim passes the fence and commits. All three passed on the host; rotation case took 82.25 ms. Tested run source SHA256: `c8c059024f779056520b33f138985144199b0523544d500762e342a88c94e04b`. This is an identity-fence race proof, not a full worker load test. Cleanup removed all fixture tables.

## Remaining checks

- Full canonical writes under representative concurrency, including media/history and generation-row contention, still need an integration run. The fixture does not establish that throughput.
- Completed pipeline batch/page/receipt tables have no retention policy in the inspected version. Repeated full loops will retain tens of thousands of operational batch rows per cycle. Root was notified to add bounded completed-cycle cleanup while preserving active work and the latest real ownership-source completion used by daily reuse.
- No production deployment, workflow dispatch, collector restart, or existing-table schema change was performed by this audit.
