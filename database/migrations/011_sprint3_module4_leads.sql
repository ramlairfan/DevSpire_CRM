-- =========================================================
-- DevSpire CRM - Sprint 03, Module 4 - Lead Capture &
-- Auto-Routing Engine
--
-- Idempotent migration, same IF NOT EXISTS convention as 007/009/010.
--
-- Scope:
--   1. tenants.lead_api_key — a per-tenant public token used by the
--      unauthenticated POST ?action=capture-lead endpoint (external
--      website forms / webhooks post leads in without a login,
--      identifying themselves by this key, the same "public key"
--      pattern already used for tenant_setup_tokens but readable/
--      regenerable by the Tenant Admin rather than single-use).
--   2. leads — one row per captured lead.
--   3. lead_routing_rules — tenant-configurable "if field X matches
--      value Y, assign to user Z" rules, evaluated in priority order.
--   4. lead_routing_state — one row per tenant, tracks the last
--      agent a lead was round-robin-assigned to, so the fallback
--      (no rule matched) rotates evenly across active Sales Agents.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- tenants: public lead-capture key
-- ---------------------------------------------------------
ALTER TABLE tenants
    ADD COLUMN IF NOT EXISTS lead_api_key CHAR(40) DEFAULT NULL AFTER reply_to_email;

ALTER TABLE tenants
    ADD UNIQUE INDEX IF NOT EXISTS uq_tenant_lead_api_key (lead_api_key);

-- Backfill a key for every existing tenant that doesn't have one yet.
UPDATE tenants
SET lead_api_key = SHA2(CONCAT(id, '-', UUID(), '-', NOW(6)), 256)
WHERE lead_api_key IS NULL;

-- SHA2(...,256) is 64 hex chars; trim to the column's 40-char width.
UPDATE tenants
SET lead_api_key = SUBSTRING(lead_api_key, 1, 40)
WHERE CHAR_LENGTH(lead_api_key) > 40;

-- ---------------------------------------------------------
-- Table: leads
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS leads (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) DEFAULT NULL,
    email VARCHAR(150) DEFAULT NULL,
    phone VARCHAR(30) DEFAULT NULL,
    company VARCHAR(150) DEFAULT NULL,
    source VARCHAR(50) NOT NULL DEFAULT 'manual',
    message TEXT,
    status ENUM('new', 'contacted', 'qualified', 'disqualified', 'converted') NOT NULL DEFAULT 'new',
    assigned_to INT UNSIGNED DEFAULT NULL,
    routed_by_rule_id INT UNSIGNED DEFAULT NULL,
    converted_account_id INT UNSIGNED DEFAULT NULL,
    converted_contact_id INT UNSIGNED DEFAULT NULL,
    converted_deal_id INT UNSIGNED DEFAULT NULL,
    created_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_lead_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_lead_assigned_to
        FOREIGN KEY (assigned_to) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_lead_converted_account
        FOREIGN KEY (converted_account_id) REFERENCES accounts(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_lead_converted_contact
        FOREIGN KEY (converted_contact_id) REFERENCES contacts(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_lead_converted_deal
        FOREIGN KEY (converted_deal_id) REFERENCES deals(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_lead_created_by
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    INDEX idx_leads_tenant (tenant_id),
    INDEX idx_leads_tenant_status (tenant_id, status),
    INDEX idx_leads_tenant_assigned (tenant_id, assigned_to),
    INDEX idx_leads_tenant_email (tenant_id, email)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: lead_routing_rules
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS lead_routing_rules (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    rule_name VARCHAR(100) NOT NULL,
    match_field ENUM('source', 'company', 'email_domain') NOT NULL,
    match_value VARCHAR(150) NOT NULL,
    assign_to_user_id INT UNSIGNED NOT NULL,
    priority INT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_routingrule_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_routingrule_user
        FOREIGN KEY (assign_to_user_id) REFERENCES users(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    INDEX idx_routingrules_tenant (tenant_id),
    INDEX idx_routingrules_tenant_priority (tenant_id, priority)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: lead_routing_state
-- One row per tenant; tracks round-robin cursor.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS lead_routing_state (
    tenant_id INT UNSIGNED PRIMARY KEY,
    last_assigned_user_id INT UNSIGNED DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_routingstate_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_routingstate_user
        FOREIGN KEY (last_assigned_user_id) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- Rollback (manual)
-- =========================================================
-- DROP TABLE IF EXISTS lead_routing_state;
-- DROP TABLE IF EXISTS lead_routing_rules;
-- DROP TABLE IF EXISTS leads;
-- ALTER TABLE tenants DROP INDEX uq_tenant_lead_api_key, DROP COLUMN lead_api_key;
