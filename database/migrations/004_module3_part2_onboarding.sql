-- =========================================================
-- DevSpire CRM - Module 3 (CRM-1.1) Part 2
-- Tenant Setup & Onboarding Flow
--
-- Idempotent migration for databases that already ran database.sql
-- (+ any earlier migrations). Safe to run once against an existing
-- devspire_crm database. Every statement uses IF NOT EXISTS guards
-- so it is also safe to re-run.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- tenants: organization-profile-completion fields + onboarding status.
-- Reuses the existing tenants table (already holds organization_name
-- and industry) instead of introducing a parallel settings table.
-- ---------------------------------------------------------
ALTER TABLE tenants
    ADD COLUMN IF NOT EXISTS timezone VARCHAR(64) NOT NULL DEFAULT 'UTC' AFTER status,
    ADD COLUMN IF NOT EXISTS currency VARCHAR(3) NOT NULL DEFAULT 'USD' AFTER timezone,
    ADD COLUMN IF NOT EXISTS language VARCHAR(10) NOT NULL DEFAULT 'en' AFTER currency,
    ADD COLUMN IF NOT EXISTS onboarding_completed TINYINT(1) NOT NULL DEFAULT 0 AFTER language,
    ADD COLUMN IF NOT EXISTS onboarding_completed_at DATETIME DEFAULT NULL AFTER onboarding_completed;

-- ---------------------------------------------------------
-- tenant_setup_tokens: secure, single-use, expiring onboarding tokens.
-- Only a SHA-256 hash of the raw token is ever stored.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS tenant_setup_tokens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_setuptoken_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_setuptoken_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,
    UNIQUE KEY uq_setuptoken_hash (token_hash),
    INDEX idx_setuptoken_tenant (tenant_id)
) ENGINE=InnoDB;

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- DROP TABLE IF EXISTS tenant_setup_tokens;
--
-- ALTER TABLE tenants
--     DROP COLUMN IF EXISTS onboarding_completed_at,
--     DROP COLUMN IF EXISTS onboarding_completed,
--     DROP COLUMN IF EXISTS language,
--     DROP COLUMN IF EXISTS currency,
--     DROP COLUMN IF EXISTS timezone;
