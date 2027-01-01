-- AISU Requirements Update Migration (2026-12-19)
-- Safe, additive migration preserving all existing records.

-- 1. Founder protection, session revocation, temporary lock on users
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS is_founder TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS session_version INT NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS locked_until DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS security_access TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS must_change_password TINYINT(1) NOT NULL DEFAULT 0;

-- 2. Deleted designations table (so static + custom deleted designations stay deleted)
CREATE TABLE IF NOT EXISTS designation_deleted (
    _id        VARCHAR(64)  PRIMARY KEY,
    level      VARCHAR(64)  NOT NULL,
    title      VARCHAR(255) NOT NULL,
    deleted_by VARCHAR(64)  DEFAULT NULL,
    deleted_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uidx_dd_level_title (level, title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Complaints enhancements (Petitions integration + Admin offline entry)
ALTER TABLE complaints
    ADD COLUMN IF NOT EXISTS classification VARCHAR(40) NOT NULL DEFAULT 'General Complaint',
    ADD COLUMN IF NOT EXISTS subject VARCHAR(255) DEFAULT '',
    ADD COLUMN IF NOT EXISTS source VARCHAR(64) NOT NULL DEFAULT 'Website',
    ADD COLUMN IF NOT EXISTS date_received DATE DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS entry_channel VARCHAR(24) NOT NULL DEFAULT 'user',
    ADD COLUMN IF NOT EXISTS entered_by VARCHAR(64) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS entered_by_name VARCHAR(255) DEFAULT '',
    ADD COLUMN IF NOT EXISTS entered_by_role VARCHAR(32) DEFAULT '',
    ADD COLUMN IF NOT EXISTS demands LONGTEXT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS petition_ref VARCHAR(64) DEFAULT '';

-- 4. Security Operations tables (login attempts + detected security events)
CREATE TABLE IF NOT EXISTS login_attempts (
    _id                VARCHAR(64)  PRIMARY KEY,
    account_identifier VARCHAR(255) NOT NULL DEFAULT '',
    user_id            VARCHAR(64)  DEFAULT NULL,
    ip_address         VARCHAR(64)  NOT NULL DEFAULT '',
    success            TINYINT(1)   NOT NULL DEFAULT 0,
    designation        VARCHAR(128) DEFAULT '',
    org_level          VARCHAR(64)  DEFAULT '',
    reason             VARCHAR(255) DEFAULT '',
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_la_ident_time (account_identifier, created_at),
    KEY idx_la_ip_time (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS security_events (
    _id                VARCHAR(64)  PRIMARY KEY,
    event_id           VARCHAR(32)  NOT NULL,
    user_id            VARCHAR(64)  DEFAULT NULL,
    account_identifier VARCHAR(255) NOT NULL DEFAULT '',
    ip_address         VARCHAR(64)  NOT NULL DEFAULT '',
    event_type         VARCHAR(64)  NOT NULL DEFAULT '',
    attempted_action   VARCHAR(255) NOT NULL DEFAULT '',
    designation        VARCHAR(128) DEFAULT '',
    org_level          VARCHAR(64)  DEFAULT '',
    severity           VARCHAR(20)  NOT NULL DEFAULT 'medium',
    status             VARCHAR(24)  NOT NULL DEFAULT 'open',
    action_taken       VARCHAR(255) DEFAULT '',
    details            TEXT         DEFAULT NULL,
    reviewed_by        VARCHAR(64)  DEFAULT NULL,
    reviewed_by_name   VARCHAR(255) DEFAULT '',
    reviewed_at        DATETIME     DEFAULT NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uidx_se_event_id (event_id),
    KEY idx_se_type (event_type),
    KEY idx_se_status (status),
    KEY idx_se_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. User linking on internships & affiliations (for authenticated submissions)
ALTER TABLE internships
    ADD COLUMN IF NOT EXISTS user_id VARCHAR(64) DEFAULT NULL;
ALTER TABLE affiliations
    ADD COLUMN IF NOT EXISTS user_id VARCHAR(64) DEFAULT NULL;
