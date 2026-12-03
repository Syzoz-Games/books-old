# Site query audit — 2026-12-03

Candidate changes (not deployed by audit agent):

- `host/developer.php`: remove global FTS candidate population from an already indexed exact-developer/platform query. Literal title/package matching, all three sorts, counts and pagination are unchanged.
- `host/title-page.php`: optional validated availability filter applied consistently to index probes, boundary counts and final title bands. Default remains `all`, preserving existing callers.
- `host/browse.php`: availability no longer disables indexed title/most-rated/installs pagination; zero-count requests skip page probing. Other selective filters still use existing paths.

## Validation

Read-only PHP integration against the live canonical MariaDB, with a per-statement timeout and at most100 returned cards. No schema changes, production deploy, rebuilds, or catalog writes.

`host/developer-query-test.php`:24 combinations across Android/Steam, four search strings and three sorts matched existing output exactly. Broad term `game` previously spent2.1–3.5seconds populating unrelated global candidates before returning no developer matches; candidate1.2–1.8ms. Ordinary developer reads stayed2–4ms.

`host/site-query-test.php`: six representative requests matched complete response fields, ordered cards, totals and page metadata. Duplicate package check passed.

| Request | Existing | Candidate |
| --- | ---: | ---: |
| Mobile removed title |6160ms|373ms|
| Mobile live title descending page2 |5799ms|588ms|
| Mobile removed most-rated |4698ms|872ms|
| Mobile live installs page2 |4913ms|473ms|
| Mobile unfiltered title |338ms|344ms|

Empty Steam removed results initially caused an unnecessary indexed probe; zero-count shortcut fixed this and passed targeted parity at~1ms. Timings are individual warm/cold observations, not concurrent-load guarantees.

## Remaining limitation

General exhaustive substring search still materializes all matching FTS IDs plus pending IDs into a MariaDB temporary candidate table, with PHP buffers of1000IDs. It does not load all game documents, but common words can require substantial total query work. MCP has a separate explicitly capped candidate pool; that truncation must not silently replace exhaustive website search. No broader search-index redesign was made in this audit.
