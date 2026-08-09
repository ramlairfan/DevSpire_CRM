<?php
/**
 * core/TenantMiddleware.php
 *
 * Ensures the request has a valid, session-derived tenant context
 * before a tenant-scoped controller runs. The tenant_id always comes
 * from Session::tenantId() (set only at login) — this middleware never
 * reads or trusts a tenant_id from request parameters.
 *
 * Sprint 02, Module 1 (CRM-1.3) — also enforces the tenant's access
 * lock here (single place, reused by every route that already applies
 * this middleware, instead of a separate suspension-check middleware).
 * A suspended tenant keeps read (GET) access — dashboard, CRM records,
 * billing, subscription, invoices, payments — but every write request
 * (POST/PUT/PATCH/DELETE) is blocked.
 *
 * Data-integrity hardening (post-incident): a session only ever proves
 * that a login succeeded in the past — it does not prove the tenant
 * still exists now. Login (AuthController/AuthService) always re-reads
 * the tenant from the database, but a PHP session file persists on
 * disk independently of MySQL, so if a tenant row is ever removed
 * (e.g. cascade-deleted) after someone is already logged in, their
 * session previously sailed through every check here on GET requests
 * and only failed later, confusingly, inside PlanMiddleware. This
 * method now re-verifies tenant existence on every request (cheap,
 * indexed PK lookup) and destroys the stale session immediately if it
 * no longer resolves, instead of letting the request continue on
 * session flags alone.
 */

declare(strict_types=1);

require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Tenant.php';

class TenantMiddleware
{
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public static function handle(): bool
    {
        if (!Session::isAuthenticated() || Session::tenantId() === null) {
            self::deny(401, 'A valid tenant session is required.');
            return false;
        }

        $tenantModel = new Tenant(getDbConnection());
        $tenant      = $tenantModel->findById(Session::tenantId());

        if ($tenant === null) {
            // The session's tenant_id no longer resolves to a real row
            // (removed/cascade-deleted since login). Fail closed rather
            // than letting a stale session render a blank-but-200 page.
            Session::destroy();
            self::deny(401, 'Your session is no longer valid. Please log in again.');
            return false;
        }

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($method, self::WRITE_METHODS, true)) {
            if ($tenant['status'] === 'suspended') {
                self::deny(
                    403,
                    'Your organization\'s account is currently suspended. Read-only access remains '
                        . 'available; creating, updating, and deleting records is disabled until the '
                        . 'account is reactivated.'
                );
                return false;
            }
        }

        return true;
    }

    private static function deny(int $status, string $message): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $message]);
    }
}
