<?php
/**
 * core/Session.php
 *
 * Central, secure session bootstrap. Every entry point (index.php,
 * routes/*.php) calls Session::start() exactly once before touching
 * $_SESSION, so cookie flags and regeneration policy stay consistent
 * everywhere instead of being repeated (or forgotten) per file.
 */

declare(strict_types=1);

class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_name('devspire_session');
        session_start();

        // First touch of a session for this browser: fix the id so it
        // isn't tied to whatever value the client may have supplied.
        if (empty($_SESSION['initiated'])) {
            session_regenerate_id(true);
            $_SESSION['initiated'] = true;
        }
    }

    /** Call on successful login to prevent session fixation. */
    public static function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public static function destroy(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }

        session_destroy();
    }

    public static function isAuthenticated(): bool
    {
        return !empty($_SESSION['user_id']) && !empty($_SESSION['tenant_id']);
    }

    /** @return string[] */
    public static function roles(): array
    {
        return $_SESSION['roles'] ?? [];
    }

    public static function hasRole(string $role): bool
    {
        return in_array($role, self::roles(), true);
    }

    public static function tenantId(): ?int
    {
        return isset($_SESSION['tenant_id']) ? (int) $_SESSION['tenant_id'] : null;
    }

    public static function userId(): ?int
    {
        return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
    }
}
