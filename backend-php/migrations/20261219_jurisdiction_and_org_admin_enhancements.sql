-- AISU Jurisdiction Mapping, State Codes & Organization Admin Enhancements (2026-12-19)
-- Safe, additive migration: preserves all existing records, IDs, and historical references.

-- 1. Structured Jurisdiction Mapping Hierarchy: State -> District -> Mandal -> Village -> Institute (colleges)
CREATE TABLE IF NOT EXISTS geo_states (
    _id        VARCHAR(64)  PRIMARY KEY,
    name       VARCHAR(128) NOT NULL,
    code       VARCHAR(10)  NOT NULL,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    created_by VARCHAR(64)  DEFAULT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     DEFAULT NULL,
    UNIQUE KEY uidx_geo_states_name (name),
    UNIQUE KEY uidx_geo_states_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS geo_districts (
    _id        VARCHAR(64)  PRIMARY KEY,
    state_id   VARCHAR(64)  NOT NULL,
    name       VARCHAR(128) NOT NULL,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    created_by VARCHAR(64)  DEFAULT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     DEFAULT NULL,
    UNIQUE KEY uidx_geo_districts_state_name (state_id, name),
    KEY idx_geo_districts_state (state_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS geo_mandals (
    _id         VARCHAR(64)  PRIMARY KEY,
    state_id    VARCHAR(64)  NOT NULL,
    district_id VARCHAR(64)  NOT NULL,
    name        VARCHAR(128) NOT NULL,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_by  VARCHAR(64)  DEFAULT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     DEFAULT NULL,
    UNIQUE KEY uidx_geo_mandals_district_name (district_id, name),
    KEY idx_geo_mandals_district (district_id),
    KEY idx_geo_mandals_state (state_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS geo_villages (
    _id         VARCHAR(64)  PRIMARY KEY,
    state_id    VARCHAR(64)  NOT NULL,
    district_id VARCHAR(64)  NOT NULL,
    mandal_id   VARCHAR(64)  NOT NULL,
    name        VARCHAR(128) NOT NULL,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_by  VARCHAR(64)  DEFAULT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     DEFAULT NULL,
    UNIQUE KEY uidx_geo_villages_mandal_name (mandal_id, name),
    KEY idx_geo_villages_mandal (mandal_id),
    KEY idx_geo_villages_district (district_id),
    KEY idx_geo_villages_state (state_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS state_code_audit (
    _id             VARCHAR(64)  PRIMARY KEY,
    state_id        VARCHAR(64)  DEFAULT NULL,
    state_name      VARCHAR(128) NOT NULL DEFAULT '',
    old_code        VARCHAR(10)  NOT NULL DEFAULT '',
    new_code        VARCHAR(10)  NOT NULL DEFAULT '',
    reason          VARCHAR(255) DEFAULT '',
    changed_by      VARCHAR(64)  DEFAULT NULL,
    changed_by_name VARCHAR(255) DEFAULT '',
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_sca_state (state_id),
    KEY idx_sca_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Approval Audit Log & Team Promotion Requests
CREATE TABLE IF NOT EXISTS approval_audit_log (
    _id          VARCHAR(64)  PRIMARY KEY,
    request_type VARCHAR(64)  NOT NULL,
    request_id   VARCHAR(64)  NOT NULL,
    action       VARCHAR(32)  NOT NULL,
    actor_id     VARCHAR(64)  DEFAULT NULL,
    actor_name   VARCHAR(255) DEFAULT '',
    actor_role   VARCHAR(32)  DEFAULT '',
    comment      TEXT         DEFAULT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_aal_type_id (request_type, request_id),
    KEY idx_aal_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS promotion_requests (
    _id                      VARCHAR(64)  PRIMARY KEY,
    member_id                VARCHAR(64)  NOT NULL DEFAULT '',
    member_internal_id       VARCHAR(64)  NOT NULL DEFAULT '',
    member_name              VARCHAR(255) NOT NULL DEFAULT '',
    action_type              VARCHAR(32)  NOT NULL DEFAULT 'promote',
    old_role                 VARCHAR(64)  DEFAULT '',
    new_role                 VARCHAR(64)  DEFAULT '',
    old_level                VARCHAR(64)  DEFAULT '',
    new_level                VARCHAR(64)  DEFAULT '',
    old_designation          VARCHAR(255) DEFAULT '',
    new_designation          VARCHAR(255) DEFAULT '',
    state                    VARCHAR(128) DEFAULT '',
    district                 VARCHAR(128) DEFAULT '',
    mandal                   VARCHAR(128) DEFAULT '',
    village                  VARCHAR(128) DEFAULT '',
    institution              VARCHAR(255) DEFAULT '',
    requested_by             VARCHAR(64)  DEFAULT NULL,
    requested_by_name        VARCHAR(255) DEFAULT '',
    requested_by_designation VARCHAR(255) DEFAULT '',
    requested_by_level       VARCHAR(64)  DEFAULT '',
    note                     TEXT         DEFAULT NULL,
    status                   VARCHAR(32)  NOT NULL DEFAULT 'pending',
    reviewed_by              VARCHAR(64)  DEFAULT NULL,
    reviewed_by_name         VARCHAR(255) DEFAULT '',
    reviewed_at              DATETIME     DEFAULT NULL,
    review_comment           TEXT         DEFAULT NULL,
    created_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pr_status (status),
    KEY idx_pr_reqby (requested_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Extend existing tables with jurisdiction, issuer, and approval-workflow columns
ALTER TABLE colleges
    ADD COLUMN IF NOT EXISTS state_id    VARCHAR(64)  DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS district_id VARCHAR(64)  DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS mandal_id   VARCHAR(64)  DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS village_id  VARCHAR(64)  DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS mandal      VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS village     VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS is_active   TINYINT(1)   NOT NULL DEFAULT 1;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS mandal  VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS village VARCHAR(128) DEFAULT '';

ALTER TABLE primary_members
    ADD COLUMN IF NOT EXISTS mandal      VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS village     VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS institution VARCHAR(255) DEFAULT '';

ALTER TABLE student_members
    ADD COLUMN IF NOT EXISTS mandal  VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS village VARCHAR(128) DEFAULT '';

ALTER TABLE complaints
    ADD COLUMN IF NOT EXISTS mandal  VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS village VARCHAR(128) DEFAULT '';

ALTER TABLE events
    ADD COLUMN IF NOT EXISTS state                  VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS district               VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS mandal                 VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS village                VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS institution            VARCHAR(255) DEFAULT '',
    ADD COLUMN IF NOT EXISTS rejection_reason       TEXT         DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS changes_requested_note TEXT         DEFAULT NULL;

ALTER TABLE competitions
    ADD COLUMN IF NOT EXISTS approval_status        VARCHAR(32)  NOT NULL DEFAULT 'approved',
    ADD COLUMN IF NOT EXISTS submitted_by_name      VARCHAR(255) DEFAULT '',
    ADD COLUMN IF NOT EXISTS approved_by            VARCHAR(64)  DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS approved_by_name       VARCHAR(255) DEFAULT '',
    ADD COLUMN IF NOT EXISTS approved_at            DATETIME     DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS rejection_reason       TEXT         DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS changes_requested_note TEXT         DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS state                  VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS district               VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS mandal                 VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS village                VARCHAR(128) DEFAULT '';

ALTER TABLE internship_programs
    ADD COLUMN IF NOT EXISTS state                  VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS district               VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS mandal                 VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS village                VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS approved_by_name       VARCHAR(255) DEFAULT '',
    ADD COLUMN IF NOT EXISTS changes_requested_note TEXT         DEFAULT NULL;

ALTER TABLE internships
    ADD COLUMN IF NOT EXISTS pending_program_id VARCHAR(64) DEFAULT '',
    ADD COLUMN IF NOT EXISTS mapping_status     VARCHAR(32) DEFAULT '';

ALTER TABLE certificates
    ADD COLUMN IF NOT EXISTS issued_by_designation VARCHAR(255) DEFAULT '',
    ADD COLUMN IF NOT EXISTS issued_by_level       VARCHAR(64)  DEFAULT '',
    ADD COLUMN IF NOT EXISTS issued_by_state       VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS issued_by_district    VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS issued_by_mandal      VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS issued_by_village     VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS approved_by           VARCHAR(64)  DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS approved_by_name      VARCHAR(255) DEFAULT '',
    ADD COLUMN IF NOT EXISTS approved_at           DATETIME     DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS rejection_reason      TEXT         DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS changes_requested_note TEXT        DEFAULT NULL;

ALTER TABLE designation_approvals
    ADD COLUMN IF NOT EXISTS requested_by_designation VARCHAR(255) DEFAULT '',
    ADD COLUMN IF NOT EXISTS requested_by_level       VARCHAR(64)  DEFAULT '',
    ADD COLUMN IF NOT EXISTS state                    VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS district                 VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS mandal                   VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS village                  VARCHAR(128) DEFAULT '',
    ADD COLUMN IF NOT EXISTS institution              VARCHAR(255) DEFAULT '',
    ADD COLUMN IF NOT EXISTS changes_requested_note   TEXT         DEFAULT NULL;
