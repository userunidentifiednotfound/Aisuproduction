-- Migration: add suspension tracking columns and news visibility columns
-- Safe, additive migration. If a column already exists, MySQL returns a warning/error;
-- skip that statement and continue with the rest.

ALTER TABLE primary_members
    ADD COLUMN suspended_until DATE DEFAULT NULL,
    ADD COLUMN suspended_days INT DEFAULT NULL,
    ADD COLUMN suspended_by VARCHAR(64) DEFAULT '',
    ADD COLUMN suspended_at DATETIME DEFAULT NULL;

ALTER TABLE news
    ADD COLUMN is_public TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN publish_at DATETIME DEFAULT NULL,
    ADD COLUMN unpublish_at DATETIME DEFAULT NULL;
