<?php
/**
 * core/AuthMiddleware.php
 *
 * Requires an authenticated session. Reuses the existing Session class
 * (session state set at login by AuthController) — does not introduce
 * any new authentication mechanism.
 */

declare(strict_types=1);

require_once __DIR__ . '/Session.php';

class AuthMiddleware
{
    public static function handle(): bool
    {
        if (!Session::isAuthenticated()) {
            self::deny(401, 'Authentication required.');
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
