-- =========================================================
-- DevSpire CRM - Sprint 02, Module 2 (CRM-1.4) - Part 1
-- Tenant Branding - Backend Foundation
--
-- Idempotent migration for databases that already ran database.sql
-- (+ earlier migrations). Safe to run once against an existing
-- devspire_crm database. Every statement uses IF NOT EXISTS guards
-- so it is also safe to re-run.
--
-- Scope: adds the branding columns only. Logo upload, UI pages,
-- customer-portal branding, and email branding are later parts and
-- are not part of this migration.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- tenants: branding fields. Reuses the existing tenants table
-- (already the tenant's settings record — see the Module 3 CRM-1.1
-- Part 2 profile fields above it) instead of a separate branding
-- table, since these fields are 1:1 with a tenant.
-- ---------------------------------------------------------
ALTER TABLE tenants
    ADD COLUMN IF NOT EXISTS workspace_name VARCHAR(150) DEFAULT NULL AFTER onboarding_completed_at,
    ADD COLUMN IF NOT EXISTS logo VARCHAR(255) DEFAULT NULL AFTER workspace_name,
    ADD COLUMN IF NOT EXISTS support_email VARCHAR(150) DEFAULT NULL AFTER logo,
    ADD COLUMN IF NOT EXISTS reply_to_email VARCHAR(150) DEFAULT NULL AFTER support_email;

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- ALTER TABLE tenants
--     DROP COLUMN IF EXISTS reply_to_email,
--     DROP COLUMN IF EXISTS support_email,
--     DROP COLUMN IF EXISTS logo,
--     DROP COLUMN IF EXISTS workspace_name;
