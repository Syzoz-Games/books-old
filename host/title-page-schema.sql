-- Bounded alphabetical pagination. Full title is retained and remains the final sort key.
ALTER TABLE games
 ADD COLUMN IF NOT EXISTS title_sort VARCHAR(191) GENERATED ALWAYS AS (LEFT(title,191)) VIRTUAL, ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE games
 ADD INDEX IF NOT EXISTS title_page (title_sort,package),
 ADD INDEX IF NOT EXISTS platform_title_page (platform,title_sort,package),
 ALGORITHM=INPLACE, LOCK=NONE;
