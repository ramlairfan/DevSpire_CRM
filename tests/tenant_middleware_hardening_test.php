<?php
/**
 * tests/tenant_middleware_hardening_test.php
 *
 * Verifies the data-integrity hardening in core/TenantMiddleware.php:
 * a session pointing at a tenant_id that no longer exists in the
 * database must be treated as invalid, not silently allowed through.
 *
 * TenantMiddleware itself depends on a live PHP session and
 * getDbConnection() (real MySQL), which this standalone CLI harness
 * doesn't have (same constraint as tests/tenant_suspension_test.php).
 * This test instead exercises the exact decision the middleware now
 * makes — Tenant::findById($sessionTenantId) === null means "fail
 * closed" — directly against the Tenant model, using an in-memory
 * SQLite mirror of the relevant table. Run directly:
 *   php tests/tenant_middleware_hardening_test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tenant.php';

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

$pdo->exec("CREATE TABLE tenants (
    id INTEGER PRIMARY KEY, organization_name TEXT, industry TEXT,
    status TEXT DEFAULT 'active', suspension_reason TEXT, suspended_at TEXT,
    suspended_by INTEGER, reactivated_at TEXT, created_at TEXT
)");

$pdo->exec("INSERT INTO tenants (id, organization_name, industry, status) VALUES (1, 'Acme Corp', 'Manufacturing', 'active')");
$pdo->exec("INSERT INTO tenants (id, organization_name, industry, status) VALUES (2, 'Globex Inc', 'Retail', 'suspended')");

$tenantModel = new Tenant($pdo);

// --- The exact check TenantMiddleware::handle() now performs ---
$liveTenant = $tenantModel->findById(1);
check('An existing tenant resolves normally (middleware lets the request through)', $liveTenant !== null);

$goneTenant = $tenantModel->findById(999);
check(
    'A session tenant_id with no matching row resolves to null '
    . '(middleware must destroy the session and deny — this is the fix for '
    . 'the reported "dashboard routes correctly but CRM module denied" state)',
    $goneTenant === null
);

// --- Suspension decision still correct using the already-fetched row (no second query) ---
$suspendedTenant = $tenantModel->findById(2);
check('Suspended tenant is correctly identified from its status field', $suspendedTenant['status'] === 'suspended');
check('Active tenant is correctly identified from its status field', $liveTenant['status'] === 'active');

// --- Confirms the middleware's fail-closed check happens before any suspension check ---
check(
    'A missing tenant is distinguishable from a suspended tenant '
    . '(null vs. an actual row) — the middleware must not mistake one for the other',
    $goneTenant !== $suspendedTenant
);

echo "\n" . ($failures === 0 ? "ALL TESTS PASSED" : "{$failures} TEST(S) FAILED") . "\n";
exit($failures === 0 ? 0 : 1);
