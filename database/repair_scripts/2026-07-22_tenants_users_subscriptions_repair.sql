-- =========================================================
-- DevSpire CRM — Database Repair Script
-- Incident: tenants / users / subscriptions all report 0 rows while
-- plans has data; CRM routes fail with
-- "Your current plan does not include the "crm" module."
--
-- Root cause (verified against schema + code, not assumed):
--   - tenants/users/subscriptions are only ever populated together,
--     in one transaction, by TenantService::onboardTenant().
--   - Every tenant-scoped table has ON DELETE CASCADE back to
--     tenants(id) (workspaces, users, subscriptions, invoices,
--     payments, audit_log, notifications, tenant_setup_tokens,
--     workspace_settings, accounts, contacts).
--   - plans/roles are static reference data inserted directly by
--     database.sql, independent of any tenant — which is why they
--     still have rows.
--   - All three being empty together is the signature of rows being
--     removed from `tenants` (directly, or via a reset/TRUNCATE),
--     which cascaded the deletion through every table above.
--
-- This script deliberately does NOT fabricate a tenant, admin user,
-- or subscription with invented company/email/password values —
-- that data was real and was lost; inventing replacement values
-- would not "repair" anything, it would create fictional records.
--
-- What this script DOES do:
--   SECTION 1 — restores/guarantees the static reference data
--               (roles, plans) is complete. Safe, idempotent, no-ops
--               if already correct (this is the only "missing seed
--               data" that can legitimately be restored without
--               fabricating tenant-specific facts).
--   SECTION 2 — read-only verification queries to confirm the
--               current state and catch any remaining orphaned rows
--               anywhere in the tenant-scoped tables.
--   SECTION 3 — an OFF-BY-DEFAULT template for re-provisioning a
--               brand-new tenant + admin user, for use ONLY if there
--               is no backup to restore and you accept that this
--               creates a new organization (not a recovery of the
--               old one). You must edit the placeholder values
--               before running it.
--
-- Recommended order of operations:
--   1. Check whether a MySQL backup / binlog exists from before the
--      data loss and restore from that FIRST — it is the only way to
--      get the real tenant/user/subscription data back.
--   2. If no backup exists, run SECTION 1 (safe) and SECTION 2
--      (read-only) to confirm the resulting state.
--   3. Only then, if you truly need a working tenant and accept it
--      will be a new one, edit and run SECTION 3.
-- =========================================================

USE devspire_crm;

-- =========================================================
-- SECTION 1 — Restore / guarantee static reference data
-- Idempotent: uses INSERT IGNORE against each table's UNIQUE key,
-- so this is a safe no-op wherever a row already exists and only
-- inserts what is actually missing. Preserves all existing data.
-- =========================================================

-- roles: global catalog, UNIQUE KEY uq_role_name (role_name)
INSERT IGNORE INTO roles (role_name) VALUES
    ('Tenant Admin'),
    ('Manager'),
    ('Sales Agent'),
    ('Support Agent'),
    ('Super Admin');

-- plans: global catalog, UNIQUE KEY uq_plan_name (plan_name)
-- Values match the canonical definitions in database.sql exactly —
-- restored only if a plan row is missing entirely; existing rows
-- (e.g. if price was intentionally changed since) are left untouched.
INSERT IGNORE INTO plans (plan_name, price, max_agents, feature_limits, enabled_modules) VALUES
    ('Basic', 10.00, 5, 'Core CRM features', '["crm"]'),
    ('Pro', 25.00, 20, 'Core CRM features + automation', '["crm","helpdesk","reports"]'),
    ('Enterprise', 60.00, 100, 'All features + priority support', '["crm","helpdesk","reports","analytics"]');

-- =========================================================
-- SECTION 2 — Verification (read-only; run these and review output)
-- =========================================================

-- 2a. Row counts across every table that should have data in a
--     working installation. Confirms exactly what is/isn't empty.
SELECT 'tenants' AS table_name, COUNT(*) AS row_count FROM tenants
UNION ALL SELECT 'users', COUNT(*) FROM users
UNION ALL SELECT 'subscriptions', COUNT(*) FROM subscriptions
UNION ALL SELECT 'workspaces', COUNT(*) FROM workspaces
UNION ALL SELECT 'plans', COUNT(*) FROM plans
UNION ALL SELECT 'roles', COUNT(*) FROM roles
UNION ALL SELECT 'user_roles', COUNT(*) FROM user_roles
UNION ALL SELECT 'accounts', COUNT(*) FROM accounts
UNION ALL SELECT 'contacts', COUNT(*) FROM contacts
UNION ALL SELECT 'audit_log', COUNT(*) FROM audit_log;

-- 2b. Confirms the two reference tables required by onboardTenant()
--     are actually present (it hard-fails with a clear error itself
--     if either is missing — see TenantService.php lines 98-101 and
--     124-126 — but worth confirming directly here too).
SELECT COUNT(*) AS basic_plan_exists FROM plans WHERE plan_name = 'Basic';
SELECT COUNT(*) AS tenant_admin_role_exists FROM roles WHERE role_name = 'Tenant Admin';

-- 2c. Orphan scan — confirms no tenant-scoped row anywhere references
--     a tenant_id that no longer exists (would indicate a partial/
--     inconsistent cascade rather than a clean wipe). Every row
--     returned here is a genuine integrity problem to investigate
--     before doing anything else.
SELECT 'users' AS orphaned_in, COUNT(*) AS orphan_count
    FROM users u LEFT JOIN tenants t ON t.id = u.tenant_id WHERE t.id IS NULL
UNION ALL
SELECT 'subscriptions', COUNT(*)
    FROM subscriptions s LEFT JOIN tenants t ON t.id = s.tenant_id WHERE t.id IS NULL
UNION ALL
SELECT 'workspaces', COUNT(*)
    FROM workspaces w LEFT JOIN tenants t ON t.id = w.tenant_id WHERE t.id IS NULL
UNION ALL
SELECT 'accounts', COUNT(*)
    FROM accounts a LEFT JOIN tenants t ON t.id = a.tenant_id WHERE t.id IS NULL
UNION ALL
SELECT 'contacts', COUNT(*)
    FROM contacts c LEFT JOIN tenants t ON t.id = c.tenant_id WHERE t.id IS NULL;

-- 2d. Any subscription whose plan_id no longer resolves (would also
--     produce "plan does not include module" for a *different*
--     reason than an empty subscriptions table).
SELECT s.id AS subscription_id, s.tenant_id, s.plan_id
    FROM subscriptions s LEFT JOIN plans p ON p.id = s.plan_id
    WHERE p.id IS NULL;

-- =========================================================
-- SECTION 3 — OPTIONAL, OFF BY DEFAULT
-- Re-provisions ONE brand-new tenant + admin user + subscription,
-- matching exactly what TenantService::onboardTenant() itself would
-- create (organization, Basic-plan subscription, workspace, admin
-- user, Tenant Admin role assignment) — for use ONLY if you have
-- confirmed there is no backup to restore and you accept this
-- creates a NEW organization rather than recovering the lost one.
--
-- Preferred alternative: use the application's own onboarding flow
-- (the "onboard" page / TenantController::create()) instead of this
-- raw SQL — it additionally issues a first-time setup token and
-- writes the full audit trail (Tenant Created / Workspace Created /
-- User Created / Role Assigned) that this manual script does not.
--
-- Replace every REPLACE_ME_* value below, then remove the
-- surrounding comment markers to run.
-- =========================================================

/*
START TRANSACTION;

SET @org_name   = 'REPLACE_ME_ORGANIZATION_NAME';
SET @industry   = 'REPLACE_ME_INDUSTRY';
SET @admin_name = 'REPLACE_ME_ADMIN_FULL_NAME';
SET @admin_email = 'REPLACE_ME_ADMIN_EMAIL';
-- Must be a bcrypt hash from PHP's password_hash($plain, PASSWORD_DEFAULT) —
-- generate it with: php -r "echo password_hash('REPLACE_ME_PLAIN_PASSWORD', PASSWORD_DEFAULT), PHP_EOL;"
-- Never store a plaintext password here.
SET @admin_password_hash = 'REPLACE_ME_BCRYPT_HASH';

INSERT INTO tenants (organization_name, industry, status)
VALUES (@org_name, @industry, 'active');
SET @new_tenant_id = LAST_INSERT_ID();

INSERT INTO subscriptions (tenant_id, plan_id, status, renewal_date)
SELECT @new_tenant_id, id, 'active', DATE_ADD(CURDATE(), INTERVAL 30 DAY)
FROM plans WHERE plan_name = 'Basic';

INSERT INTO workspaces (tenant_id, workspace_name, support_email)
VALUES (@new_tenant_id, @org_name, @admin_email);

INSERT INTO users (tenant_id, name, email, password, status)
VALUES (@new_tenant_id, @admin_name, @admin_email, @admin_password_hash, 'active');
SET @new_user_id = LAST_INSERT_ID();

INSERT INTO user_roles (user_id, role_id)
SELECT @new_user_id, id FROM roles WHERE role_name = 'Tenant Admin';

INSERT INTO audit_log (tenant_id, user_id, action, description) VALUES
    (@new_tenant_id, NULL, 'Tenant Created', @org_name),
    (@new_tenant_id, @new_user_id, 'User Created', @admin_email),
    (@new_tenant_id, @new_user_id, 'Role Assigned', 'Tenant Admin');

COMMIT;

SELECT @new_tenant_id AS created_tenant_id, @new_user_id AS created_admin_user_id;
*/
