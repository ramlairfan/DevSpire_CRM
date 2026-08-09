<?php
/**
 * core/Csrf.php
 *
 * Synchronizer-token CSRF protection. Session::start() must have
 * already run. One token per session, re-used across forms/requests
 * (simpler than per-form tokens and sufficient for Sprint 01's scope).
 */

declare(strict_types=1);

class Csrf
{
    private const SESSION_KEY = 'csrf_token';

    public static function token(): string
    {
        if (empty($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::SESSION_KEY];
    }

    public static function validate(?string $candidate): bool
    {
        if (!$candidate || empty($_SESSION[self::SESSION_KEY])) {
            return false;
        }

        return hash_equals($_SESSION[self::SESSION_KEY], $candidate);
    }

    /** Reads the token from the X-CSRF-Token header or a `csrf_token` body field. */
    public static function fromRequest(array $jsonOrPostInput): ?string
    {
        $header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if ($header) {
            return $header;
        }

        return $jsonOrPostInput['csrf_token'] ?? null;
    }
}
