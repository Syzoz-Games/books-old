# AppStoreSpy release-date priority

Google Play workers verify the listing and collect its normal metadata and metrics.
For the release date, they first try the identity-matched AppStoreSpy public page:

`https://appstorespy.com/android-google-play/{package}-trends-revenue-statistics-downloads-ratings`

The only accepted date is `__NEXT_DATA__.props.pageProps.data.app.released`, with
an exact `app.id` match. Update dates, JSON-LD without a matching app record,
login pages, missing dates, invalid dates and future dates are not substitutes.

Priority:

1. AppStoreSpy release date, including an earlier beta date when preserved there.
2. Existing Google Play US/preferred-country release-date comparison.
3. Existing resumable all-region search, which also tries AppStoreSpy first.
4. Existing earliest saved chart observation, then update-date fallback.

AppStoreSpy is a third-party reported date, not proof of first worldwide release.
For example, it reports 2017 for Chess for Android despite the developer's 2008
launch. No game-specific exceptions are applied. This priority is an explicit
owner choice; do not relabel this data as independently confirmed by Google.

The job shares at most 50 AppStoreSpy connections across all its bulk lanes.
Each optional lookup has a five-second network timeout; batches spend at most
12 seconds before falling back. Successful dates are cached for six hours,
verified missing dates for five minutes, with at most 4,096 entries per job.
HTTP 403/429 starts a one-minute job-wide cooldown. Failures do not fail valid
Google Play observations or change game availability.

The canonical timestamp remains `games.store_release_ts`/resolved `release_ts`.
The keyed `play_release_sources` table records AppStoreSpy provenance. A fresh
AppStoreSpy observation can correct the stored date in either direction. Later
Google Play website/region observations and failed optional lookups preserve it.
The existing timestamp fences and missing-field preservation still apply.

Deployment order: create the additive provenance table using
`host/appstorespy-release-schema.sql`, then deploy the changed host writer,
regional receiver and reader, then run the new GitHub workers. No games-table
rebuild is required. The single-game workflow is read-only and does not resume
the loop or apply its artifact to production.

Validation: unit tests cover parser identity, date precedence, unchanged Play
metrics, bad/missing/blocked sources, cache/cooldown and regional queue behavior.
Isolated MariaDB tests cover provenance, corrections, website fallback protection,
stale observations, replay receipts, and the normal envelope/read path.
