-- =========================================================
-- DevSpire CRM - Module 3 (CRM-1.1) Part 3
-- Workspace Initialization & Verification
--
-- Idempotent migration for databases that already ran database.sql
-- (+ earlier migrations). Safe to run once against an existing
-- devspire_crm database. Every statement uses IF NOT EXISTS guards
-- so it is also safe to re-run.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- workspaces: idempotency flag so a workspace is only ever
-- seeded with default data once, no matter how many times
-- initialization is retried after a partial failure.
-- ---------------------------------------------------------
ALTER TABLE workspaces
    ADD COLUMN IF NOT EXISTS initialized TINYINT(1) NOT NULL DEFAULT 0 AFTER support_email,
    ADD COLUMN IF NOT EXISTS initialized_at DATETIME DEFAULT NULL AFTER initialized;

-- ---------------------------------------------------------
-- workspace_settings: default CRM settings, default enabled
-- modules, and default permission map seeded for every new
-- workspace. Simple key/value shape (same pattern already used
-- by plans.feature_limits) so it stays generic instead of one
-- rigid column per setting.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS workspace_settings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    workspace_id INT UNSIGNED NOT NULL,
    setting_key VARCHAR(100) NOT NULL,
    setting_value TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_wsettings_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_wsettings_workspace
        FOREIGN KEY (workspace_id) REFERENCES workspaces(id)
        ON DELETE CASCADE,
    UNIQUE KEY uq_workspace_setting (workspace_id, setting_key),
    INDEX idx_wsettings_tenant (tenant_id)
) ENGINE=InnoDB;

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- DROP TABLE IF EXISTS workspace_settings;
--
-- ALTER TABLE workspaces
--     DROP COLUMN IF EXISTS initialized_at,
--     DROP COLUMN IF EXISTS initialized;
