-- =========================================================
-- DevSpire CRM - Sprint 02, Module 03 (CRM-2.1) - Part 1
-- Contact & Account Management - Backend Foundation & Database
--
-- Idempotent migration for databases that already ran database.sql
-- (+ earlier migrations). Safe to run once against an existing
-- devspire_crm database. CREATE TABLE uses IF NOT EXISTS so it is
-- also safe to re-run.
--
-- Scope: this is the foundational data layer for CRM-2.1. Every
-- future module that references a company/person (Leads,
-- Opportunities, Activities, Notes, Email Logging, Helpdesk,
-- Customer Portal, Reports, REST API) is expected to add its own
-- FK against accounts(id)/contacts(id) rather than this migration
-- anticipating them.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- Table: accounts
-- One row per company/organization record owned by a tenant.
-- Strict tenant isolation: every row carries tenant_id and every
-- query in models/Account.php filters on it (see AccountService /
-- AccountController — tenant_id is always taken from
-- Session::tenantId(), never a client-supplied value).
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS accounts (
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
    -- Reuses the same active/inactive convention as users.status
    -- rather than introducing a differently-named enum.
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_by INT UNSIGNED DEFAULT NULL,
    updated_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_account_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    -- created_by/updated_by are audit trail only (who acted), never
    -- used for access control. SET NULL keeps the account record
    -- intact even if the acting user is later removed.
    CONSTRAINT fk_account_created_by
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_account_updated_by
        FOREIGN KEY (updated_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    -- Tenant isolation index: every list/search query is scoped by
    -- tenant_id first.
    INDEX idx_accounts_tenant (tenant_id),
    -- Composite index: tenant-scoped name search/sort (the primary
    -- account list view) at thousands-of-rows scale.
    INDEX idx_accounts_tenant_company (tenant_id, company_name),
    -- Composite index: tenant-scoped status filtering (e.g. "active
    -- accounts only" lists).
    INDEX idx_accounts_tenant_status (tenant_id, status),
    -- Supports "find account by email within this tenant" lookups
    -- used by future Lead/Opportunity matching.
    INDEX idx_accounts_tenant_email (tenant_id, email)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: contacts
-- One row per person. A contact optionally belongs to one account
-- (One Account -> Many Contacts). account_id is nullable: an
-- enterprise CRM must support a standalone person record (no
-- company yet) without blocking data entry, and ON DELETE SET NULL
-- below preserves the contact (and everything that will later
-- reference it — activities, notes, tickets) if its account is
-- ever removed, rather than cascading a destructive delete onto
-- unrelated future modules.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS contacts (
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
    -- Enterprise-grade FK behavior for the Account -> Contacts
    -- relationship: SET NULL on delete (orphan, don't destroy, the
    -- contact) and CASCADE on update (an account's surrogate id
    -- never changes in practice, but this keeps the pair consistent
    -- if it ever does).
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
    -- Tenant isolation index.
    INDEX idx_contacts_tenant (tenant_id),
    -- Composite index: "all contacts for this account, tenant-scoped"
    -- — the lookup every future module (Activities, Notes, Helpdesk)
    -- will reuse to render a contact list under an account.
    INDEX idx_contacts_tenant_account (tenant_id, account_id),
    -- Composite index: tenant-scoped name search/sort (the primary
    -- contact list view) at thousands-of-rows scale.
    INDEX idx_contacts_tenant_name (tenant_id, last_name, first_name),
    -- Composite index: tenant-scoped email lookup (duplicate
    -- detection, future email-logging matching).
    INDEX idx_contacts_tenant_email (tenant_id, email),
    -- Composite index: tenant-scoped status filtering.
    INDEX idx_contacts_tenant_status (tenant_id, status)
) ENGINE=InnoDB;

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- DROP TABLE IF EXISTS contacts;
-- DROP TABLE IF EXISTS accounts;
