-- Migration: add the "Defunct" tag for skateparks that are no longer
-- operating (closed permanently / decommissioned / abandoned).
-- Safe to re-run: INSERT IGNORE skips if the slug is already present.
-- Run: mysql -u root -p japan_skateparks < sql/migrate_add_defunct_tag.sql

USE japan_skateparks;

INSERT IGNORE INTO tags (name, slug) VALUES ('Defunct', 'defunct');
