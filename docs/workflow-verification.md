# Workflow and job wiring verification

Verified candidate files on 2026-12-03. No GitHub dispatch, push, host deployment, or collector restart performed by this verification agent.

## Fixed defects

- Failed-job reruns previously requested artifacts for a new `run_attempt` although successful preparation had not rerun. Plans and ranking parts now have run-ID-stable names; producer uploads replace their own artifacts. Plans remain fenced to the exact cycle/provider/run/commit and may only come from the current or an earlier attempt of that same run. Every job binds its current attempt at entry. The host independently rejects stale attempts.
- The host-issued dispatch ticket previously appeared in workflow-wide environment logging before masking. Each job now reads the event payload in its first Python step, validates the ticket, registers the GitHub mask, then writes it to the next-step environment. Artifacts contain no ticket.
- Steam ranking fetches previously had no aggregate deadline and ran after the potentially hours-long ownership lane. They now run first, propagate a deadline to every ranking request, and reserve 120 seconds before the worker deadline. Preparation ranking requests share a 15-minute budget; finalization has a 25-minute budget.
- A finalizer retry after a lost successful acknowledgement unnecessarily recollected already-published rankings. It now exits successfully when canonical stage receipts already prove completion.
- Finalization previously looked up every ranked identity in 50-item SSH calls. It now uses `ranking-known` for 1,000 identities and resolves only missing identities in 50-item provider batches. Tests prove 2,050 identities require three existence lookups and only the missing ID is fetched.
- Wired the bounded Steam free/paid fallback and closes its executor after a worker finishes or raises.

## Evidence

`python -m unittest test_pipeline_jobs -q`: 11 tests passed. Coverage includes all 60 disjoint discovery partitions, host completion gates, rerun provenance, artifact/masking YAML contracts, ranking-before-ownership deadlines, deadline propagation into network fetches, batched identity lookup, and completion acknowledgement retries. Both workflow YAML files parse successfully with exact 60-slot matrices and `max-parallel: 60`.

Read-only Steam source probes returned 5,775 wishlist positions, 413 new-release positions, and 9,929 top-seller positions. These are observations at audit time, not hardcoded limits.

Artifact replacement and run-ID stability follow the documented [upload-artifact overwrite option](https://github.com/actions/upload-artifact) and [GitHub runner variable semantics](https://docs.github.com/en/actions/reference/workflows-and-actions/variables). Actual GitHub execution and failed-job rerun validation remain part of the root agent's integration rollout.

## Retirement inventory

Replace the four production-loop workflows: `play-discovery.yml`, `play-history.yml`, `admin-steam.yml`, `steam-rankings.yml`.

Also retire old writer entry points `collect.yml`, `repair-catalog-metadata.yml`, `steam-release-status.yml`, and `sync-steam-manifest.yml` so manual dispatch cannot target the deleted storage. For exactly two runnable workflows, archive all other legacy YAML files outside `.github/workflows` (for example `docs/retired-workflows/`), retaining their source/history without exposing a dispatch entry point. This audit did not remove these files.

Only `catalog-google-play.yml` and `catalog-steam.yml` should remain runnable after cutover. The host remains responsible for the ordered Play → Steam → completed finite index → next-cycle transition.
