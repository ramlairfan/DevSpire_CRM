<?php
/**
 * core/Validator.php
 *
 * Small, stateless, reusable field-validation helpers. Introduced in
 * Sprint 02, Module 3 (CRM-2.1) Part 1 for AccountController and
 * ContactController, but deliberately generic (not Account/Contact
 * specific) so Leads, Opportunities, and every future module's
 * controller can reuse the same rules instead of re-implementing
 * filter_var() calls inline.
 *
 * Every method returns an error message string on failure, or null
 * when the value is valid — callers assemble their own field=>message
 * error arrays from that (see AccountController::validate() /
 * ContactController::validate() for the calling convention).
 */

declare(strict_types=1);

class Validator
{
    public static function required(?string $value, string $label, int $minLength = 1): ?string
    {
        if ($value === null || strlen(trim($value)) < $minLength) {
            return $minLength > 1
                ? "{$label} is required (min {$minLength} characters)."
                : "{$label} is required.";
        }
        return null;
    }

    /** Validates only when a non-empty value is supplied — most CRM fields are optional. */
    public static function optionalEmail(?string $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_EMAIL) ? null : "{$label} must be a valid email address.";
    }

    public static function requiredEmail(?string $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return "{$label} is required.";
        }
        return filter_var($value, FILTER_VALIDATE_EMAIL) ? null : "{$label} must be a valid email address.";
    }

    public static function optionalUrl(?string $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_URL) ? null : "{$label} must be a valid URL.";
    }

    /**
     * Loose international-friendly phone check: digits, spaces, and
     * the symbols +()- only, 7-20 characters. Intentionally not a
     * strict E.164 validator — CRM operators paste numbers from many
     * formats/locales.
     */
    public static function optionalPhone(?string $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $normalized = trim($value);
        if (strlen($normalized) < 7 || strlen($normalized) > 20) {
            return "{$label} must be between 7 and 20 characters.";
        }
        return preg_match('/^[0-9+\-\s()]+$/', $normalized) ? null : "{$label} may only contain digits, spaces, and + - ( )";
    }

    public static function optionalMaxLength(?string $value, string $label, int $maxLength): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return strlen($value) <= $maxLength ? null : "{$label} must be {$maxLength} characters or fewer.";
    }

    public static function inEnum(?string $value, string $label, array $allowed): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return in_array($value, $allowed, true) ? null : "{$label} must be one of: " . implode(', ', $allowed);
    }
}
