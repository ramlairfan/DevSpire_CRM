-- =========================================================
-- DevSpire CRM - Sprint 02, Module 03 (CRM-2.1) - Part 3
-- CRM Integration & Data Quality
--
-- Idempotent migration for databases that already ran database.sql
-- (+ earlier migrations, including 008). Safe to run once against an
-- existing devspire_crm database. Uses IF NOT EXISTS guards (MySQL
-- 8.0.29+, same convention as migration 007) so it is also safe to
-- re-run.
--
-- Scope: this migration does NOT create any new tables. Part 3 is
-- duplicate detection, relationship hardening, audit-log expansion,
-- and validation/security improvements on top of the existing
-- accounts/contacts tables from migration 008 — all of which fit the
-- existing schema. The two changes below are:
--   1. audit_log: add entity_type / entity_id / ip_address / metadata
--      columns so the expanded set of CRM audit events (Duplicate
--      Detected, Duplicate Override, Relationship Created/Updated/
--      Removed, etc.) can record what record they're about, not just
--      a free-text description. All four are nullable, so every
--      existing call to AuditLog::record() (Sprint 01 tenant/user
--      events, billing events, branding events, etc.) keeps working
--      unchanged.
--   2. accounts.website and contacts.phone get their own tenant-scoped
--      index, matching the pattern already used for
--      accounts.company_name/email and contacts.email in migration
--      008, so the new duplicate-detection lookups (by website, and
--      the tenant_id + "phone IS NOT NULL" candidate scan for the
--      by-phone check) run efficiently instead of a full tenant scan.
-- No UNIQUE constraint is added anywhere: duplicate detection here is
-- advisory (the user can explicitly choose "Continue Anyway"), not a
-- hard database-level uniqueness rule.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- audit_log: expanded CRM audit trail columns
-- ---------------------------------------------------------
ALTER TABLE audit_log
    ADD COLUMN IF NOT EXISTS entity_type VARCHAR(50) DEFAULT NULL AFTER action,
    ADD COLUMN IF NOT EXISTS entity_id INT UNSIGNED DEFAULT NULL AFTER entity_type,
    ADD COLUMN IF NOT EXISTS ip_address VARCHAR(45) DEFAULT NULL AFTER description,
    ADD COLUMN IF NOT EXISTS metadata TEXT DEFAULT NULL AFTER ip_address;

-- Tenant-scoped "history for this record" lookup — e.g. every audit
-- event for account #42 — the same access pattern future modules
-- (Leads, Opportunities, Helpdesk) will reuse.
ALTER TABLE audit_log
    ADD INDEX IF NOT EXISTS idx_auditlog_entity (tenant_id, entity_type, entity_id);

-- ---------------------------------------------------------
-- accounts / contacts: duplicate-detection support indexes
-- ---------------------------------------------------------
ALTER TABLE accounts
    ADD INDEX IF NOT EXISTS idx_accounts_tenant_website (tenant_id, website);

ALTER TABLE contacts
    ADD INDEX IF NOT EXISTS idx_contacts_tenant_phone (tenant_id, phone);

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- ALTER TABLE contacts DROP INDEX idx_contacts_tenant_phone;
-- ALTER TABLE accounts DROP INDEX idx_accounts_tenant_website;
-- ALTER TABLE audit_log DROP INDEX idx_auditlog_entity;
-- ALTER TABLE audit_log
--     DROP COLUMN metadata,
--     DROP COLUMN ip_address,
--     DROP COLUMN entity_id,
--     DROP COLUMN entity_type;
