<?php
/**
 * tests/rbac_isolation_test.php
 *
 * Minimal CRM-1.4 verification tests: tenant isolation, cross-tenant
 * access prevention, RBAC 403, and authenticated tenant context.
 * No framework/Composer dependency (none exists in this project) —
 * run directly: php tests/rbac_isolation_test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/AuthMiddleware.php';
require_once __DIR__ . '/../core/TenantMiddleware.php';
require_once __DIR__ . '/../core/RoleMiddleware.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Workspace.php';

$failures = 0;
function check(string $desc, bool $condition): void
{
    global $failures;
    echo ($condition ? "PASS" : "FAIL") . " - {$desc}\n";
    if (!$condition) {
        $failures++;
    }
}

function withoutOutput(callable $fn)
{
    ob_start();
    $result = $fn();
    ob_end_clean();
    return $result;
}

// --- Authenticated tenant context / AuthMiddleware / TenantMiddleware ---
$_SESSION = [];
check('AuthMiddleware denies unauthenticated request', withoutOutput(fn() => AuthMiddleware::handle()) === false);
check('TenantMiddleware denies request without tenant context', withoutOutput(fn() => TenantMiddleware::handle()) === false);

$_SESSION = ['user_id' => 1, 'tenant_id' => 5, 'roles' => ['Sales Agent']];
check('AuthMiddleware allows authenticated session', withoutOutput(fn() => AuthMiddleware::handle()) === true);
check('TenantMiddleware allows valid session-derived tenant_id', withoutOutput(fn() => TenantMiddleware::handle()) === true);

// --- RBAC: 403 for unauthorized role, pass for authorized role ---
check(
    'RoleMiddleware returns 403 for unauthorized role',
    withoutOutput(function () {
        RoleMiddleware::handle(['Tenant Admin']);
        return http_response_code() === 403;
    })
);

$_SESSION = ['user_id' => 1, 'tenant_id' => 5, 'roles' => ['Tenant Admin']];
check('RoleMiddleware allows authorized role', withoutOutput(fn() => RoleMiddleware::handle(['Tenant Admin'])) === true);

// --- Tenant isolation / cross-tenant access prevention at model layer ---
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, email TEXT, password TEXT, status TEXT, created_at TEXT)');
$pdo->exec('CREATE TABLE workspaces (id INTEGER PRIMARY KEY, tenant_id INTEGER, workspace_name TEXT, logo TEXT, support_email TEXT, created_at TEXT)');

$pdo->exec("INSERT INTO users (tenant_id, name, email, password, status, created_at) VALUES (1,'A','a@t1.com','x','active','now')");
$pdo->exec("INSERT INTO users (tenant_id, name, email, password, status, created_at) VALUES (2,'B','b@t2.com','x','active','now')");
$pdo->exec("INSERT INTO workspaces (tenant_id, workspace_name) VALUES (1,'WS1')");
$pdo->exec("INSERT INTO workspaces (tenant_id, workspace_name) VALUES (2,'WS2')");

$userModel = new User($pdo);
$tenant1Users = $userModel->findByTenantId(1);
check('User::findByTenantId returns only tenant 1 rows', count($tenant1Users) === 1 && $tenant1Users[0]['email'] === 'a@t1.com');
check('No cross-tenant user leakage', !in_array('b@t2.com', array_column($tenant1Users, 'email'), true));

$workspaceModel = new Workspace($pdo);
$ws1 = $workspaceModel->findByTenantId(1);
check('Workspace::findByTenantId returns correct tenant only', $ws1['workspace_name'] === 'WS1');

echo "\n" . ($failures === 0 ? "ALL TESTS PASSED" : "{$failures} TEST(S) FAILED") . "\n";
exit($failures === 0 ? 0 : 1);
