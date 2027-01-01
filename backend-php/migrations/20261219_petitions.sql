-- Migration: petitions + petition_supports tables (safe, non-destructive)
CREATE TABLE IF NOT EXISTS petitions (
    _id               VARCHAR(64) PRIMARY KEY,
    petition_id       VARCHAR(32) DEFAULT '',
    reference_no      VARCHAR(32) DEFAULT '',
    user_id           VARCHAR(64) DEFAULT '',
    title             VARCHAR(255) NOT NULL DEFAULT '',
    description       TEXT,
    category          VARCHAR(64) DEFAULT 'other',
    state             VARCHAR(64) DEFAULT '',
    district          VARCHAR(64) DEFAULT '',
    institution_name  VARCHAR(255) DEFAULT '',
    is_anonymous      TINYINT(1) NOT NULL DEFAULT 0,
    petitioner_name   VARCHAR(255) DEFAULT '',
    petitioner_email  VARCHAR(255) DEFAULT '',
    petitioner_mobile VARCHAR(20) DEFAULT '',
    demands           TEXT,
    status            VARCHAR(32) NOT NULL DEFAULT 'open',
    support_count     INT NOT NULL DEFAULT 0,
    admin_response    TEXT,
    created_at        DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS petition_supports (
    _id          VARCHAR(64) PRIMARY KEY,
    petition_id  VARCHAR(64) NOT NULL,
    user_id      VARCHAR(64) NOT NULL,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
