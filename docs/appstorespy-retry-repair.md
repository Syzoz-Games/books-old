# AppStoreSpy missing-date retry repair — 2026-12-05

Robo Defense FREE (`com.magicwach.rdefense_free`, game 727923) was successfully
processed in cycle-50 batch 100361, but no preferred release date was saved.
Its Google country search had already completed before AppStoreSpy integration.
The original optional lookup collapsed missing dates, HTTP errors, timeouts,
cooldown and budget expiry into an empty date mapping. The exact historical
network failure cannot be reconstructed from its aggregate logs.

The corrected lookup retains the date mapping and supplies an explicit outcome
for every requested identity: found, verified missing, or retry with a reason.
Network/HTTP failures, malformed or wrong-identity pages, cooldown and expired
budgets are retryable, never negative-cached as verified absence.

`play_appstorespy_checks` persists this evidence independently of the old Google
region cursor. Bulk workers attach the evidence to their normal canonical update;
the existing release-search lane prioritizes due preferred-source retries before
regional work. It also records preferred-source evidence from regional searches.
A failed dedicated retry remains pending for the next cycle; missing and found
checks finish. Cached/stale evidence cannot erase newer evidence or spin forever
within a cycle. Existing fallback dates remain usable until a preferred date is
successfully fetched. No additional GitHub workflow or runner is introduced.

The one-time backfill inserted 364,604 pending checks for live mobile games with
no saved AppStoreSpy provenance. Existing dates and completed country evidence
were preserved. These checks are due after cycle 50, during the next normal
Google Play cycle. Steam cycle 50 remained running and unpaused.

Robo Defense was re-fetched with the production parser and saved using the same
new outcome writer under the normal writer lock. The website detail reader
returned `Aug 22, 2017`, timestamp `1503360000`, basis `store`, source
`appstorespy`. Only the preferred date/evidence and catalog generation changed;
installs, ratings, media and install history were not refreshed by this repair.

Validation: 150 Python tests, six isolated PHP/MariaDB tests, PHP syntax checks
and exact deployed-file verification. Regressions cover distinct failure/missing
outcomes, timeout-then-success, bulk evidence alongside a Google fallback,
completed country search independence, next-cycle retries, stale/replay safety,
preferred-source replacement and the canonical website detail read path.

Deployment backup:
`/home/syzondmr/catalog-pipeline-release/appstorespy-retry-1796479501`.
It includes pre-change runtime files and Robo Defense's pre-repair record and
actual parsed provider observation. The pending backfill is not a claim that all
364,604 games have already been checked successfully.
