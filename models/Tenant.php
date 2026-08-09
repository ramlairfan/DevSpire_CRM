<?php
/**
 * models/Tenant.php
 *
 * Data access for the tenants table.
 */

declare(strict_types=1);

class Tenant
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /** Returns true if an organization with this name already exists. */
    public function existsByName(string $organizationName): bool
    {
        $stmt = $this->db->prepare('SELECT id FROM tenants WHERE organization_name = :name LIMIT 1');
        $stmt->execute(['name' => $organizationName]);
        return (bool) $stmt->fetch();
    }

    /** Inserts a new tenant and returns its generated id. */
    public function create(string $organizationName, string $industry): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO tenants (organization_name, industry, status) VALUES (:name, :industry, :status)'
        );
        $stmt->execute([
            'name'     => $organizationName,
            'industry' => $industry,
            'status'   => 'active',
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Used by login: resolves the organization name typed on the login form to a tenant_id. */
    public function findByName(string $organizationName): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM tenants WHERE organization_name = :name LIMIT 1');
        $stmt->execute(['name' => $organizationName]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findById(int $tenantId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM tenants WHERE id = :id');
        $stmt->execute(['id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function all(): array
    {
        $stmt = $this->db->query('SELECT * FROM tenants ORDER BY created_at DESC');
        return $stmt->fetchAll();
    }

    /**
     * Module 3 (CRM-1.1) Part 2 — saves the organization profile fields
     * collected during first-time setup (Organization Name, Industry,
     * Timezone, Currency, Language). Reuses the existing tenants row
     * rather than a separate settings table.
     */
    public function updateProfile(
        int $tenantId,
        string $organizationName,
        string $industry,
        string $timezone,
        string $currency,
        string $language
    ): void {
        $stmt = $this->db->prepare(
            'UPDATE tenants
             SET organization_name = :organization_name,
                 industry = :industry,
                 timezone = :timezone,
                 currency = :currency,
                 language = :language
             WHERE id = :id'
        );
        $stmt->execute([
            'organization_name' => $organizationName,
            'industry'          => $industry,
            'timezone'          => $timezone,
            'currency'          => $currency,
            'language'          => $language,
            'id'                => $tenantId,
        ]);
    }

    /** Module 3 (CRM-1.1) Part 2 — marks first-time setup as complete. */
    public function markOnboardingCompleted(int $tenantId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE tenants SET onboarding_completed = 1, onboarding_completed_at = NOW() WHERE id = :id'
        );
        $stmt->execute(['id' => $tenantId]);
    }

    /** Returns true if this organization name is already used by a *different* tenant. */
    public function existsByNameExcludingId(string $organizationName, int $excludeTenantId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM tenants WHERE organization_name = :name AND id != :id LIMIT 1'
        );
        $stmt->execute(['name' => $organizationName, 'id' => $excludeTenantId]);
        return (bool) $stmt->fetch();
    }

    /**
     * Sprint 02, Module 1 (CRM-1.3) — locks the tenant into read-only
     * access. Reuses the existing `status` column (already
     * ENUM('active','suspended')) rather than a new isolation
     * mechanism; the extra columns are audit context only.
     *
     * @param int|null $suspendedByUserId Acting Super Admin's user id,
     *                  or null when triggered automatically by billing
     *                  (see GracePeriodService).
     */
    public function suspend(int $tenantId, ?int $suspendedByUserId, ?string $reason): void
    {
        // CURRENT_TIMESTAMP (not NOW()) deliberately — valid in both
        // MySQL (production) and SQLite (test harness), unlike NOW().
        $stmt = $this->db->prepare(
            "UPDATE tenants
             SET status = 'suspended',
                 suspension_reason = :reason,
                 suspended_at = CURRENT_TIMESTAMP,
                 suspended_by = :suspended_by,
                 reactivated_at = NULL
             WHERE id = :id"
        );
        $stmt->execute([
            'reason'       => $reason,
            'suspended_by' => $suspendedByUserId,
            'id'           => $tenantId,
        ]);
    }

    /** Sprint 02, Module 1 (CRM-1.3) — restores normal read/write access. */
    public function reactivate(int $tenantId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE tenants SET status = 'active', reactivated_at = CURRENT_TIMESTAMP WHERE id = :id"
        );
        $stmt->execute(['id' => $tenantId]);
    }

    /**
     * Sprint 02, Module 1 (CRM-1.3) — single source of truth for "is
     * this tenant currently locked to read-only?", used by
     * TenantMiddleware so the check is never duplicated inline.
     */
    public function isSuspended(int $tenantId): bool
    {
        $tenant = $this->findById($tenantId);
        return $tenant !== null && $tenant['status'] === 'suspended';
    }

    /**
     * Sprint 02, Module 2 (CRM-1.4) Part 1 — returns only the branding
     * fields (not the full tenant row) for TenantBrandingService.
     */
    public function getBranding(int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT workspace_name, logo, support_email, reply_to_email FROM tenants WHERE id = :id'
        );
        $stmt->execute(['id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Sprint 02, Module 2 (CRM-1.4) Part 1 — saves the branding fields
     * in scope for this part. Logo is deliberately excluded: logo
     * upload is a later part and is not handled by this method.
     */
    public function updateBranding(int $tenantId, string $workspaceName, string $supportEmail, string $replyToEmail): void
    {
        $stmt = $this->db->prepare(
            'UPDATE tenants
             SET workspace_name = :workspace_name,
                 support_email = :support_email,
                 reply_to_email = :reply_to_email
             WHERE id = :id'
        );
        $stmt->execute([
            'workspace_name' => $workspaceName,
            'support_email'  => $supportEmail,
            'reply_to_email' => $replyToEmail,
            'id'              => $tenantId,
        ]);
    }

    /**
     * Sprint 02, Module 2 (CRM-1.4) Part 2 — saves just the logo path.
     * Kept separate from updateBranding() (same reasoning Part 1
     * documented for excluding logo from it): logo replacement has its
     * own validate/store/delete-old-file flow in TenantLogoService and
     * shouldn't be coupled to the text-field branding form's save.
     */
    public function updateLogo(int $tenantId, string $logoPath): void
    {
        $stmt = $this->db->prepare('UPDATE tenants SET logo = :logo WHERE id = :id');
        $stmt->execute([
            'logo' => $logoPath,
            'id'   => $tenantId,
        ]);
    }

    /**
     * Sprint 06, Module 1, Part 3 — reads the tenant's email open/
     * click tracking toggles. Reuses the tenants table as the
     * tenant's settings record, same reasoning as getBranding().
     */
    public function getTrackingSettings(int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT track_email_opens, track_email_clicks FROM tenants WHERE id = :id'
        );
        $stmt->execute(['id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Sprint 06, Module 1, Part 3 — saves the email tracking toggles. Tracking is opt-in; both default OFF. */
    public function updateTrackingSettings(int $tenantId, bool $trackOpens, bool $trackClicks): void
    {
        $stmt = $this->db->prepare(
            'UPDATE tenants SET track_email_opens = :opens, track_email_clicks = :clicks WHERE id = :id'
        );
        $stmt->execute([
            'opens'  => $trackOpens ? 1 : 0,
            'clicks' => $trackClicks ? 1 : 0,
            'id'     => $tenantId,
        ]);
    }

    /**
     * Sprint 03, Module 4 — Lead Capture & Auto-Routing Engine.
     * Resolves the public lead-capture endpoint's tenant_key back to
     * a tenant. This is the ONLY lookup in the app that identifies a
     * tenant from a request without a session — the key is a long
     * random per-tenant token (migration 011), not a password, and
     * grants nothing beyond "create a lead for this tenant".
     */
    public function findByLeadApiKey(string $apiKey): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM tenants WHERE lead_api_key = :key LIMIT 1');
        $stmt->execute(['key' => $apiKey]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Tenant Admin can regenerate the key (e.g. if it leaked) — invalidates the old one immediately. */
    public function regenerateLeadApiKey(int $tenantId): string
    {
        $newKey = substr(hash('sha256', $tenantId . '-' . bin2hex(random_bytes(24)) . '-' . microtime(true)), 0, 40);

        $stmt = $this->db->prepare('UPDATE tenants SET lead_api_key = :key WHERE id = :id');
        $stmt->execute(['key' => $newKey, 'id' => $tenantId]);

        return $newKey;
    }

    /**
     * Sprint 04, Module 2 — Inbound Email-to-Ticket Engine.
     * Resolves the inbound-email webhook's tenant_key back to a
     * tenant, same pattern as findByLeadApiKey() above but for the
     * ticketing inbox rather than the lead capture form.
     */
    public function findByTicketApiKey(string $apiKey): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM tenants WHERE ticket_api_key = :key LIMIT 1');
        $stmt->execute(['key' => $apiKey]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function regenerateTicketApiKey(int $tenantId): string
    {
        $newKey = substr(hash('sha256', $tenantId . '-ticket-' . bin2hex(random_bytes(24)) . '-' . microtime(true)), 0, 40);

        $stmt = $this->db->prepare('UPDATE tenants SET ticket_api_key = :key WHERE id = :id');
        $stmt->execute(['key' => $newKey, 'id' => $tenantId]);

        return $newKey;
    }
}
