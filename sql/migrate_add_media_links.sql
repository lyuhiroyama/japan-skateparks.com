-- Migration: add media_links TEXT column to skateparks for the
-- "Media & Links" / メディア section (YouTube, Instagram, articles, etc.).
-- Storage format: one link per line, "Label | URL". URL-only lines also work.
-- Safe to re-run: uses information_schema check so it won't error if the
-- column already exists.
-- Run: mysql -u root -p japan_skateparks < sql/migrate_add_media_links.sql

USE japan_skateparks;

SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = 'skateparks'
      AND COLUMN_NAME  = 'media_links'
);

SET @sql := IF(@col_exists = 0,
    'ALTER TABLE skateparks ADD COLUMN media_links TEXT AFTER image_url',
    'SELECT "media_links column already exists, skipping" AS info'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
