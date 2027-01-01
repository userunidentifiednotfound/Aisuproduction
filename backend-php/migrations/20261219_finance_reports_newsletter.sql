-- Migration: finance ledger + newsletter broadcast queue (safe, additive)
-- Only creates new tables; existing data is not changed.

CREATE TABLE IF NOT EXISTS finance_entries (
    _id              VARCHAR(64) PRIMARY KEY,
    entry_type       VARCHAR(16)  NOT NULL DEFAULT 'expense',
    category         VARCHAR(80)  NOT NULL DEFAULT 'General',
    title            VARCHAR(255) NOT NULL DEFAULT '',
    amount           DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    entry_date       DATE         NOT NULL,
    reference        VARCHAR(120) NOT NULL DEFAULT '',
    notes            TEXT         DEFAULT NULL,
    created_by       VARCHAR(64)  NOT NULL DEFAULT '',
    created_by_name  VARCHAR(255) NOT NULL DEFAULT '',
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     DEFAULT NULL,
    KEY idx_fe_type (entry_type),
    KEY idx_fe_date (entry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_broadcasts (
    _id              VARCHAR(64) PRIMARY KEY,
    subject          VARCHAR(255) NOT NULL DEFAULT '',
    body             MEDIUMTEXT   NOT NULL,
    status           VARCHAR(24)  NOT NULL DEFAULT 'draft',
    total_recipients INT          NOT NULL DEFAULT 0,
    sent_count       INT          NOT NULL DEFAULT 0,
    failed_count     INT          NOT NULL DEFAULT 0,
    created_by       VARCHAR(64)  NOT NULL DEFAULT '',
    created_by_name  VARCHAR(255) NOT NULL DEFAULT '',
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at     DATETIME     DEFAULT NULL,
    KEY idx_nb_status (status),
    KEY idx_nb_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_broadcast_recipients (
    _id           VARCHAR(64) PRIMARY KEY,
    broadcast_id  VARCHAR(64) NOT NULL,
    email         VARCHAR(255) NOT NULL,
    name          VARCHAR(255) NOT NULL DEFAULT '',
    status        VARCHAR(16) NOT NULL DEFAULT 'pending',
    error         VARCHAR(500) NOT NULL DEFAULT '',
    sent_at       DATETIME    DEFAULT NULL,
    created_at    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uidx_nbr_broadcast_email (broadcast_id, email),
    KEY idx_nbr_broadcast_status (broadcast_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
