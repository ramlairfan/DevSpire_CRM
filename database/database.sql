-- =========================================================
-- DevSpire CRM - Sprint 01: Multi-Tenant Architecture
-- Database: devspire_crm
-- =========================================================

CREATE DATABASE IF NOT EXISTS devspire_crm
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE devspire_crm;

-- ---------------------------------------------------------
-- Table: tenants
-- One row per subscribing organization.
-- ---------------------------------------------------------
CREATE TABLE tenants (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_name VARCHAR(150) NOT NULL,
    industry VARCHAR(100) NOT NULL,
    status ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
    -- Added in Sprint 02, Module 1 (CRM-1.3) — Tenant Suspension &
    -- Access Locking. Reuses the existing `status` column as the
    -- single source of truth for access locking; these are the
    -- accompanying audit fields (who/when/why).
    suspension_reason VARCHAR(255) DEFAULT NULL,
    suspended_at DATETIME DEFAULT NULL,
    suspended_by INT UNSIGNED DEFAULT NULL,
    reactivated_at DATETIME DEFAULT NULL,
    -- Added in Module 3 (CRM-1.1) Part 2 — Tenant Setup & Onboarding Flow.
    -- Reuses the existing tenants table for org profile/settings instead of
    -- a parallel settings table, since these are 1:1 with a tenant.
    timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
    currency VARCHAR(3) NOT NULL DEFAULT 'USD',
    language VARCHAR(10) NOT NULL DEFAULT 'en',
    onboarding_completed TINYINT(1) NOT NULL DEFAULT 0,
    onboarding_completed_at DATETIME DEFAULT NULL,
    -- Added in Sprint 02, Module 2 (CRM-1.4) Part 1 — Tenant Branding
    -- backend foundation. Reuses the existing tenants table rather
    -- than a separate branding table, since these fields are 1:1
    -- with a tenant. `logo` is a path/URL placeholder only — logo
    -- upload itself is implemented in a later part.
    workspace_name VARCHAR(150) DEFAULT NULL,
    logo VARCHAR(255) DEFAULT NULL,
    support_email VARCHAR(150) DEFAULT NULL,
    reply_to_email VARCHAR(150) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_organization_name (organization_name)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: workspaces
-- Each tenant gets exactly one isolated workspace.
-- ---------------------------------------------------------
CREATE TABLE workspaces (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    workspace_name VARCHAR(150) NOT NULL,
    logo VARCHAR(255) DEFAULT NULL,
    support_email VARCHAR(150) DEFAULT NULL,
    -- Added in Module 3 (CRM-1.1) Part 3 — Workspace Initialization &
    -- Verification. Guards against re-seeding default workspace data.
    initialized TINYINT(1) NOT NULL DEFAULT 0,
    initialized_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_workspace_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    UNIQUE KEY uq_tenant_workspace (tenant_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: users
-- Every user (including tenant admins) belongs to exactly one tenant.
-- ---------------------------------------------------------
CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL,
    email VARCHAR(150) NOT NULL,
    password VARCHAR(255) NOT NULL,
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    UNIQUE KEY uq_tenant_email (tenant_id, email),
    INDEX idx_users_tenant (tenant_id)
) ENGINE=InnoDB;

-- Added in Sprint 02, Module 1 (CRM-1.3) — placed here (after `users`
-- exists) since tenants.suspended_by references users(id).
ALTER TABLE tenants
    ADD CONSTRAINT fk_tenant_suspended_by
        FOREIGN KEY (suspended_by) REFERENCES users(id)
        ON DELETE SET NULL;

-- ---------------------------------------------------------
-- Table: roles
-- Global role catalog, shared across all tenants.
-- ---------------------------------------------------------
CREATE TABLE roles (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role_name VARCHAR(50) NOT NULL,
    UNIQUE KEY uq_role_name (role_name)
) ENGINE=InnoDB;

INSERT INTO roles (role_name) VALUES
    ('Tenant Admin'),
    ('Manager'),
    ('Sales Agent'),
    ('Support Agent'),
    -- Sprint 02, Module 1 (CRM-1.3) — platform-level role. Only a user
    -- holding this role may suspend/reactivate a tenant.
    ('Super Admin');

-- ---------------------------------------------------------
-- Table: user_roles
-- Many-to-many link between users and roles (RBAC).
-- ---------------------------------------------------------
CREATE TABLE user_roles (
    user_id INT UNSIGNED NOT NULL,
    role_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, role_id),
    CONSTRAINT fk_userrole_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_userrole_role
        FOREIGN KEY (role_id) REFERENCES roles(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: email_log
-- Placeholder for the welcome email step (Sprint 01 stub).
-- Real SMTP delivery is a future module.
-- ---------------------------------------------------------
CREATE TABLE email_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    recipient_email VARCHAR(150) NOT NULL,
    subject VARCHAR(200) NOT NULL,
    body TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_emaillog_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: audit_log
-- Sprint 01 basic audit trail: Tenant Created, Workspace Created,
-- User Created, Role Assigned (see TenantService::onboardTenant).
-- Sprint 02, Module 3 (CRM-2.1) Part 3 added entity_type/entity_id/
-- ip_address/metadata (all nullable — every Sprint 01 call site that
-- only ever passed tenant/user/action/description keeps working
-- unchanged) so CRM audit events (Duplicate Detected, Duplicate
-- Override, Relationship Created/Updated/Removed, etc.) can record
-- which record they're about instead of only a free-text
-- description. See migration 009.
-- ---------------------------------------------------------
CREATE TABLE audit_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED DEFAULT NULL,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(50) DEFAULT NULL,
    entity_id INT UNSIGNED DEFAULT NULL,
    description TEXT,
    ip_address VARCHAR(45) DEFAULT NULL,
    metadata TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_auditlog_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_auditlog_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE SET NULL,
    INDEX idx_auditlog_tenant (tenant_id),
    -- Tenant-scoped "history for this record" lookup, e.g. every
    -- audit event for account #42.
    INDEX idx_auditlog_entity (tenant_id, entity_type, entity_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: plans
-- Global subscription plan catalog (Sprint 01 - Module 2, Phase 1).
-- ---------------------------------------------------------
CREATE TABLE plans (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_name VARCHAR(50) NOT NULL,
    price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    max_agents INT UNSIGNED NOT NULL,
    feature_limits TEXT,
    enabled_modules TEXT NOT NULL,
    UNIQUE KEY uq_plan_name (plan_name)
) ENGINE=InnoDB;

INSERT INTO plans (plan_name, price, max_agents, feature_limits, enabled_modules) VALUES
    ('Basic', 10.00, 5, 'Core CRM features', '["crm"]'),
    ('Pro', 25.00, 20, 'Core CRM features + automation', '["crm","helpdesk","reports"]'),
    ('Enterprise', 60.00, 100, 'All features + priority support', '["crm","helpdesk","reports","analytics"]');

-- ---------------------------------------------------------
-- Table: subscriptions
-- Each tenant holds exactly one active subscription, assigned the
-- Basic plan automatically at onboarding (see TenantService::onboardTenant).
-- ---------------------------------------------------------
CREATE TABLE subscriptions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    plan_id INT UNSIGNED NOT NULL,
    status ENUM('active', 'grace', 'suspended', 'cancelled') NOT NULL DEFAULT 'active',
    renewal_date DATE NOT NULL,
    grace_until DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_subscription_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_subscription_plan
        FOREIGN KEY (plan_id) REFERENCES plans(id),
    UNIQUE KEY uq_tenant_subscription (tenant_id),
    INDEX idx_subscription_plan (plan_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: invoices
-- One row per billing event (plan upgrade, renewal). Scoped by
-- tenant_id directly (in addition to subscription_id) to match this
-- project's existing tenant-isolation convention (see users, audit_log).
-- ---------------------------------------------------------
CREATE TABLE invoices (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    subscription_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    invoice_number VARCHAR(50) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    tax DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(10,2) NOT NULL,
    status ENUM('unpaid', 'paid', 'void') NOT NULL DEFAULT 'unpaid',
    invoice_date DATE NOT NULL,
    due_date DATE NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_invoice_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_invoice_subscription
        FOREIGN KEY (subscription_id) REFERENCES subscriptions(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_invoice_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,
    UNIQUE KEY uq_invoice_number (invoice_number),
    INDEX idx_invoices_tenant (tenant_id),
    INDEX idx_invoices_subscription (subscription_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: payments
-- One row per payment attempt against an invoice. No real payment
-- gateway exists in this project (same stub pattern as email_log for
-- SMTP), so payment_method/transaction_id are recorded as issued by
-- the internal billing flow rather than a third-party processor.
-- ---------------------------------------------------------
CREATE TABLE payments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    invoice_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    payment_method VARCHAR(50) NOT NULL,
    transaction_id VARCHAR(100) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    payment_status ENUM('success', 'failed', 'pending') NOT NULL DEFAULT 'success',
    payment_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_payment_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_payment_invoice
        FOREIGN KEY (invoice_id) REFERENCES invoices(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_payment_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,
    UNIQUE KEY uq_payment_transaction (transaction_id),
    INDEX idx_payments_tenant (tenant_id),
    INDEX idx_payments_invoice (invoice_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: proration_logs
-- Stores the calculation details behind every upgrade/downgrade.
-- ---------------------------------------------------------
CREATE TABLE proration_logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    subscription_id INT UNSIGNED NOT NULL,
    old_plan_id INT UNSIGNED NOT NULL,
    new_plan_id INT UNSIGNED NOT NULL,
    change_type ENUM('upgrade', 'downgrade') NOT NULL,
    cycle_days INT UNSIGNED NOT NULL,
    remaining_days INT UNSIGNED NOT NULL,
    unused_credit DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    new_plan_charge DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    net_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    invoice_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_proration_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_proration_subscription
        FOREIGN KEY (subscription_id) REFERENCES subscriptions(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_proration_old_plan
        FOREIGN KEY (old_plan_id) REFERENCES plans(id),
    CONSTRAINT fk_proration_new_plan
        FOREIGN KEY (new_plan_id) REFERENCES plans(id),
    CONSTRAINT fk_proration_invoice
        FOREIGN KEY (invoice_id) REFERENCES invoices(id)
        ON DELETE SET NULL,
    INDEX idx_proration_tenant (tenant_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: notifications
-- Database notifications for the reminder system (7/3/1 day + expiry)
-- and grace/suspension events. Email delivery is stubbed the same way
-- email_log stubs the welcome email (no SMTP exists in this project).
-- ---------------------------------------------------------
CREATE TABLE notifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    type VARCHAR(50) NOT NULL,
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notification_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_notification_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,
    INDEX idx_notifications_tenant (tenant_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: subscription_reminders
-- Tracks which reminder milestones have already fired for a
-- subscription's current cycle, so ReminderService never double-sends.
-- ---------------------------------------------------------
CREATE TABLE subscription_reminders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subscription_id INT UNSIGNED NOT NULL,
    reminder_type ENUM('7_day', '3_day', '1_day', 'expiry') NOT NULL,
    renewal_date DATE NOT NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reminder_subscription
        FOREIGN KEY (subscription_id) REFERENCES subscriptions(id)
        ON DELETE CASCADE,
    UNIQUE KEY uq_reminder_cycle (subscription_id, reminder_type, renewal_date)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: tenant_setup_tokens
-- Module 3 (CRM-1.1) Part 2 — single-use, expiring onboarding tokens
-- that let a newly-provisioned tenant admin complete first-time setup
-- without needing to log in first. Only a SHA-256 hash of the token is
-- stored (never the raw value), following the same principle as
-- password hashing elsewhere in this project.
-- ---------------------------------------------------------
CREATE TABLE tenant_setup_tokens (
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

-- ---------------------------------------------------------
-- Table: workspace_settings
-- Module 3 (CRM-1.1) Part 3 — default CRM settings, default enabled
-- modules, and default permission map seeded for every new workspace.
-- Generic key/value shape (same pattern as plans.feature_limits)
-- rather than one rigid column per setting.
-- ---------------------------------------------------------
CREATE TABLE workspace_settings (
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

-- ---------------------------------------------------------
-- Table: accounts
-- Sprint 02, Module 3 (CRM-2.1) Part 1 — Contact & Account
-- Management backend foundation. One row per company/organization
-- record owned by a tenant. Strict tenant isolation: every row
-- carries tenant_id and every query is scoped by it.
-- ---------------------------------------------------------
CREATE TABLE accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    company_name VARCHAR(150) NOT NULL,
    industry VARCHAR(100) DEFAULT NULL,
    website VARCHAR(255) DEFAULT NULL,
    phone VARCHAR(30) DEFAULT NULL,
    email VARCHAR(150) DEFAULT NULL,
    billing_address VARCHAR(255) DEFAULT NULL,
    shipping_address VARCHAR(255) DEFAULT NULL,
    city VARCHAR(100) DEFAULT NULL,
    state VARCHAR(100) DEFAULT NULL,
    country VARCHAR(100) DEFAULT NULL,
    postal_code VARCHAR(20) DEFAULT NULL,
    notes TEXT,
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_by INT UNSIGNED DEFAULT NULL,
    updated_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_account_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_account_created_by
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_account_updated_by
        FOREIGN KEY (updated_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    INDEX idx_accounts_tenant (tenant_id),
    INDEX idx_accounts_tenant_company (tenant_id, company_name),
    INDEX idx_accounts_tenant_status (tenant_id, status),
    INDEX idx_accounts_tenant_email (tenant_id, email),
    -- Sprint 02, Module 3 (CRM-2.1) Part 3: supports duplicate-
    -- detection lookups by website within a tenant. See migration 009.
    INDEX idx_accounts_tenant_website (tenant_id, website)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: contacts
-- Sprint 02, Module 3 (CRM-2.1) Part 1 — One Account -> Many
-- Contacts. account_id is nullable (a contact may stand alone with
-- no company yet); ON DELETE SET NULL preserves the contact if its
-- account is removed instead of cascading a destructive delete.
-- ---------------------------------------------------------
CREATE TABLE contacts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    account_id INT UNSIGNED DEFAULT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(150) DEFAULT NULL,
    phone VARCHAR(30) DEFAULT NULL,
    mobile VARCHAR(30) DEFAULT NULL,
    job_title VARCHAR(100) DEFAULT NULL,
    notes TEXT,
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_by INT UNSIGNED DEFAULT NULL,
    updated_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_contact_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_contact_account
        FOREIGN KEY (account_id) REFERENCES accounts(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_contact_created_by
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_contact_updated_by
        FOREIGN KEY (updated_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    INDEX idx_contacts_tenant (tenant_id),
    INDEX idx_contacts_tenant_account (tenant_id, account_id),
    INDEX idx_contacts_tenant_name (tenant_id, last_name, first_name),
    INDEX idx_contacts_tenant_email (tenant_id, email),
    -- Sprint 02, Module 3 (CRM-2.1) Part 3: supports duplicate-
    -- detection lookups by phone within a tenant. See migration 009.
    INDEX idx_contacts_tenant_phone (tenant_id, phone),
    INDEX idx_contacts_tenant_status (tenant_id, status)
) ENGINE=InnoDB;
