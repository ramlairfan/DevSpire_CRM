-- =========================================================
-- DevSpire CRM - Sprint 03, Module 3 - Configurable Pipeline
-- Stages & Deal Movement
--
-- Idempotent migration for databases that already ran database.sql
-- (+ migrations 002-009). Uses IF NOT EXISTS guards, same convention
-- as migration 007/009. Safe to re-run.
--
-- Scope:
--   1. pipeline_stages — per-tenant configurable sales pipeline.
--      Every tenant gets its own set of stages (name, order,
--      probability, color, won/lost terminal flags) instead of a
--      hardcoded global enum, so each org can rename/reorder/add
--      stages to match how they sell.
--   2. deals — one row per opportunity, linked to an Account and/or
--      Contact (both nullable — a deal can exist before either is
--      created), scoped to a pipeline_stages row. Moving a deal
--      between stages ("Deal Movement") is handled entirely in
--      DealService::moveDeal() and does NOT get its own history
--      table — it reuses the existing audit_log (entity_type='deal'),
--      the same pattern already established for the Contact Activity
--      Timeline (Sprint 03, Module 1), so DealController::timeline()
--      can offer an identical "Deal Timeline" panel for free.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- Table: pipeline_stages
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS pipeline_stages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    stage_name VARCHAR(100) NOT NULL,
    stage_order INT UNSIGNED NOT NULL DEFAULT 0,
    probability TINYINT UNSIGNED NOT NULL DEFAULT 0,
    color VARCHAR(20) NOT NULL DEFAULT '#0e7c86',
    is_won TINYINT(1) NOT NULL DEFAULT 0,
    is_lost TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_stage_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    UNIQUE KEY uq_tenant_stage_name (tenant_id, stage_name),
    INDEX idx_stages_tenant_order (tenant_id, stage_order)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: deals
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS deals (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    title VARCHAR(150) NOT NULL,
    account_id INT UNSIGNED DEFAULT NULL,
    contact_id INT UNSIGNED DEFAULT NULL,
    stage_id INT UNSIGNED NOT NULL,
    value DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    currency VARCHAR(3) NOT NULL DEFAULT 'USD',
    expected_close_date DATE DEFAULT NULL,
    owner_id INT UNSIGNED DEFAULT NULL,
    status ENUM('open', 'won', 'lost') NOT NULL DEFAULT 'open',
    lost_reason VARCHAR(255) DEFAULT NULL,
    notes TEXT,
    created_by INT UNSIGNED DEFAULT NULL,
    updated_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_deal_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_deal_account
        FOREIGN KEY (account_id) REFERENCES accounts(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_deal_contact
        FOREIGN KEY (contact_id) REFERENCES contacts(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_deal_stage
        FOREIGN KEY (stage_id) REFERENCES pipeline_stages(id)
        ON DELETE RESTRICT
        ON UPDATE CASCADE,
    CONSTRAINT fk_deal_owner
        FOREIGN KEY (owner_id) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_deal_created_by
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_deal_updated_by
        FOREIGN KEY (updated_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    INDEX idx_deals_tenant (tenant_id),
    INDEX idx_deals_tenant_stage (tenant_id, stage_id),
    INDEX idx_deals_tenant_status (tenant_id, status),
    INDEX idx_deals_tenant_owner (tenant_id, owner_id),
    INDEX idx_deals_tenant_account (tenant_id, account_id),
    INDEX idx_deals_tenant_contact (tenant_id, contact_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Seed default pipeline stages for every tenant that doesn't
-- already have any (new tenants going forward are seeded the same
-- way by PipelineService::ensureDefaultStages(), called from
-- DealController/PipelineController the first time either is hit —
-- this INSERT just backfills tenants that existed before this
-- migration ran).
-- ---------------------------------------------------------
INSERT INTO pipeline_stages (tenant_id, stage_name, stage_order, probability, color, is_won, is_lost)
SELECT t.id, s.stage_name, s.stage_order, s.probability, s.color, s.is_won, s.is_lost
FROM tenants t
CROSS JOIN (
    SELECT 'New' AS stage_name, 1 AS stage_order, 10 AS probability, '#6b7280' AS color, 0 AS is_won, 0 AS is_lost
    UNION ALL SELECT 'Qualified', 2, 25, '#0e7c86', 0, 0
    UNION ALL SELECT 'Proposal Sent', 3, 50, '#2563eb', 0, 0
    UNION ALL SELECT 'Negotiation', 4, 75, '#d97706', 0, 0
    UNION ALL SELECT 'Closed Won', 5, 100, '#1b7a3d', 1, 0
    UNION ALL SELECT 'Closed Lost', 6, 0, '#c0392b', 0, 1
) s
WHERE NOT EXISTS (
    SELECT 1 FROM pipeline_stages ps WHERE ps.tenant_id = t.id
);

-- =========================================================
-- Rollback (manual)
-- =========================================================
-- DROP TABLE IF EXISTS deals;
-- DROP TABLE IF EXISTS pipeline_stages;
