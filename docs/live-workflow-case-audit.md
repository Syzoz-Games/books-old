# Live workflow case audit

Read-only audit on 2026-12-03. No dispatch, cancellation, deployment, or database writes were performed by this agent.

## Actual run evidence

- Run `47160459226` failed at sitemap download because the new URL lacked Google's five-digit page padding; the shared URL builder fix is already published.
- Run `47161592168` had eight failed Play workers before the parent cancelled the remaining workers. Each inspected failure was `PendingWork: 1 discovery identities unresolved`, after successful earlier page receipts.
- Four additional failure traces independently checked here were worker 41 after page 1001, worker 32 after page 692, worker 5 after page 1925, and worker 9 after page 729. Their next assigned pages are 1061, 752, 1985, and 789.
- Re-fetched those four real sitemap pages (197 identities total) using the current parser: all completed with `errors={}`. Each contained one listing with a valid exact install count but no public floor: `com.myxznskr.gp`=0, `com.wishes23games.golivebattles`=7, `com.gameroad.wrongreaped`=18, `com.fm.brooktopia.lifesimulator.games`=0. This confirms the optional-floor fix covers the remaining observed failures, rather than assuming all red jobs had one cause.
- Successful local parsing is not evidence of a successful complete live cycle. The latest observed GitHub state during this audit still showed the cancelled second run; the parent is coordinating the next run.

## Wiring checked

- Both runnable workflows use 60 matrix slots and the versioned restricted SSH protocol. Required token/key values remain secret; no values were inspected or printed.
- Steam prepare uploads both `pipeline-plan.json` and `pipeline-rankings/plan.json`, retaining their common root. Workers and finalizer restore that same layout. Ranking part artifacts restore directly to `pipeline-rankings/worker-N.json`.
- Play and Steam prepare/finalize import the stdlib-only job graph; only Steam workers install the public-build client dependency. Live Play preparation already established actual runner import, SSH and host run-binding compatibility.
- Finalization checks canonical discovery/status receipts, not just a green job. Steam additionally requires all ranking parts before publication.
- A worker which leaves discovery pending currently does not reach its ranking upload/refresh phase. The recovery agent owns the approved starvation correction and tests. Ranking artifact collection must remain bounded and earlier than the ownership lane.
- The Steam agent's new ListingStatus integration and recovery-agent jobs changes were explicitly coordinated to avoid concurrent ownership conflicts.

## Limits

No actual Steam workflow has run yet, and this audit does not prove fresh-runner Steam dependencies or full Play → Steam → Indexing completion. Parent must verify those against real runs. Generic provider failures and unresolved new identities remain retryable, not evidence of removal or permission to erase data.
