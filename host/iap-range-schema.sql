-- Add first; complete the bounded copy before switching all readers/writers.
-- No range text is added to catalog_cards or catalog_games.
ALTER TABLE game_commerce ADD COLUMN IF NOT EXISTS iap_range TEXT NULL;
