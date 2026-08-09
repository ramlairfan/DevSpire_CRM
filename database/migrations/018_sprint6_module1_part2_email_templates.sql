-- =========================================================
-- DevSpire CRM - Sprint 06, Module 1, Part 2
-- Email Template System
--
-- Idempotent migration for databases that already ran database.sql
-- + migrations 001-017. Safe to run once against an existing
-- devspire_crm database; CREATE TABLE uses IF NOT EXISTS the same
-- way migrations 007-012 do.
--
-- Scope: this project has no existing email-template table (checked
-- against the current database.sql / migrations 001-017), so this
-- migration creates exactly one new table. No other schema changes
-- are required — Part 2 reuses email_log, contacts, deals, accounts,
-- and users as-is.
--
--   email_templates
--     id             - PK
--     tenant_id      - owning tenant (strict isolation, same
--                        convention as accounts/contacts/email_log)
--     template_name  - display name; unique per tenant so
--                        EmailTemplateService can reject duplicates
--                        the same way AccountService checks
--                        company_name/website
--     email_subject  - subject line, may contain {{placeholder}}
--                        tokens (see EmailTemplateService::render())
--     email_body     - body, may contain {{placeholder}} tokens
--     is_active       - active templates are the only ones offered
--                        in the "Send Email" compose dropdown
--     created_by     - audit trail only, never used for access
--                        control (same convention as accounts.created_by)
--     created_at / updated_at - standard audit columns, present on
--                        every other CRM table
-- =========================================================

USE devspire_crm;

CREATE TABLE IF NOT EXISTS email_templates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    template_name VARCHAR(150) NOT NULL,
    email_subject VARCHAR(200) NOT NULL,
    email_body TEXT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_emailtemplate_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    -- Audit trail only (who created it), never used for access
    -- control — same convention as accounts.created_by.
    CONSTRAINT fk_emailtemplate_created_by
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    -- Tenant isolation index: every list/lookup query is scoped by
    -- tenant_id first, same as every other CRM table.
    INDEX idx_emailtemplates_tenant (tenant_id),
    -- Composite index: tenant-scoped active-templates lookup, the
    -- exact query the "Send Email" compose dropdown runs.
    INDEX idx_emailtemplates_tenant_active (tenant_id, is_active),
    -- Enforces "duplicate template names prevented within the same
    -- tenant" at the database level, belt-and-braces alongside the
    -- application check in EmailTemplateService::createTemplate() /
    -- updateTemplate() (same pattern as email_log's
    -- uq_emaillog_ticket_message in migration 013).
    UNIQUE INDEX uq_emailtemplates_tenant_name (tenant_id, template_name)
) ENGINE=InnoDB;

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- DROP TABLE IF EXISTS email_templates;
