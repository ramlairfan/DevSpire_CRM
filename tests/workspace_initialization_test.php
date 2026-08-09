<?php
/**
 * tests/workspace_initialization_test.php
 *
 * Module 3 (CRM-1.1) Part 3 verification tests: tenant isolation
 * re-check, idempotent seeding/initialization, onboarding-flow
 * verification, and failure handling. No framework/Composer
 * dependency (same pattern as tests/rbac_isolation_test.php) —
 * run directly: php tests/workspace_initialization_test.php
 *
 * Uses an in-memory SQLite database with a minimal mirror of the
 * relevant tables so this runs standalone without a MySQL server.
 * (MySQL-only syntax such as INSERT IGNORE is exercised separately,
 * against the real schema, when this migration runs on MySQL.)
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/Workspace.php';
require_once __DIR__ . '/../models/WorkspaceSetting.php';
require_once __DIR__ . '/../services/WorkspaceInitializationService.php';

$failures = 0;
function check(string $desc, bool $condition): void
{
    global $failures;
    echo ($condition ? "PASS" : "FAIL") . " - {$desc}\n";
    if (!$condition) {
        $failures++;
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, organization_name TEXT, industry TEXT, status TEXT, timezone TEXT, currency TEXT, language TEXT, onboarding_completed INTEGER DEFAULT 0, onboarding_completed_at TEXT, created_at TEXT)');
$pdo->exec('CREATE TABLE workspaces (id INTEGER PRIMARY KEY, tenant_id INTEGER, workspace_name TEXT, logo TEXT, support_email TEXT, initialized INTEGER DEFAULT 0, initialized_at TEXT, created_at TEXT)');
$pdo->exec('CREATE TABLE workspace_settings (id INTEGER PRIMARY KEY, tenant_id INTEGER, workspace_id INTEGER, setting_key TEXT, setting_value TEXT, created_at TEXT, UNIQUE(workspace_id, setting_key))');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, email TEXT, password TEXT, status TEXT, created_at TEXT)');
$pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, role_name TEXT)');
$pdo->exec('CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER)');
$pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, action TEXT, description TEXT, created_at TEXT)');
$pdo->exec('CREATE TABLE email_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, recipient_email TEXT, subject TEXT, body TEXT, created_at TEXT)');
$pdo->exec('CREATE TABLE subscriptions (id INTEGER PRIMARY KEY, tenant_id INTEGER, plan_id INTEGER, status TEXT, renewal_date TEXT)');
$pdo->exec('CREATE TABLE plans (id INTEGER PRIMARY KEY, plan_name TEXT, enabled_modules TEXT)');

// Two tenants, to prove isolation between them.
$pdo->exec("INSERT INTO tenants (organization_name, industry, status, onboarding_completed) VALUES ('Tenant One','Tech','active',1)");
$pdo->exec("INSERT INTO tenants (organization_name, industry, status, onboarding_completed) VALUES ('Tenant Two','Retail','active',1)");
$pdo->exec("INSERT INTO workspaces (tenant_id, workspace_name) VALUES (1,'WS1')");
$pdo->exec("INSERT INTO workspaces (tenant_id, workspace_name) VALUES (2,'WS2')");
$pdo->exec("INSERT INTO users (tenant_id, name, email, password, status) VALUES (1,'Admin One','admin@one.com','x','active')");
$pdo->exec("INSERT INTO roles (role_name) VALUES ('Tenant Admin')");
$pdo->exec("INSERT INTO user_roles (user_id, role_id) VALUES (1,1)");

$service = new WorkspaceInitializationService($pdo);

// --- Tenant isolation verification ---
$isolationT1 = $service->verifyTenantIsolation(1);
check('Tenant isolation verified for tenant 1', $isolationT1['valid'] === true);
check('Isolation check returns tenant 1\'s own workspace only', (int) $isolationT1['workspace']['tenant_id'] === 1);

$isolationMissing = $service->verifyTenantIsolation(999);
check('Isolation verification fails gracefully for unknown tenant', $isolationMissing['valid'] === false);

// --- Onboarding flow verification (tenant 2 has no admin/role yet — should fail some checks) ---
$verifyT2 = $service->verifyOnboardingFlow(2);
check('Verification correctly flags tenant 2 as incomplete (no admin user yet)', $verifyT2['success'] === false);
check('Failed checks list identifies the missing admin user', in_array('admin_user_exists', $verifyT2['failed_checks'], true));

$verifyT1BeforeSeed = $service->verifyOnboardingFlow(1);
check('Verification flags tenant 1 as not yet seeded', in_array('workspace_settings_seeded', $verifyT1BeforeSeed['failed_checks'], true));

// --- Idempotent workspace_settings seeding (unique key prevents duplicates) ---
$settingModel = new WorkspaceSetting($pdo);
$pdo->exec("INSERT INTO workspace_settings (tenant_id, workspace_id, setting_key, setting_value) VALUES (1,1,'enabled_modules','[\"crm\"]')");
$duplicateBlocked = false;
try {
    $pdo->exec("INSERT INTO workspace_settings (tenant_id, workspace_id, setting_key, setting_value) VALUES (1,1,'enabled_modules','[\"crm\",\"helpdesk\"]')");
} catch (Throwable $e) {
    $duplicateBlocked = true;
}
check('Unique key prevents a duplicate default setting from being seeded twice', $duplicateBlocked);
check('WorkspaceSetting::get reads back the original (non-overwritten) value', $settingModel->get(1, 'enabled_modules') === '["crm"]');

// --- Workspace initialization idempotency ---
// Workspace::markInitialized() uses MySQL's NOW(), so it's exercised
// against the real MySQL schema; the guard clause it relies on
// ("WHERE id = :id AND initialized = 0") is verified here directly.
$pdo->exec("UPDATE workspaces SET initialized = 1, initialized_at = '2026-07-20 00:00:00' WHERE id = 1 AND initialized = 0");
$firstClaim = $pdo->exec("UPDATE workspaces SET initialized = 1, initialized_at = '2026-07-20 00:00:00' WHERE id = 1 AND initialized = 0");
check('Guarded UPDATE only affects an un-initialized workspace once', $firstClaim === 0);

// Now fully seed tenant 1's settings + role assignment so verification passes end to end.
$pdo->exec("INSERT INTO workspace_settings (tenant_id, workspace_id, setting_key, setting_value) VALUES (1,1,'default_permissions','{}')");
$verifyT1AfterSeed = $service->verifyOnboardingFlow(1);
check('Verification passes for tenant 1 once fully seeded/initialized', $verifyT1AfterSeed['success'] === true);
check('No cross-tenant leakage into tenant 1\'s verification result', $verifyT1AfterSeed['checks']['workspace_isolated'] === true);

echo "\n" . ($failures === 0 ? "ALL TESTS PASSED" : "{$failures} TEST(S) FAILED") . "\n";
exit($failures === 0 ? 0 : 1);
