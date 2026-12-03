# Steam live response verification

Read-only source probes on 2026-12-03; no production database writes, workflow controls or deployment by this agent.

## Reproduced defects and fixes

1. Actual unavailable StoreBrowse records for AppIDs 480, 4 and 7 retain the requested `id` but return `appid: 0`, `success: 15`, `visible: false` and an empty name. The old neutral-outcome classifier rejected that documented-by-observation sentinel as a mismatched identity. It now accepts `appid: 0` only for an explicitly unsuccessful response with the exact requested `id`. Successful objects and nonzero mismatched identities remain rejected. This is a deferred/unavailable observation, never proof that the game was globally removed.
2. Released StoreBrowse records omit protobuf `is_coming_soon: false`. The host previously received no release-state update. The bounded supplemental request now extracts both explicit free/paid and release status from the same matched appdetails response, reusing `steam_releases.release_fields`. A null/unparseable date is omitted, not converted into a clear. The same bounded two-request pool is shared by discovery, refresh and ranking resolution. Legacy `store_free_status` keeps its boolean API.
3. Querying past the current result tail returns `metadata: {total_matching_records: 203310, start: 203400, count: 0}` with no `store_items`. The parser previously rejected this. It now accepts that exact verified empty-tail shape only when start is at/after the current total and the metadata confirms the requested offset and zero count. Missing items inside the result range still fail. This allows a fixed cycle manifest to finish if the live source shrinks.

## Evidence

- A bounded 43-identity sample covered Dota 2, Counter-Strike 2, Portal 2, Rocket League, PUBG, paid older games, zero-review Jagged Alliance 2 Gold, and undated upcoming Critias Empire. The normal Windows games parsed; the unavailable sentinel cases were reproduced separately.
- Actual combined appdetails observations: Dota 2 free/released/date July 9, 2013; Portal 2 paid/released/date April 18, 2011; Critias Empire paid/upcoming with `Coming soon` and no invented timestamp.
- Actual final Query page returned 10 rows at offset 203300; the next out-of-range page now parses as empty with the source's confirmed total.
- `test_pipeline_steam_status.py`: ten regressions cover explicit status, one-request reuse, unknown dates, zero sentinel, identity mismatch, failed requests, sparse observations, refresh/discovery propagation, request-pool validation, and empty tail proof.
- Existing Steam/parser/enrichment/job tests passed; full suite passed 185 tests at the preceding checkpoint (eight portal HTTP fixture tests skipped without their isolated auth setup). Root should rerun the combined suite after all concurrent edits.

## Integration boundaries

`jobs.py` must construct `ListingStatus(store_listing_status)`; those import/context substitutions were made before ownership transferred to `live_recovery_cases`. The host writer agent owns accepting an explicit coming-soon flag without a known release timestamp. `/tmp/steam-live-status-payload.json` contains the three actual source observations for that agent's isolated writer validation.

Supplemental network observations remain bounded and optional. A failed or timed-out request preserves prior fields rather than guessing paid/released state. This sample is not a certification of every Steam response or of the production stage; an actual Steam workflow cycle remains required.
