-- AISU Share & Earn (Referral & Commission System) + Event Referral Commission (2026-12-20)
-- Safe, additive migration preserving all existing records and IDs.

CREATE TABLE IF NOT EXISTS referrals (
    _id                      VARCHAR(64)    PRIMARY KEY,
    referrer_user_id         VARCHAR(64)    NOT NULL,
    referrer_official_id     VARCHAR(64)    NOT NULL,
    referrer_name            VARCHAR(255)   NOT NULL DEFAULT '',
    referrer_role            VARCHAR(32)    NOT NULL DEFAULT 'user',
    referrer_level           VARCHAR(64)    DEFAULT '',
    referrer_state           VARCHAR(128)   DEFAULT '',
    referrer_district        VARCHAR(128)   DEFAULT '',
    source                   VARCHAR(64)    DEFAULT 'referral_link',
    referred_user_id         VARCHAR(64)    DEFAULT NULL,
    referred_registration_id VARCHAR(64)    NOT NULL,
    category                 VARCHAR(40)    NOT NULL,
    event_id                 VARCHAR(64)    DEFAULT '',
    payment_amount           DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
    payment_status           VARCHAR(32)    NOT NULL DEFAULT 'pending',
    commission_pct           DECIMAL(5,2)   NOT NULL DEFAULT 0.00,
    commission_amount        DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
    block_number             INT            NOT NULL DEFAULT 0,
    eligibility_status       VARCHAR(40)    NOT NULL DEFAULT 'pending_payment',
    registration_date        DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at               DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at               DATETIME       DEFAULT NULL,
    UNIQUE KEY uidx_ref_cat_reg (category, referred_registration_id),
    KEY idx_ref_referrer (referrer_user_id),
    KEY idx_ref_official (referrer_official_id),
    KEY idx_ref_event (event_id),
    KEY idx_ref_status (eligibility_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_payouts (
    _id                  VARCHAR(64)    PRIMARY KEY,
    referrer_user_id     VARCHAR(64)    NOT NULL,
    referrer_official_id VARCHAR(64)    NOT NULL,
    amount_paid          DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
    payment_mode         VARCHAR(64)    DEFAULT '',
    payment_ref          VARCHAR(128)   NOT NULL,
    payment_date         DATE           NOT NULL,
    status               VARCHAR(32)    NOT NULL DEFAULT 'paid',
    remarks              TEXT           DEFAULT NULL,
    recorded_by          VARCHAR(64)    DEFAULT NULL,
    recorded_by_name     VARCHAR(255)   DEFAULT '',
    created_at           DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uidx_rp_payref (payment_ref),
    KEY idx_rp_referrer (referrer_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE events
    ADD COLUMN IF NOT EXISTS referral_commission_pct      DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    ADD COLUMN IF NOT EXISTS referral_commission_approved TINYINT(1)   NOT NULL DEFAULT 0;

ALTER TABLE event_registrations
    ADD COLUMN IF NOT EXISTS referral_code VARCHAR(64) DEFAULT '';

ALTER TABLE student_members
    ADD COLUMN IF NOT EXISTS referral_code VARCHAR(64) DEFAULT '';

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS referred_by_code VARCHAR(64) DEFAULT '';
