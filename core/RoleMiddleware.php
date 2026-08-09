<?php
/**
 * core/RoleMiddleware.php
 *
 * Requires the authenticated user to hold at least one of the given
 * roles. Reuses Session::hasRole(), which reads the roles written into
 * the session at login (never a client-supplied value).
 */

declare(strict_types=1);

require_once __DIR__ . '/Session.php';

class RoleMiddleware
{
    /** @param string[] $allowedRoles */
    public static function handle(array $allowedRoles): bool
    {
        if (!Session::isAuthenticated()) {
            self::deny(401, 'Authentication required.');
            return false;
        }

        foreach ($allowedRoles as $role) {
            if (Session::hasRole($role)) {
                return true;
            }
        }

        self::deny(403, 'You do not have permission to perform this action.');
        return false;
    }

    private static function deny(int $status, string $message): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $message]);
    }
}
