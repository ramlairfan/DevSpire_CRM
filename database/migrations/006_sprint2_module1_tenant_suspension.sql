-- =========================================================
-- DevSpire CRM - Sprint 02, Module 1 (CRM-1.3)
-- Tenant Suspension & Access Locking
--
-- Idempotent migration for databases that already ran database.sql
-- (+ earlier migrations). Safe to run once against an existing
-- devspire_crm database. Every statement uses IF NOT EXISTS guards
-- so it is also safe to re-run.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- tenants: suspension audit fields. Reuses the existing
-- tenants.status column (already ENUM('active','suspended')) as the
-- single source of truth for access locking — no new status/isolation
-- mechanism introduced.
-- ---------------------------------------------------------
ALTER TABLE tenants
    ADD COLUMN IF NOT EXISTS suspension_reason VARCHAR(255) DEFAULT NULL AFTER status,
    ADD COLUMN IF NOT EXISTS suspended_at DATETIME DEFAULT NULL AFTER suspension_reason,
    ADD COLUMN IF NOT EXISTS suspended_by INT UNSIGNED DEFAULT NULL AFTER suspended_at,
    ADD COLUMN IF NOT EXISTS reactivated_at DATETIME DEFAULT NULL AFTER suspended_by;

-- NOTE: MySQL does not support "ADD CONSTRAINT IF NOT EXISTS" — this
-- statement is safe to run once. On a re-run, drop the constraint
-- first (see rollback section) or skip this statement if it already
-- exists (check with: SHOW CREATE TABLE tenants;).
ALTER TABLE tenants
    ADD CONSTRAINT fk_tenant_suspended_by
        FOREIGN KEY (suspended_by) REFERENCES users(id)
        ON DELETE SET NULL;

-- ---------------------------------------------------------
-- roles: adds the platform-level "Super Admin" role to the existing
-- global role catalog (same table already used by Tenant Admin /
-- Manager / Sales Agent / Support Agent). A user is granted this role
-- the same way any role is granted (user_roles) — no parallel RBAC
-- system introduced. Only a Super Admin may suspend/reactivate tenants.
-- ---------------------------------------------------------
INSERT IGNORE INTO roles (role_name) VALUES ('Super Admin');

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- DELETE FROM roles WHERE role_name = 'Super Admin';
--
-- ALTER TABLE tenants
--     DROP FOREIGN KEY fk_tenant_suspended_by;
--
-- ALTER TABLE tenants
--     DROP COLUMN IF EXISTS reactivated_at,
--     DROP COLUMN IF EXISTS suspended_by,
--     DROP COLUMN IF EXISTS suspended_at,
--     DROP COLUMN IF EXISTS suspension_reason;
