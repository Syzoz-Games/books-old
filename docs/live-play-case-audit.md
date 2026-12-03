# Live Google Play edge-case audit

Read-only audit on 2026-12-03 after the sitemap-padding and nullable-install-bucket fixes. No database mutations, workflow controls, or deployment were performed.

## Actual provider observations

Six distributed pages from the published `2026-12-02_1796241521` sitemap snapshot were parsed: pages 751, 997, 10000, 44000, 88000, and 88104. They contained 307 unique identities across the sampled pages: 39 verified games, 239 explicit non-game listings, and 29 explicit RPC not-found outcomes. There were no parser errors in these requests.

The game sample included exact zero installs, absent rating/ratings count, and absent original release dates. Missing observations remained absent; update-date fallbacks were marked separately. This is bounded sampling, not proof that every listing shape is supported.

An additional five-listing probe covered Minecraft (paid price and calendar release normalization), Wild Rift (free/IAP), BGMI (missing original release with update fallback), the user's Roblox Studio example (missing rating/count and release fallback), and Google Maps (explicit non-game exclusion). All five parsed without errors.

The earlier failing pages now parse successfully after the root's fix: the verified exact install count is accepted even when Google provides no public download bucket. The parser still rejects malformed numeric types/ranges and never invents an exact count from a bucket.

## Verified display-label correction

When a full install observation explicitly has no display label but supplies an exact count, omitting `install_display` preserves any old label in the database. This can leave a stale bucket label beside a current exact count. The root approved distinguishing whole-field absence from an explicit absent label inside a verified exact reading. The parser now emits `install_display: null` only for the latter; absent whole-field data still preserves old values. The three live low-install packages were rechecked and emit counts 0/3/0 with null labels. Parser/discovery tests pass (32 tests); the writer audit agent is independently checking host clear/preserve behavior with temporary tables. No database mutation or deployment was performed by this agent.
