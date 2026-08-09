<?php
/**
 * core/PlanMiddleware.php
 *
 * Restricts a route to tenants whose current subscription plan
 * includes the given module. Reuses SubscriptionService (single
 * source of truth for plan/module resolution) and Session (never
 * trusts a client-supplied tenant_id).
 */

declare(strict_types=1);

require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/SubscriptionService.php';

class PlanMiddleware
{
    public static function handle(string $module): bool
    {
        if (!Session::isAuthenticated() || Session::tenantId() === null) {
            self::deny(401, 'A valid tenant session is required.');
            return false;
        }

        $subscriptionService = new SubscriptionService(getDbConnection());

        if (!$subscriptionService->hasModuleAccess(Session::tenantId(), $module)) {
            self::deny(403, "Your current plan does not include the \"{$module}\" module. Upgrade your plan to access it.");
            return false;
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
