-- Existing game_market_ratings.market_code index covers regional lookups.
-- Cover the separate authoritative US score source without scanning all metrics.
SET SESSION lock_wait_timeout=5;
ALTER TABLE game_metrics ADD INDEX IF NOT EXISTS country_rating_lookup
 (rating_source,rating_scope,rating,rating_checked_at,game_id), ALGORITHM=INPLACE, LOCK=NONE;
