-- =========================================================
-- DevSpire CRM - Sprint 04 - Helpdesk: Inbound Email-to-Ticket
-- Engine & Ticket Categorization/Priority System
--
-- Idempotent migration, same IF NOT EXISTS convention as 007/009/010/011.
--
-- Scope:
--   1. tenants.ticket_api_key — public token identifying which
--      tenant an inbound-parse webhook (Postmark/Mailgun/SendGrid
--      style) belongs to. Same pattern as tenants.lead_api_key
--      (migration 011), just for the support inbox instead of the
--      lead capture form.
--   2. ticket_categories — tenant-configurable categories (e.g.
--      Billing, Bug Report, Feature Request), analogous to
--      pipeline_stages but without ordering/probability — just a
--      name and a color.
--   3. tickets — one row per support ticket, created either by the
--      inbound email webhook or manually inside the app.
--   4. ticket_routing_rules — "if sender/subject matches X, set
--      category/priority/assignee" rules, evaluated in priority
--      order, same shape as lead_routing_rules.
--   5. ticket_routing_state — round-robin cursor for the "no rule
--      matched" fallback across active Support Agents, same shape
--      as lead_routing_state.
--   6. ticket_messages — the ticket's conversation: the original
--      inbound email body becomes the first message, agents can add
--      public replies or internal-only notes after that.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- tenants: public inbound-email webhook key
-- ---------------------------------------------------------
ALTER TABLE tenants
    ADD COLUMN IF NOT EXISTS ticket_api_key CHAR(40) DEFAULT NULL AFTER lead_api_key;

ALTER TABLE tenants
    ADD UNIQUE INDEX IF NOT EXISTS uq_tenant_ticket_api_key (ticket_api_key);

UPDATE tenants
SET ticket_api_key = SUBSTRING(SHA2(CONCAT(id, '-ticket-', UUID(), '-', NOW(6)), 256), 1, 40)
WHERE ticket_api_key IS NULL;

-- ---------------------------------------------------------
-- Table: ticket_categories
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    category_name VARCHAR(100) NOT NULL,
    color VARCHAR(20) NOT NULL DEFAULT '#0e7c86',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ticketcategory_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    UNIQUE KEY uq_tenant_category_name (tenant_id, category_name)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: tickets
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS tickets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    subject VARCHAR(200) NOT NULL,
    description TEXT,
    status ENUM('open', 'pending', 'resolved', 'closed') NOT NULL DEFAULT 'open',
    priority ENUM('low', 'medium', 'high', 'urgent') NOT NULL DEFAULT 'medium',
    category_id INT UNSIGNED DEFAULT NULL,
    source ENUM('email', 'manual', 'api') NOT NULL DEFAULT 'manual',
    requester_name VARCHAR(150) DEFAULT NULL,
    requester_email VARCHAR(150) DEFAULT NULL,
    account_id INT UNSIGNED DEFAULT NULL,
    contact_id INT UNSIGNED DEFAULT NULL,
    assigned_to INT UNSIGNED DEFAULT NULL,
    routed_by_rule_id INT UNSIGNED DEFAULT NULL,
    created_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ticket_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_ticket_category
        FOREIGN KEY (category_id) REFERENCES ticket_categories(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_ticket_account
        FOREIGN KEY (account_id) REFERENCES accounts(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_ticket_contact
        FOREIGN KEY (contact_id) REFERENCES contacts(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_ticket_assigned_to
        FOREIGN KEY (assigned_to) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_ticket_created_by
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    INDEX idx_tickets_tenant (tenant_id),
    INDEX idx_tickets_tenant_status (tenant_id, status),
    INDEX idx_tickets_tenant_priority (tenant_id, priority),
    INDEX idx_tickets_tenant_assigned (tenant_id, assigned_to),
    INDEX idx_tickets_tenant_category (tenant_id, category_id),
    INDEX idx_tickets_tenant_email (tenant_id, requester_email)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: ticket_routing_rules
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_routing_rules (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    rule_name VARCHAR(100) NOT NULL,
    match_field ENUM('sender_email', 'sender_domain', 'subject_keyword') NOT NULL,
    match_value VARCHAR(150) NOT NULL,
    set_category_id INT UNSIGNED DEFAULT NULL,
    set_priority ENUM('low', 'medium', 'high', 'urgent') DEFAULT NULL,
    assign_to_user_id INT UNSIGNED DEFAULT NULL,
    priority INT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ticketrule_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_ticketrule_category
        FOREIGN KEY (set_category_id) REFERENCES ticket_categories(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_ticketrule_user
        FOREIGN KEY (assign_to_user_id) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    INDEX idx_ticketrules_tenant (tenant_id),
    INDEX idx_ticketrules_tenant_priority (tenant_id, priority)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: ticket_routing_state (round-robin cursor)
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_routing_state (
    tenant_id INT UNSIGNED PRIMARY KEY,
    last_assigned_user_id INT UNSIGNED DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ticketroutingstate_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_ticketroutingstate_user
        FOREIGN KEY (last_assigned_user_id) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: ticket_messages (conversation thread)
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    ticket_id INT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    is_internal TINYINT(1) NOT NULL DEFAULT 0,
    author_user_id INT UNSIGNED DEFAULT NULL,
    sender_email VARCHAR(150) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ticketmessage_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_ticketmessage_ticket
        FOREIGN KEY (ticket_id) REFERENCES tickets(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_ticketmessage_author
        FOREIGN KEY (author_user_id) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    INDEX idx_ticketmessages_ticket (ticket_id, created_at)
) ENGINE=InnoDB;

-- =========================================================
-- Rollback (manual)
-- =========================================================
-- DROP TABLE IF EXISTS ticket_messages;
-- DROP TABLE IF EXISTS ticket_routing_state;
-- DROP TABLE IF EXISTS ticket_routing_rules;
-- DROP TABLE IF EXISTS tickets;
-- DROP TABLE IF EXISTS ticket_categories;
-- ALTER TABLE tenants DROP INDEX uq_tenant_ticket_api_key, DROP COLUMN ticket_api_key;
