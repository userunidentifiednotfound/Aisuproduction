-- =============================================================
-- AISU Backend – MySQL Schema v2.0 (Revised 2026-11-24)
-- Implements: super_admin RBAC, corrected membership flow,
--             events system, content approval workflows,
--             student manual add, secure audit trails.
-- Setup: mysql -u USER -p DBNAME < schema_mysql.sql
-- =============================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

-- ── Sequences (for concurrency-safe ID generation) ──────────
CREATE TABLE IF NOT EXISTS sequences (
    name     VARCHAR(128) PRIMARY KEY,
    next_val BIGINT NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 1. users ─────────────────────────────────────────────────
-- One unified user table. All login via /login.
-- role: 'super_admin' | 'org_member' | 'student' | 'user' | 'evaluator'
-- super_admin is ONLY for National President, VP, Gen Secretary
CREATE TABLE IF NOT EXISTS users (
    _id              VARCHAR(64) PRIMARY KEY,
    name             VARCHAR(255) NOT NULL DEFAULT '',
    email            VARCHAR(255) NOT NULL DEFAULT '',
    password         VARCHAR(255) NOT NULL DEFAULT '',
    role             VARCHAR(32)  NOT NULL DEFAULT 'user'
                     COMMENT 'super_admin|org_member|student|user|evaluator',
    designation      VARCHAR(255) DEFAULT '' COMMENT '77-title catalogue value',
    designation_level VARCHAR(32) DEFAULT '' COMMENT 'national|state|district|mandal|institutional',
    state_code       VARCHAR(8)   DEFAULT '',
    state            VARCHAR(64)  DEFAULT '',
    district         VARCHAR(64)  DEFAULT '',
    mobile           VARCHAR(20)  DEFAULT '',
    member_id        VARCHAR(64)  DEFAULT '',
    student_id       VARCHAR(64)  DEFAULT '',
    institution      VARCHAR(255) DEFAULT '',
    status           VARCHAR(32)  NOT NULL DEFAULT 'active'
                     COMMENT 'active|suspended|closed',
    is_evaluator     TINYINT(1)   NOT NULL DEFAULT 0,
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE UNIQUE INDEX IF NOT EXISTS uidx_users_email     ON users(email);
CREATE INDEX IF NOT EXISTS idx_users_role              ON users(role);
CREATE INDEX IF NOT EXISTS idx_users_member_id         ON users(member_id);
CREATE INDEX IF NOT EXISTS idx_users_student_id        ON users(student_id);
CREATE INDEX IF NOT EXISTS idx_users_status            ON users(status);
CREATE INDEX IF NOT EXISTS idx_users_state             ON users(state);

-- ── 2. primary_members ───────────────────────────────────────
-- Application -> superadmin approval -> ID generated -> designation assigned -> superadmin designn approval
CREATE TABLE IF NOT EXISTS primary_members (
    _id                  VARCHAR(64)  PRIMARY KEY,
    member_id            VARCHAR(64)  NOT NULL DEFAULT '' COMMENT 'Set ONLY after superadmin approves application',
    fullname             VARCHAR(255) NOT NULL DEFAULT '',
    parent_name          VARCHAR(255) DEFAULT '',
    dob                  DATE         DEFAULT NULL,
    age                  TINYINT      DEFAULT NULL,
    gender               VARCHAR(16)  DEFAULT '',
    address              TEXT         DEFAULT NULL,
    pin                  VARCHAR(10)  DEFAULT '',
    institution          VARCHAR(255) DEFAULT '',
    state_code           VARCHAR(8)   DEFAULT '',
    state                VARCHAR(64)  DEFAULT '',
    district             VARCHAR(64)  DEFAULT '',
    city                 VARCHAR(64)  DEFAULT '',
    mobile               VARCHAR(20)  NOT NULL DEFAULT '',
    email                VARCHAR(255) NOT NULL DEFAULT '',
    govtid_type          VARCHAR(32)  DEFAULT '',
    govtid_number        VARCHAR(64)  DEFAULT '',
    govtid_file          VARCHAR(255) DEFAULT '',
    payment_proof        VARCHAR(255) DEFAULT '',
    photo                VARCHAR(255) DEFAULT '',
    sign                 VARCHAR(255) DEFAULT '',
    heard_about          VARCHAR(255) DEFAULT '',
    contribution         TEXT         DEFAULT NULL,
    justify_answers      JSON         DEFAULT NULL,
    mode_of_submission   VARCHAR(32)  DEFAULT '',
    amount               DECIMAL(10,2) DEFAULT 0.00,
    payment_method       VARCHAR(32)  DEFAULT '' COMMENT 'razorpay|phonepe_qr|free',
    razorpay_payment_id  VARCHAR(128) DEFAULT '',
    razorpay_order_id    VARCHAR(128) DEFAULT '',
    razorpay_signature   VARCHAR(255) DEFAULT '',
    utr_number           VARCHAR(64)  DEFAULT '',
    payment_status       VARCHAR(32)  DEFAULT 'pending' COMMENT 'pending|verified|rejected',
    payment_verified_by  VARCHAR(64)  DEFAULT NULL,
    payment_verified_at  DATETIME     DEFAULT NULL,
    payment_rejection_reason TEXT     DEFAULT NULL,

    -- Application approval (step 1 – superadmin required)
    app_status           VARCHAR(32)  NOT NULL DEFAULT 'pending'
                         COMMENT 'pending|approved|rejected',
    app_approved_by      VARCHAR(64)  DEFAULT NULL COMMENT 'users._id of superadmin',
    app_approved_by_name VARCHAR(255) DEFAULT '',
    app_approved_at      DATETIME     DEFAULT NULL,
    app_rejection_reason TEXT         DEFAULT NULL,

    -- Designation assignment & approval (steps 2-3)
    designation          VARCHAR(255) DEFAULT '',
    designation_level    VARCHAR(32)  DEFAULT '',
    designation_assigned_by      VARCHAR(64)  DEFAULT NULL,
    designation_assigned_by_name VARCHAR(255) DEFAULT '',
    designation_assigned_at      DATETIME     DEFAULT NULL,
    designation_status           VARCHAR(32)  DEFAULT 'none'
                                 COMMENT 'none|pending|approved|rejected',
    designation_approved_by      VARCHAR(64)  DEFAULT NULL COMMENT 'superadmin user _id',
    designation_approved_by_name VARCHAR(255) DEFAULT '',
    designation_approved_at      DATETIME     DEFAULT NULL,
    designation_rejection_reason TEXT         DEFAULT NULL,

    -- Org member privilege (active only after all approvals)
    privilege_active     TINYINT(1)   NOT NULL DEFAULT 0,
    user_id              VARCHAR(64)  DEFAULT NULL COMMENT 'FK to users._id once account created',

    -- Validity & renewal
    appointment_date     DATE         DEFAULT NULL,
    expiry_date          DATE         DEFAULT NULL,
    approved_at          DATETIME     DEFAULT NULL,
    status               VARCHAR(32)  DEFAULT 'pending' COMMENT 'pending|approved|rejected',
    role_status          VARCHAR(32)  DEFAULT 'active'  COMMENT 'active|inactive|suspended',
    suspended_until      DATE         DEFAULT NULL,
    suspended_days       INT          DEFAULT NULL,
    suspended_by         VARCHAR(64)  DEFAULT '',
    suspended_at         DATETIME     DEFAULT NULL,
    renewal_status       VARCHAR(32)  DEFAULT 'active'
                         COMMENT 'active|renewal_pending|renewed|resigned|terminated|closed',
    resigned_at          DATETIME     DEFAULT NULL,
    resigned_by          VARCHAR(64)  DEFAULT NULL,
    resignation_date     DATE         DEFAULT NULL,
    terminated_at        DATETIME     DEFAULT NULL,
    terminated_by        VARCHAR(64)  DEFAULT NULL,
    termination_date     DATE         DEFAULT NULL,
    renewed_at           DATETIME     DEFAULT NULL,
    renewed_by           VARCHAR(64)  DEFAULT NULL,

    -- Additional designations (JSON array)
    additional_roles     JSON         DEFAULT NULL,

    -- Hierarchy / jurisdiction
    jurisdiction_state   VARCHAR(64)  DEFAULT '',
    jurisdiction_district VARCHAR(64) DEFAULT '',
    department           VARCHAR(128) DEFAULT '',

    -- Audit
    reports              JSON         DEFAULT NULL,
    notes_history        JSON         DEFAULT NULL COMMENT 'append-only dated descriptions',
    created_at           DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE UNIQUE INDEX IF NOT EXISTS uidx_pm_email     ON primary_members(email);
CREATE UNIQUE INDEX IF NOT EXISTS uidx_pm_mobile    ON primary_members(mobile);
CREATE INDEX IF NOT EXISTS idx_pm_member_id         ON primary_members(member_id);
CREATE INDEX IF NOT EXISTS idx_pm_app_status        ON primary_members(app_status);
CREATE INDEX IF NOT EXISTS idx_pm_designation_status ON primary_members(designation_status);
CREATE INDEX IF NOT EXISTS idx_pm_state             ON primary_members(state);
CREATE INDEX IF NOT EXISTS idx_pm_user_id           ON primary_members(user_id);

-- ── 3. student_members ───────────────────────────────────────
-- Can be submitted publicly OR added manually by any org_member (admin)
-- Manual additions also require superadmin approval
CREATE TABLE IF NOT EXISTS student_members (
    _id                  VARCHAR(64)  PRIMARY KEY,
    student_id           VARCHAR(64)  NOT NULL DEFAULT '' COMMENT 'Set after approval',
    fullname             VARCHAR(255) NOT NULL DEFAULT '',
    parent_name          VARCHAR(255) DEFAULT '',
    dob                  DATE         DEFAULT NULL,
    age                  TINYINT      DEFAULT NULL,
    gender               VARCHAR(16)  DEFAULT '',
    address              TEXT         DEFAULT NULL,
    pin                  VARCHAR(10)  DEFAULT '',
    institution          VARCHAR(255) DEFAULT '',
    state_code           VARCHAR(8)   DEFAULT '',
    state                VARCHAR(64)  DEFAULT '',
    district             VARCHAR(64)  DEFAULT '',
    city                 VARCHAR(64)  DEFAULT '',
    mobile               VARCHAR(20)  NOT NULL DEFAULT '',
    email                VARCHAR(255) NOT NULL DEFAULT '',
    heard_about          VARCHAR(255) DEFAULT '',
    payment_proof        VARCHAR(255) DEFAULT '',
    mode_of_submission   VARCHAR(32)  DEFAULT '',
    amount               DECIMAL(10,2) DEFAULT 0.00,
    payment_method       VARCHAR(32)  DEFAULT '' COMMENT 'razorpay|phonepe_qr|free',
    razorpay_payment_id  VARCHAR(128) DEFAULT '',
    razorpay_order_id    VARCHAR(128) DEFAULT '',
    razorpay_signature   VARCHAR(255) DEFAULT '',
    utr_number           VARCHAR(64)  DEFAULT '',
    payment_status       VARCHAR(32)  DEFAULT 'pending',
    payment_verified_by  VARCHAR(64)  DEFAULT NULL,
    payment_verified_at  DATETIME     DEFAULT NULL,
    payment_rejection_reason TEXT     DEFAULT NULL,

    -- Who submitted (null = self-submitted public form)
    added_by             VARCHAR(64)  DEFAULT NULL COMMENT 'users._id if manually added by admin',
    added_by_name        VARCHAR(255) DEFAULT '',
    added_method         VARCHAR(32)  DEFAULT 'self' COMMENT 'self|manual',

    -- Superadmin approval required
    status               VARCHAR(32)  NOT NULL DEFAULT 'pending'
                         COMMENT 'pending|approved|rejected',
    approved_by          VARCHAR(64)  DEFAULT NULL,
    approved_by_name     VARCHAR(255) DEFAULT '',
    approved_at          DATETIME     DEFAULT NULL,
    rejection_reason     TEXT         DEFAULT NULL,

    -- Account
    user_id              VARCHAR(64)  DEFAULT NULL,

    -- Validity
    expiry_date          DATE         DEFAULT NULL,
    renewal_status       VARCHAR(32)  DEFAULT 'active',

    created_at           DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_sm_email      ON student_members(email);
CREATE INDEX IF NOT EXISTS idx_sm_student_id ON student_members(student_id);
CREATE INDEX IF NOT EXISTS idx_sm_status     ON student_members(status);
CREATE INDEX IF NOT EXISTS idx_sm_state      ON student_members(state);

-- ── 4. designation_approvals ─────────────────────────────────
-- Tracks superadmin approval requests for designations
CREATE TABLE IF NOT EXISTS designation_approvals (
    _id                  VARCHAR(64)  PRIMARY KEY,
    member_id            VARCHAR(64)  NOT NULL DEFAULT '',
    member_internal_id   VARCHAR(64)  DEFAULT '',
    member_name          VARCHAR(255) DEFAULT '',
    designation          VARCHAR(255) NOT NULL DEFAULT '',
    designation_level    VARCHAR(32)  DEFAULT '',
    requested_by         VARCHAR(64)  DEFAULT '',
    requested_by_name    VARCHAR(255) DEFAULT '',
    note                 TEXT         DEFAULT NULL,
    status               VARCHAR(32)  NOT NULL DEFAULT 'pending'
                         COMMENT 'pending|approved|rejected',
    approved_by          VARCHAR(64)  DEFAULT NULL,
    approved_by_name     VARCHAR(255) DEFAULT '',
    approved_at          DATETIME     DEFAULT NULL,
    rejected_by          VARCHAR(64)  DEFAULT NULL,
    rejected_by_name     VARCHAR(255) DEFAULT '',
    rejected_at          DATETIME     DEFAULT NULL,
    rejection_reason     TEXT         DEFAULT NULL,
    created_at           DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_da_status    ON designation_approvals(status);
CREATE INDEX IF NOT EXISTS idx_da_member_id ON designation_approvals(member_id);

-- ── 5. member_history ────────────────────────────────────────
-- Append-only audit of all member record changes
CREATE TABLE IF NOT EXISTS member_history (
    _id          VARCHAR(64) PRIMARY KEY,
    member_id    VARCHAR(64) NOT NULL,
    record_type  VARCHAR(32) NOT NULL COMMENT 'primary|student',
    action       VARCHAR(64) NOT NULL COMMENT 'approved|rejected|designation_assigned|designation_approved|renewed|resigned|terminated|rejoined|note_added|status_changed',
    old_value    TEXT        DEFAULT NULL,
    new_value    TEXT        DEFAULT NULL,
    description  TEXT        DEFAULT NULL,
    actor_id     VARCHAR(64) DEFAULT NULL,
    actor_name   VARCHAR(255) DEFAULT '',
    actor_role   VARCHAR(32)  DEFAULT '',
    created_at   DATETIME    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_mh_member_id ON member_history(member_id);
CREATE INDEX IF NOT EXISTS idx_mh_record_type ON member_history(record_type);
CREATE INDEX IF NOT EXISTS idx_mh_action ON member_history(action);

-- ── 6. renewal_queue ─────────────────────────────────────────
CREATE TABLE IF NOT EXISTS renewal_queue (
    _id          VARCHAR(64) PRIMARY KEY,
    member_id    VARCHAR(64) NOT NULL,
    record_type  VARCHAR(32) NOT NULL,
    expiry_date  DATE        NOT NULL,
    notice_1_sent TINYINT(1) DEFAULT 0,
    notice_2_sent TINYINT(1) DEFAULT 0,
    notice_3_sent TINYINT(1) DEFAULT 0,
    escalated_at DATETIME    DEFAULT NULL,
    resolved     TINYINT(1) DEFAULT 0,
    resolved_by  VARCHAR(64)  DEFAULT NULL,
    resolved_at  DATETIME    DEFAULT NULL,
    resolution   VARCHAR(32)  DEFAULT NULL COMMENT 'renewed|resigned|terminated',
    created_at   DATETIME    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_rq_member_id  ON renewal_queue(member_id);
CREATE INDEX IF NOT EXISTS idx_rq_resolved   ON renewal_queue(resolved);

-- ── 7. events ────────────────────────────────────────────────
-- Events are proposed by org_members; active only after superadmin approval
CREATE TABLE IF NOT EXISTS events (
    _id                  VARCHAR(64)  PRIMARY KEY,
    event_id             VARCHAR(64)  NOT NULL UNIQUE COMMENT 'AISU[eventcode][year]',
    event_code           VARCHAR(32)  NOT NULL UNIQUE,
    title                VARCHAR(255) NOT NULL DEFAULT '',
    description          TEXT         DEFAULT NULL,
    logo                 VARCHAR(255) DEFAULT '',
    levels               JSON         DEFAULT NULL COMMENT '[1,2,3] – which level tiers active',
    registration_start   DATETIME     DEFAULT NULL,
    registration_end     DATETIME     DEFAULT NULL,
    event_date           DATE         DEFAULT NULL,
    timezone             VARCHAR(64)  DEFAULT 'Asia/Kolkata',
    is_free              TINYINT(1)   NOT NULL DEFAULT 1,
    fee_amount           DECIMAL(10,2) DEFAULT 0.00,
    max_competitions_per_participant INT DEFAULT 1,
    participant_instructions TEXT     DEFAULT NULL,
    whatsapp_links       JSON         DEFAULT NULL COMMENT '{level1: url, level2: url, level3: url}',
    status               VARCHAR(32)  NOT NULL DEFAULT 'pending'
                         COMMENT 'pending|approved|active|closed|cancelled',
    created_by           VARCHAR(64)  NOT NULL,
    created_by_name      VARCHAR(255) DEFAULT '',
    approved_by          VARCHAR(64)  DEFAULT NULL,
    approved_by_name     VARCHAR(255) DEFAULT '',
    approved_at          DATETIME     DEFAULT NULL,
    rejection_reason     TEXT         DEFAULT NULL,
    viewer_ids           JSON         DEFAULT NULL COMMENT 'user IDs with viewer access',
    editor_ids           JSON         DEFAULT NULL COMMENT 'user IDs with editor access',
    org_qr_image         VARCHAR(255) DEFAULT '' COMMENT 'PhonePe QR path',
    created_at           DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_ev_status       ON events(status);
CREATE INDEX IF NOT EXISTS idx_ev_event_code   ON events(event_code);
CREATE INDEX IF NOT EXISTS idx_ev_created_by   ON events(created_by);

-- ── 8. competitions (sub-competitions within an event) ───────
CREATE TABLE IF NOT EXISTS competitions (
    _id                  VARCHAR(64)  PRIMARY KEY,
    comp_id              VARCHAR(128) NOT NULL UNIQUE COMMENT 'AISU[code][year][type][serial]',
    event_id             VARCHAR(64)  NOT NULL COMMENT 'FK events.event_id',
    event_code           VARCHAR(32)  NOT NULL,
    comp_type            VARCHAR(32)  NOT NULL COMMENT 'quiz|essay|poster|slogan|group_quiz|etc',
    comp_type_code       VARCHAR(8)   NOT NULL COMMENT 'qz|es|pm|ps|sw|gq|etc',
    title                VARCHAR(255) DEFAULT '',
    description          TEXT         DEFAULT NULL,
    levels               JSON         DEFAULT NULL COMMENT 'which levels allowed',
    conduct_datetime     DATETIME     DEFAULT NULL,
    end_datetime         DATETIME     DEFAULT NULL,
    tentative_result_date DATE        DEFAULT NULL,
    is_team              TINYINT(1)   NOT NULL DEFAULT 0,
    team_size_min        INT          DEFAULT 1,
    team_size_max        INT          DEFAULT 1,
    is_free              TINYINT(1)   NOT NULL DEFAULT 1,
    fee_amount           DECIMAL(10,2) DEFAULT 0.00,
    time_limit_minutes   INT          DEFAULT 0,
    max_tab_switches     INT          DEFAULT 3,
    auto_submit          TINYINT(1)   NOT NULL DEFAULT 1,
    camera_required      TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'optional per spec',
    status               VARCHAR(32)  NOT NULL DEFAULT 'upcoming'
                         COMMENT 'upcoming|open|closed|completed|cancelled',
    questions            JSON         DEFAULT NULL,
    questions_per_participant INT     DEFAULT NULL,
    submissions_allowed  TINYINT(1)   NOT NULL DEFAULT 1,
    submission_link_allowed TINYINT(1) NOT NULL DEFAULT 0,
    result_status        VARCHAR(32)  NOT NULL DEFAULT 'pending'
                         COMMENT 'pending|approved|published',
    result_approved_by   VARCHAR(64)  DEFAULT NULL,
    result_approved_at   DATETIME     DEFAULT NULL,
    created_by           VARCHAR(64)  NOT NULL,
    created_at           DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_comp_event_id  ON competitions(event_id);
CREATE INDEX IF NOT EXISTS idx_comp_status    ON competitions(status);
CREATE INDEX IF NOT EXISTS idx_comp_comp_type ON competitions(comp_type);

-- ── 9. event_evaluators ──────────────────────────────────────
CREATE TABLE IF NOT EXISTS event_evaluators (
    _id         VARCHAR(64) PRIMARY KEY,
    comp_id     VARCHAR(128) NOT NULL,
    event_id    VARCHAR(64)  NOT NULL,
    user_id     VARCHAR(64)  NOT NULL COMMENT 'FK users._id',
    assigned_by VARCHAR(64)  DEFAULT NULL,
    assigned_at DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE UNIQUE INDEX IF NOT EXISTS uidx_ee_comp_user ON event_evaluators(comp_id, user_id);
CREATE INDEX IF NOT EXISTS idx_ee_user_id ON event_evaluators(user_id);

-- ── 10. event_registrations ───────────────────────────────────
CREATE TABLE IF NOT EXISTS event_registrations (
    _id                  VARCHAR(64)  PRIMARY KEY,
    registration_id      VARCHAR(64)  NOT NULL UNIQUE COMMENT '[eventcode][year][serial]',
    event_id             VARCHAR(64)  NOT NULL,
    comp_id              VARCHAR(128) NOT NULL,
    user_id              VARCHAR(64)  NOT NULL,
    -- Identity mapping (superadmin-only)
    participant_name     VARCHAR(255) NOT NULL DEFAULT '',
    participant_email    VARCHAR(255) NOT NULL DEFAULT '',
    participant_mobile   VARCHAR(20)  DEFAULT '',
    -- Demographic (non-identifying for evaluators)
    level                TINYINT      DEFAULT 1 COMMENT '1=6-12,2=UG/PG,3=Professional',
    state                VARCHAR(64)  DEFAULT '',
    institution_name     VARCHAR(255) DEFAULT '',
    institution_contact  VARCHAR(20)  DEFAULT '',
    dob                  DATE         DEFAULT NULL,
    -- Team
    team_id              VARCHAR(64)  DEFAULT '',
    team_name            VARCHAR(255) DEFAULT '',
    team_status          VARCHAR(32)  DEFAULT '',
    team_leader_reg_id   VARCHAR(64)  DEFAULT '',
    team_members         JSON         DEFAULT NULL,
    submitted_at         DATETIME     DEFAULT NULL,
    -- Payment
    is_free              TINYINT(1)   NOT NULL DEFAULT 1,
    amount               DECIMAL(10,2) DEFAULT 0.00,
    payment_method       VARCHAR(32)  DEFAULT '' COMMENT 'razorpay|phonepe_qr|free',
    payment_status       VARCHAR(32)  DEFAULT 'pending' COMMENT 'pending|verified|rejected',
    razorpay_payment_id  VARCHAR(128) DEFAULT '',
    razorpay_order_id    VARCHAR(128) DEFAULT '',
    razorpay_signature   VARCHAR(255) DEFAULT '',
    utr_number           VARCHAR(64)  DEFAULT '',
    phonepe_proof        VARCHAR(255) DEFAULT '',
    payment_verified_by  VARCHAR(64)  DEFAULT NULL,
    payment_verified_at  DATETIME     DEFAULT NULL,
    payment_rejection_reason TEXT     DEFAULT NULL,
    -- Registration status
    reg_status           VARCHAR(32)  NOT NULL DEFAULT 'pending'
                         COMMENT 'pending|confirmed|cancelled',
    confirmed_at         DATETIME     DEFAULT NULL,
    -- Submission & quiz
    submission_file      VARCHAR(255) DEFAULT '',
    submission_link      VARCHAR(500) DEFAULT '',
    submission_desc      TEXT         DEFAULT NULL,
    submission_at        DATETIME     DEFAULT NULL,
    quiz_started_at      DATETIME     DEFAULT NULL,
    quiz_submitted_at    DATETIME     DEFAULT NULL,
    quiz_time_taken_sec  INT          DEFAULT NULL,
    quiz_time_taken_ms   INT          DEFAULT NULL,
    quiz_tab_switches    INT          DEFAULT 0,
    quiz_answers         JSON         DEFAULT NULL,
    quiz_score           DECIMAL(8,2) DEFAULT NULL,
    quiz_disqualified    TINYINT(1)   NOT NULL DEFAULT 0,
    disqualification_reason TEXT      DEFAULT NULL,
    -- Evaluation (blinded – evaluators see reg ID only)
    eval_score           DECIMAL(8,2) DEFAULT NULL,
    eval_comment         TEXT         DEFAULT NULL,
    eval_decision        VARCHAR(32)  DEFAULT NULL,
    evaluated_by         VARCHAR(64)  DEFAULT NULL,
    evaluated_at         DATETIME     DEFAULT NULL,
    result_rank          INT          DEFAULT NULL,
    result_category      VARCHAR(64)  DEFAULT '' COMMENT 'winner|runner_up|participant',
    -- Certificate
    certificate_id       VARCHAR(64)  DEFAULT NULL,
    certificate_issued_at DATETIME    DEFAULT NULL,
    -- Monitoring (superadmin-only fields)
    ip_address           VARCHAR(64)  DEFAULT '',
    device_info          TEXT         DEFAULT NULL,
    camera_recorded      TINYINT(1)   DEFAULT 0,
    created_at           DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_er_event_id    ON event_registrations(event_id);
CREATE INDEX IF NOT EXISTS idx_er_comp_id     ON event_registrations(comp_id);
CREATE INDEX IF NOT EXISTS idx_er_user_id     ON event_registrations(user_id);
CREATE INDEX IF NOT EXISTS idx_er_reg_status  ON event_registrations(reg_status);
CREATE INDEX IF NOT EXISTS idx_er_payment_status ON event_registrations(payment_status);
CREATE INDEX IF NOT EXISTS idx_er_level       ON event_registrations(level);

-- ── 11. complaints ────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS complaints (
    _id              VARCHAR(64)  PRIMARY KEY,
    complaint_id     VARCHAR(32)  NOT NULL UNIQUE,
    -- Identity: only superadmin can see these
    submitter_user_id VARCHAR(64) DEFAULT NULL,
    submitter_email  VARCHAR(255) DEFAULT '',
    submitter_name   VARCHAR(255) DEFAULT '',
    -- Public complaint fields
    category         VARCHAR(64)  DEFAULT '',
    subject          VARCHAR(255) NOT NULL DEFAULT '',
    description      TEXT         NOT NULL,
    attachment       VARCHAR(255) DEFAULT '',
    is_anonymous     TINYINT(1)   NOT NULL DEFAULT 0,
    status           VARCHAR(32)  NOT NULL DEFAULT 'open'
                     COMMENT 'open|in_progress|resolved|closed',
    -- Updates (append-only JSON array; internal notes not sent to complainant)
    updates          JSON         DEFAULT NULL,
    assigned_to      VARCHAR(64)  DEFAULT NULL,
    resolved_at      DATETIME     DEFAULT NULL,
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_cm_status ON complaints(status);
CREATE INDEX IF NOT EXISTS idx_cm_complaint_id ON complaints(complaint_id);

-- ── 12. contacts ──────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS contacts (
    _id        VARCHAR(64)  PRIMARY KEY,
    name       VARCHAR(255) NOT NULL DEFAULT '',
    email      VARCHAR(255) NOT NULL DEFAULT '',
    mobile     VARCHAR(20)  DEFAULT '',
    subject    VARCHAR(255) DEFAULT '',
    message    TEXT         DEFAULT NULL,
    state      VARCHAR(100) DEFAULT '',
    status     VARCHAR(32)  NOT NULL DEFAULT 'unread',
    created_at DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 13. certificates ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS certificates (
    _id              VARCHAR(64)  PRIMARY KEY,
    cert_number      VARCHAR(64)  NOT NULL UNIQUE,
    cert_type        VARCHAR(64)  NOT NULL COMMENT 'participation|winner|runner_up|membership|internship',
    holder_user_id   VARCHAR(64)  DEFAULT NULL,
    holder_name      VARCHAR(255) NOT NULL DEFAULT '',
    event_id         VARCHAR(64)  DEFAULT '',
    comp_id          VARCHAR(128) DEFAULT '',
    registration_id  VARCHAR(64)  DEFAULT '',
    template_id      VARCHAR(64)  DEFAULT NULL,
    issued_by        VARCHAR(64)  DEFAULT NULL,
    issued_at        DATETIME     DEFAULT NULL,
    is_revoked       TINYINT(1)   NOT NULL DEFAULT 0,
    revoked_by       VARCHAR(64)  DEFAULT NULL,
    revoked_at       DATETIME     DEFAULT NULL,
    revoke_reason    TEXT         DEFAULT NULL,
    file_path        VARCHAR(255) DEFAULT '',
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_cert_holder   ON certificates(holder_user_id);
CREATE INDEX IF NOT EXISTS idx_cert_event_id ON certificates(event_id);
CREATE INDEX IF NOT EXISTS idx_cert_type     ON certificates(cert_type);

-- ── 14. cert_templates ────────────────────────────────────────
CREATE TABLE IF NOT EXISTS cert_templates (
    _id         VARCHAR(64)  PRIMARY KEY,
    name        VARCHAR(255) NOT NULL DEFAULT '',
    cert_type   VARCHAR(64)  DEFAULT '',
    file_path   VARCHAR(255) DEFAULT '',
    is_default  TINYINT(1)   NOT NULL DEFAULT 0,
    created_by  VARCHAR(64)  DEFAULT NULL,
    created_at  DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 15. announcements ─────────────────────────────────────────
-- Content must be superadmin-approved before publishing
CREATE TABLE IF NOT EXISTS announcements (
    _id              VARCHAR(64)  PRIMARY KEY,
    title            VARCHAR(255) NOT NULL DEFAULT '',
    type             VARCHAR(32)  DEFAULT 'General',
    content          TEXT         DEFAULT NULL,
    link             VARCHAR(500) DEFAULT '',
    is_public        TINYINT(1)   NOT NULL DEFAULT 1,
    publish_at       DATETIME     DEFAULT NULL,
    unpublish_at     DATETIME     DEFAULT NULL,
    submitted_by     VARCHAR(64)  DEFAULT NULL,
    submitted_by_name VARCHAR(255) DEFAULT '',
    status           VARCHAR(32)  NOT NULL DEFAULT 'pending'
                     COMMENT 'pending|approved|rejected',
    approved_by      VARCHAR(64)  DEFAULT NULL,
    approved_by_name VARCHAR(255) DEFAULT '',
    approved_at      DATETIME     DEFAULT NULL,
    posted_at        DATETIME     DEFAULT NULL,
    rejection_reason TEXT         DEFAULT NULL,
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_ann_status ON announcements(status);

-- ── 16. press_releases ────────────────────────────────────────
CREATE TABLE IF NOT EXISTS press_releases (
    _id              VARCHAR(64)  PRIMARY KEY,
    title            VARCHAR(255) NOT NULL DEFAULT '',
    type             VARCHAR(64)  DEFAULT 'Press Release',
    source           VARCHAR(255) DEFAULT '',
    content          TEXT         DEFAULT NULL,
    event_date       DATE         DEFAULT NULL,
    location         VARCHAR(255) DEFAULT '',
    pdf_file         VARCHAR(255) DEFAULT '',
    is_public        TINYINT(1)   NOT NULL DEFAULT 1,
    publish_at       DATETIME     DEFAULT NULL,
    unpublish_at     DATETIME     DEFAULT NULL,
    submitted_by     VARCHAR(64)  DEFAULT NULL,
    submitted_by_name VARCHAR(255) DEFAULT '',
    status           VARCHAR(32)  NOT NULL DEFAULT 'pending',
    approved_by      VARCHAR(64)  DEFAULT NULL,
    approved_by_name VARCHAR(255) DEFAULT '',
    approved_at      DATETIME     DEFAULT NULL,
    rejection_reason TEXT         DEFAULT NULL,
    posted_at        DATETIME     DEFAULT NULL,
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_pr_status ON press_releases(status);

-- ── 17. gallery ────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS gallery (
    _id              VARCHAR(64)  PRIMARY KEY,
    title            VARCHAR(255) NOT NULL DEFAULT '',
    category         VARCHAR(64)  DEFAULT 'General',
    event_name       VARCHAR(255) DEFAULT '',
    event_date       DATE         DEFAULT NULL,
    image            VARCHAR(255) DEFAULT '',
    media_type       VARCHAR(16)  NOT NULL DEFAULT 'image',
    media_url        VARCHAR(500) DEFAULT '',
    is_public        TINYINT(1)   NOT NULL DEFAULT 1,
    publish_at       DATETIME     DEFAULT NULL,
    unpublish_at     DATETIME     DEFAULT NULL,
    submitted_by     VARCHAR(64)  DEFAULT NULL,
    submitted_by_name VARCHAR(255) DEFAULT '',
    status           VARCHAR(32)  NOT NULL DEFAULT 'pending',
    approved_by      VARCHAR(64)  DEFAULT NULL,
    approved_by_name VARCHAR(255) DEFAULT '',
    approved_at      DATETIME     DEFAULT NULL,
    rejection_reason TEXT         DEFAULT NULL,
    uploaded_at      DATETIME     DEFAULT NULL,
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_gal_status ON gallery(status);

-- ── 18. news ──────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS news (
    _id          VARCHAR(64)  PRIMARY KEY,
    title        VARCHAR(255) NOT NULL DEFAULT '',
    summary      TEXT         DEFAULT NULL,
    content      LONGTEXT     DEFAULT NULL,
    image        VARCHAR(255) DEFAULT '',
    tags         JSON         DEFAULT NULL,
    submitted_by VARCHAR(64)  DEFAULT NULL,
    submitted_by_name VARCHAR(255) DEFAULT '',
    status       VARCHAR(32)  NOT NULL DEFAULT 'pending',
    approved_by  VARCHAR(64)  DEFAULT NULL,
    approved_by_name VARCHAR(255) DEFAULT '',
    approved_at  DATETIME     DEFAULT NULL,
    published_at DATETIME     DEFAULT NULL,
    created_at   DATETIME     DEFAULT CURRENT_TIMESTAMP,
    is_public    TINYINT(1)   NOT NULL DEFAULT 1,
    publish_at   DATETIME     DEFAULT NULL,
    unpublish_at DATETIME     DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_news_status ON news(status);

-- ── 19. internships ────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS internships (
    _id                 VARCHAR(64)  PRIMARY KEY,
    program_id          VARCHAR(64)  DEFAULT '',
    registration_number VARCHAR(64)  DEFAULT '',
    ref_number          VARCHAR(32)  DEFAULT '',
    fullname            VARCHAR(255) NOT NULL DEFAULT '',
    email               VARCHAR(255) NOT NULL DEFAULT '',
    mobile              VARCHAR(20)  DEFAULT '',
    state               VARCHAR(64)  DEFAULT '',
    institution         VARCHAR(255) DEFAULT '',
    course              VARCHAR(128) DEFAULT '',
    year                VARCHAR(32)  DEFAULT '',
    domain              VARCHAR(128) DEFAULT '',
    duration            VARCHAR(64)  DEFAULT '',
    motivation          TEXT         DEFAULT NULL,
    student_id          VARCHAR(64)  DEFAULT '',
    area_of_interest    VARCHAR(128) DEFAULT '',
    resume              VARCHAR(255) DEFAULT '',
    partner             VARCHAR(64)  DEFAULT 'AISU',
    cover_letter        TEXT         DEFAULT NULL,
    status              VARCHAR(32)  NOT NULL DEFAULT 'pending',
    approved_by         VARCHAR(64)  DEFAULT NULL,
    approved_at         DATETIME     DEFAULT NULL,
    reason              TEXT         DEFAULT NULL,
    reviewed_by         VARCHAR(64)  DEFAULT NULL,
    reviewed_at         DATETIME     DEFAULT NULL,
    review_notes        TEXT         DEFAULT NULL,
    submitted_by_user_id VARCHAR(64) DEFAULT NULL,
    created_at          DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_int_status ON internships(status);

CREATE TABLE IF NOT EXISTS internship_programs (
    _id              VARCHAR(64)  PRIMARY KEY,
    program_id       VARCHAR(64)  NOT NULL UNIQUE,
    title            VARCHAR(255) NOT NULL DEFAULT '',
    domain           VARCHAR(128) DEFAULT '',
    duration         VARCHAR(64)  DEFAULT '',
    description      TEXT         DEFAULT NULL,
    eligibility      TEXT         DEFAULT NULL,
    stipend          VARCHAR(128) DEFAULT 'Unpaid',
    last_date        DATE         DEFAULT NULL,
    status           VARCHAR(32)  NOT NULL DEFAULT 'pending',
    created_by       VARCHAR(64)  DEFAULT '',
    created_by_name  VARCHAR(255) DEFAULT '',
    approved_by      VARCHAR(64)  DEFAULT NULL,
    approved_at      DATETIME     DEFAULT NULL,
    rejection_reason TEXT         DEFAULT NULL,
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_ip_status ON internship_programs(status);

-- ── 20. affiliations ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS affiliations (
    _id              VARCHAR(64)  PRIMARY KEY,
    ref_number       VARCHAR(32)  NOT NULL UNIQUE,
    institution_name VARCHAR(255) NOT NULL DEFAULT '',
    institution_type VARCHAR(64)  DEFAULT '',
    state            VARCHAR(64)  DEFAULT '',
    district         VARCHAR(64)  DEFAULT '',
    contact_name     VARCHAR(255) DEFAULT '',
    contact_email    VARCHAR(255) DEFAULT '',
    contact_mobile   VARCHAR(20)  DEFAULT '',
    documents        JSON         DEFAULT NULL,
    status           VARCHAR(32)  NOT NULL DEFAULT 'pending',
    reason           TEXT         DEFAULT NULL,
    suspended_until  DATE         DEFAULT NULL,
    reviewed_by      VARCHAR(64)  DEFAULT NULL,
    reviewed_at      DATETIME     DEFAULT NULL,
    review_notes     TEXT         DEFAULT NULL,
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_aff_status ON affiliations(status);

-- ── 21. innovations ────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS innovations (
    _id                 VARCHAR(64)  PRIMARY KEY,
    proposal_id         VARCHAR(32)  NOT NULL UNIQUE,
    ref_number          VARCHAR(32)  NOT NULL DEFAULT '',
    user_id             VARCHAR(64)  DEFAULT NULL,
    applicant_name      VARCHAR(255) DEFAULT '',
    applicant_email     VARCHAR(255) DEFAULT '',
    participant_mobile  VARCHAR(20)  DEFAULT '',
    institution         VARCHAR(255) DEFAULT '',
    state               VARCHAR(100) DEFAULT '',
    title               VARCHAR(255) NOT NULL DEFAULT '',
    category            VARCHAR(64)  DEFAULT '',
    problem_statement   TEXT         DEFAULT NULL,
    proposed_solution   TEXT         DEFAULT NULL,
    implementation_plan TEXT         DEFAULT NULL,
    expected_impact     TEXT         DEFAULT NULL,
    required_funds      VARCHAR(32)  DEFAULT '',
    supporting_doc      VARCHAR(255) DEFAULT '',
    status              VARCHAR(32)  NOT NULL DEFAULT 'submitted',
    icell_notes         TEXT         DEFAULT NULL,
    investor_status     VARCHAR(64)  DEFAULT '',
    fund_disbursed      TINYINT(1)   DEFAULT 0,
    reviewed_by         VARCHAR(64)  DEFAULT NULL,
    reviewed_at         DATETIME     DEFAULT NULL,
    created_at          DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_inn_status ON innovations(status);

-- ── 22. newsletter_subscriptions ─────────────────────────────
CREATE TABLE IF NOT EXISTS newsletter_subscriptions (
    _id        VARCHAR(64)  PRIMARY KEY,
    email      VARCHAR(255) NOT NULL,
    name       VARCHAR(255) DEFAULT '',
    status     VARCHAR(32)  NOT NULL DEFAULT 'active',
    created_at DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE UNIQUE INDEX IF NOT EXISTS uidx_ns_email ON newsletter_subscriptions(email);

-- ── 23. password_otps ─────────────────────────────────────────
CREATE TABLE IF NOT EXISTS password_otps (
    _id        VARCHAR(64)  PRIMARY KEY,
    user_id    VARCHAR(64)  NOT NULL,
    otp        VARCHAR(10)  NOT NULL,
    via        VARCHAR(16)  NOT NULL DEFAULT 'email',
    verified   TINYINT(1)   NOT NULL DEFAULT 0,
    created_at DATETIME     DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_otp_user_id ON password_otps(user_id);

-- ── 24. org_settings ──────────────────────────────────────────
-- Superadmin-editable organization settings (logos, contact, map, etc.)
CREATE TABLE IF NOT EXISTS org_settings (
    setting_key   VARCHAR(128) PRIMARY KEY,
    setting_value LONGTEXT     DEFAULT NULL,
    updated_by    VARCHAR(64)  DEFAULT NULL,
    updated_at    DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 25. audit_log ─────────────────────────────────────────────
-- General audit log for security-relevant actions
CREATE TABLE IF NOT EXISTS audit_log (
    _id        VARCHAR(64)  PRIMARY KEY,
    user_id    VARCHAR(64)  DEFAULT NULL,
    user_name  VARCHAR(255) DEFAULT '',
    user_role  VARCHAR(32)  DEFAULT '',
    action     VARCHAR(128) NOT NULL,
    resource   VARCHAR(128) DEFAULT '',
    resource_id VARCHAR(64) DEFAULT '',
    details    TEXT         DEFAULT NULL,
    ip_address VARCHAR(64)  DEFAULT '',
    created_at DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_al_user_id    ON audit_log(user_id);
CREATE INDEX IF NOT EXISTS idx_al_action     ON audit_log(action);
CREATE INDEX IF NOT EXISTS idx_al_created_at ON audit_log(created_at);

-- ── 26. quiz_rooms ─────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS quiz_rooms (
    room_code           VARCHAR(64)  PRIMARY KEY,
    comp_id             VARCHAR(128) DEFAULT NULL,
    event_id            VARCHAR(64)  DEFAULT NULL,
    room_name           VARCHAR(128) DEFAULT 'Quiz Room',
    max_teams           INT          DEFAULT 8,
    time_limit_minutes  INT          DEFAULT 30,
    status              VARCHAR(32)  DEFAULT 'waiting',
    participants        JSON         DEFAULT NULL,
    teams               JSON         DEFAULT NULL,
    questions           JSON         DEFAULT NULL,
    current_q           INT          DEFAULT -1,
    answers             JSON         DEFAULT NULL,
    chat                JSON         DEFAULT NULL,
    created_by          VARCHAR(64)  DEFAULT NULL,
    created_at          DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_qr_status ON quiz_rooms(status);

-- ── Seed default org_settings ─────────────────────────────────
INSERT IGNORE INTO org_settings (setting_key, setting_value) VALUES
('org_name',         'All India Students Union (AISU)'),
('org_phone',        '8074853717'),
('org_email',        'info@aisu4india.in'),
('org_headquarters', 'Bihar, India'),
('org_map_area',     'West Champaran, Bihar'),
('org_map_lat',      '27.0231'),
('org_map_lng',      '84.4267'),
('constitution_link','https://drive.google.com/drive/folders/1gFPYXPatAKdIyUWL93ROYlz2qpqIQF3'),
('aisu_logo',        'img/aisulogo.jpg'),
('fiya_logo',        'img/fiyalogo.png'),
('razorpay_key_id',  ''),
('phonepe_qr_image', '');

-- ── 27. colleges (College / School Database — Super Admin Only) ──
CREATE TABLE IF NOT EXISTS colleges (
    _id             VARCHAR(64)  PRIMARY KEY,
    institute_code  VARCHAR(64)  NOT NULL UNIQUE,
    institute_name  VARCHAR(255) NOT NULL,
    institute_type  VARCHAR(64)  NOT NULL DEFAULT 'College',
    head_name       VARCHAR(255) DEFAULT '',
    head_contact    VARCHAR(32)  DEFAULT '',
    address         TEXT         DEFAULT NULL,
    state           VARCHAR(64)  DEFAULT '',
    district        VARCHAR(64)  DEFAULT '',
    email           VARCHAR(255) DEFAULT '',
    office_contact  VARCHAR(32)  DEFAULT '',
    created_by      VARCHAR(64)  DEFAULT NULL,
    created_at      DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_colleges_type  ON colleges(institute_type);
CREATE INDEX IF NOT EXISTS idx_colleges_state ON colleges(state);

-- ── 28. awards (Competition winners & photo uploads) ──────────
CREATE TABLE IF NOT EXISTS awards (
    _id         VARCHAR(64) PRIMARY KEY,
    comp_id     VARCHAR(64) DEFAULT '',
    user_id     VARCHAR(64) DEFAULT '',
    name        VARCHAR(120) DEFAULT '',
    email       VARCHAR(255) DEFAULT '',
    category    VARCHAR(80) DEFAULT '',
    position    INT DEFAULT 0,
    declared_by VARCHAR(64) DEFAULT '',
    declared_at VARCHAR(32) DEFAULT '',
    photo       VARCHAR(255) DEFAULT '',
    photo_at    VARCHAR(32) DEFAULT '',
    photo_by    VARCHAR(64) DEFAULT '',
    KEY idx_awards_comp (comp_id),
    KEY idx_awards_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 29. notifications (In-app messages for participants) ──────
CREATE TABLE IF NOT EXISTS notifications (
    _id        VARCHAR(64) PRIMARY KEY,
    user_id    VARCHAR(64) DEFAULT '',
    type       VARCHAR(32) DEFAULT '',
    title      VARCHAR(200) DEFAULT '',
    body       TEXT,
    link       VARCHAR(255) DEFAULT '',
    award_id   VARCHAR(64) DEFAULT '',
    read_at    VARCHAR(32) DEFAULT '',
    created_at VARCHAR(32) DEFAULT '',
    KEY idx_notifications_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 30. points_ledger (Encouragement points & badge tiers) ────
CREATE TABLE IF NOT EXISTS points_ledger (
    _id        VARCHAR(64) PRIMARY KEY,
    user_id    VARCHAR(64) DEFAULT '',
    reason     VARCHAR(40) DEFAULT '',
    points     INT DEFAULT 0,
    ref        VARCHAR(64) DEFAULT '',
    created_at VARCHAR(32) DEFAULT '',
    KEY idx_points_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 31. quiz_batches (Multi-batch Group Quiz scheduling & advancement) ──
CREATE TABLE IF NOT EXISTS quiz_batches (
    _id             VARCHAR(64) PRIMARY KEY,
    comp_id         VARCHAR(64) NOT NULL,
    stage           INT NOT NULL DEFAULT 1,
    batch_number    INT NOT NULL DEFAULT 1,
    room_code       VARCHAR(64) NOT NULL,
    scheduled_at    VARCHAR(64) DEFAULT '',
    max_groups      INT NOT NULL DEFAULT 10,
    winners_limit   INT NOT NULL DEFAULT 1,
    is_final        TINYINT(1) NOT NULL DEFAULT 0,
    team_ids        JSON DEFAULT NULL,
    winner_team_ids JSON DEFAULT NULL,
    status          VARCHAR(32) NOT NULL DEFAULT 'scheduled',
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY idx_qb_comp (comp_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ── 32. designation_catalog (Custom designation titles added by super admin) ──
CREATE TABLE IF NOT EXISTS designation_catalog (
    _id         VARCHAR(64) PRIMARY KEY,
    level       VARCHAR(32) NOT NULL,
    title       VARCHAR(128) NOT NULL,
    created_by  VARCHAR(64) DEFAULT '',
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY idx_dc_level (level)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Petitions (integrated from devaisu-main) ─────────────────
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

CREATE INDEX idx_petitions_status ON petitions(status);
CREATE INDEX idx_petitions_user   ON petitions(user_id);

CREATE TABLE IF NOT EXISTS petition_supports (
    _id          VARCHAR(64) PRIMARY KEY,
    petition_id  VARCHAR(64) NOT NULL,
    user_id      VARCHAR(64) NOT NULL,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE UNIQUE INDEX uidx_petition_support ON petition_supports(petition_id, user_id);

-- ── Finance ledger (integrated from devaisu-main) ─────────────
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

-- ── Newsletter broadcast queue ────────────────────────────────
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

-- ── Testimonials (managed via Content & Publications) ─────────
CREATE TABLE IF NOT EXISTS testimonials (
    _id                VARCHAR(64)  PRIMARY KEY,
    title              VARCHAR(255) NOT NULL DEFAULT '',
    role_label         VARCHAR(255) NOT NULL DEFAULT '',
    category           VARCHAR(32)  NOT NULL DEFAULT 'home',
    content            TEXT         DEFAULT NULL,
    rating             TINYINT      NOT NULL DEFAULT 5,
    image              VARCHAR(255) DEFAULT '',
    is_public          TINYINT(1)   NOT NULL DEFAULT 1,
    publish_at         DATETIME     DEFAULT NULL,
    unpublish_at       DATETIME     DEFAULT NULL,
    submitted_by       VARCHAR(64)  DEFAULT NULL,
    submitted_by_name  VARCHAR(255) DEFAULT '',
    author_id          VARCHAR(64)  DEFAULT NULL,
    author_name        VARCHAR(255) DEFAULT '',
    author_designation VARCHAR(255) DEFAULT '',
    author_display     VARCHAR(255) DEFAULT '',
    status             VARCHAR(32)  NOT NULL DEFAULT 'pending',
    approved_by        VARCHAR(64)  DEFAULT NULL,
    approved_by_name   VARCHAR(255) DEFAULT '',
    approved_at        DATETIME     DEFAULT NULL,
    rejection_reason   TEXT         DEFAULT NULL,
    posted_at          DATETIME     DEFAULT NULL,
    created_at         DATETIME     DEFAULT CURRENT_TIMESTAMP,
    KEY idx_test_status (status),
    KEY idx_test_cat (category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS internship_attendance (
    _id              VARCHAR(64)  PRIMARY KEY,
    internship_id    VARCHAR(64)  NOT NULL,
    program_id       VARCHAR(64)  DEFAULT '',
    user_id          VARCHAR(64)  DEFAULT '',
    intern_name      VARCHAR(255) DEFAULT '',
    reg_number       VARCHAR(64)  DEFAULT '',
    state            VARCHAR(64)  DEFAULT '',
    district         VARCHAR(64)  DEFAULT '',
    attendance_date  DATE         NOT NULL,
    status           VARCHAR(20)  NOT NULL DEFAULT 'present',
    remarks          TEXT         DEFAULT NULL,
    marked_by        VARCHAR(64)  DEFAULT '',
    marked_by_name   VARCHAR(255) DEFAULT '',
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     DEFAULT NULL,
    UNIQUE KEY uidx_int_att (internship_id, attendance_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS surveys (
    _id                 VARCHAR(64)   PRIMARY KEY,
    survey_id           VARCHAR(64)   NOT NULL UNIQUE,
    public_token        VARCHAR(64)   NOT NULL UNIQUE,
    title               VARCHAR(255)  NOT NULL,
    description         TEXT          DEFAULT NULL,
    header_image        VARCHAR(255)  DEFAULT '',
    org_label           VARCHAR(255)  DEFAULT 'AISU4India',
    start_at            DATETIME      DEFAULT NULL,
    end_at              DATETIME      DEFAULT NULL,
    status              VARCHAR(32)   NOT NULL DEFAULT 'draft',
    version             INT           NOT NULL DEFAULT 1,
    questions_json      LONGTEXT      DEFAULT NULL,
    confirmation_msg    TEXT          DEFAULT NULL,
    allow_duplicates    TINYINT(1)    NOT NULL DEFAULT 1,
    require_captcha     TINYINT(1)    NOT NULL DEFAULT 1,
    privacy_notice      TEXT          DEFAULT NULL,
    created_by          VARCHAR(64)   NOT NULL,
    created_by_name     VARCHAR(255)  DEFAULT '',
    creator_designation VARCHAR(255)  DEFAULT '',
    org_level           VARCHAR(64)   DEFAULT '',
    state               VARCHAR(64)   DEFAULT '',
    district            VARCHAR(64)   DEFAULT '',
    sa_remarks          TEXT          DEFAULT NULL,
    approved_by         VARCHAR(64)   DEFAULT NULL,
    approved_by_name    VARCHAR(255)  DEFAULT '',
    approved_at         DATETIME      DEFAULT NULL,
    published_at        DATETIME      DEFAULT NULL,
    closed_at           DATETIME      DEFAULT NULL,
    response_count      INT           NOT NULL DEFAULT 0,
    created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME      DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS survey_versions (
    _id             VARCHAR(64)   PRIMARY KEY,
    survey_id       VARCHAR(64)   NOT NULL,
    version_num     INT           NOT NULL,
    title           VARCHAR(255)  NOT NULL,
    description     TEXT          DEFAULT NULL,
    questions_json  LONGTEXT      DEFAULT NULL,
    saved_by        VARCHAR(64)   DEFAULT '',
    saved_by_name   VARCHAR(255)  DEFAULT '',
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uidx_sv_ver (survey_id, version_num)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS survey_permissions (
    _id                 VARCHAR(64)   PRIMARY KEY,
    survey_id           VARCHAR(64)   NOT NULL,
    user_id             VARCHAR(64)   NOT NULL,
    user_name           VARCHAR(255)  DEFAULT '',
    user_email          VARCHAR(255)  DEFAULT '',
    can_view_responses  TINYINT(1)    NOT NULL DEFAULT 1,
    can_view_analytics  TINYINT(1)    NOT NULL DEFAULT 1,
    can_export          TINYINT(1)    NOT NULL DEFAULT 0,
    can_edit            TINYINT(1)    NOT NULL DEFAULT 0,
    granted_by          VARCHAR(64)   DEFAULT '',
    granted_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uidx_sp_su (survey_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS survey_responses (
    _id                 VARCHAR(64)   PRIMARY KEY,
    response_id         VARCHAR(64)   NOT NULL UNIQUE,
    survey_id           VARCHAR(64)   NOT NULL,
    version_num         INT           NOT NULL DEFAULT 1,
    answers_json        LONGTEXT      NOT NULL,
    ip_hash             VARCHAR(64)   DEFAULT '',
    ua_hash             VARCHAR(64)   DEFAULT '',
    respondent_user_id  VARCHAR(64)   DEFAULT '',
    submitted_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS survey_audit_logs (
    _id         VARCHAR(64)   PRIMARY KEY,
    survey_id   VARCHAR(64)   NOT NULL,
    action      VARCHAR(64)   NOT NULL,
    actor_id    VARCHAR(64)   DEFAULT '',
    actor_name  VARCHAR(255)  DEFAULT '',
    actor_role  VARCHAR(64)   DEFAULT '',
    details     TEXT          DEFAULT NULL,
    created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS result_publication_history (
    _id           VARCHAR(64)   PRIMARY KEY,
    comp_id       VARCHAR(64)   NOT NULL,
    event_id      VARCHAR(64)   DEFAULT '',
    action        VARCHAR(48)   NOT NULL,
    from_status   VARCHAR(48)   DEFAULT '',
    to_status     VARCHAR(48)   DEFAULT '',
    actor_id      VARCHAR(64)   DEFAULT '',
    actor_name    VARCHAR(255)  DEFAULT '',
    actor_role    VARCHAR(32)   DEFAULT '',
    remarks       TEXT          DEFAULT NULL,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS proctoring_events (
    _id              VARCHAR(64)   PRIMARY KEY,
    event_id         VARCHAR(64)   DEFAULT '',
    comp_id          VARCHAR(64)   NOT NULL,
    registration_id  VARCHAR(64)   NOT NULL,
    user_id          VARCHAR(64)   DEFAULT '',
    event_type       VARCHAR(48)   NOT NULL,
    inactive_ms      INT           DEFAULT 0,
    screenshot_file  VARCHAR(255)  DEFAULT '',
    meta_json        TEXT          DEFAULT NULL,
    client_ts        VARCHAR(40)   DEFAULT '',
    server_ts        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_sessions (
    _id         VARCHAR(64)   PRIMARY KEY,
    user_id     VARCHAR(64)   NOT NULL,
    sid         VARCHAR(80)   NOT NULL,
    sv          INT           DEFAULT 1,
    ip          VARCHAR(64)   DEFAULT '',
    user_agent  VARCHAR(255)  DEFAULT '',
    created_at  VARCHAR(32)   DEFAULT NULL,
    last_seen   VARCHAR(32)   DEFAULT NULL,
    revoked     TINYINT(1)    DEFAULT 0,
    INDEX idx_user_sessions_user (user_id),
    INDEX idx_user_sessions_sid (sid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
