<?php
/**
 * core/Middleware.php
 *
 * Small, dependency-free middleware checks shared by every route file.
 * Each method either lets the request continue or writes a JSON error
 * response and returns false — callers must stop dispatch when false
 * comes back.
 */

declare(strict_types=1);

require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/Csrf.php';

class Middleware
{
    /** Requires an authenticated session (any role). */
    public static function auth(): bool
    {
        if (!Session::isAuthenticated()) {
            self::deny(401, 'Authentication required.');
            return false;
        }
        return true;
    }

    /** Requires the current user to hold at least one of the given roles. */
    public static function role(array $allowedRoles): bool
    {
        if (!self::auth()) {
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

    /** Validates the CSRF token on state-changing requests. */
    public static function csrf(array $input): bool
    {
        $token = Csrf::fromRequest($input);
        if (!Csrf::validate($token)) {
            self::deny(419, 'Your session has expired. Please refresh the page and try again.');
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
