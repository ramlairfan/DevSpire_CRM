<?php
/**
 * services/OnboardingService.php
 *
 * Module 3 (CRM-1.1) Part 2 — Tenant Setup & Onboarding Flow.
 *
 * Guides a newly-provisioned tenant admin (see TenantService::onboardTenant()
 * / Part 1) through first-time setup:
 *
 *   Issue Setup Token -> Confirm Token -> Complete Organization Profile
 *   -> Initialize Tenant Settings -> Mark Onboarding Complete
 *
 * Keeps controllers thin: OnboardingController only handles HTTP
 * concerns and delegates all of the above to this service.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Role.php';
require_once __DIR__ . '/../models/SetupToken.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/WorkspaceInitializationService.php';

class OnboardingService
{
    /** Setup links are valid for 24 hours. */
    private const TOKEN_TTL_MINUTES = 1440;

    private PDO $db;
    private Tenant $tenantModel;
    private User $userModel;
    private Role $roleModel;
    private SetupToken $setupTokenModel;
    private AuditLog $auditLog;
    private WorkspaceInitializationService $workspaceInitService;

    public function __construct(PDO $db)
    {
        $this->db              = $db;
        $this->tenantModel     = new Tenant($db);
        $this->userModel       = new User($db);
        $this->roleModel       = new Role($db);
        $this->setupTokenModel = new SetupToken($db);
        $this->auditLog        = new AuditLog($db);
        // Module 3 (CRM-1.1) Part 3 — initializes and verifies the
        // tenant's workspace as the final step of onboarding completion.
        $this->workspaceInitService = new WorkspaceInitializationService($db);
    }

    /**
     * Generates a cryptographically secure, single-use onboarding token
     * for the given tenant/admin and persists only its hash.
     *
     * @return string the raw token, for embedding in the setup link.
     *                 Never persisted or logged anywhere in raw form.
     */
    public function issueSetupToken(int $tenantId, int $userId): string
    {
        $rawToken  = bin2hex(random_bytes(32));
        $tokenHash = SetupToken::hash($rawToken);
        $expiresAt = (new DateTimeImmutable('+' . self::TOKEN_TTL_MINUTES . ' minutes'))->format('Y-m-d H:i:s');

        $this->setupTokenModel->create($tenantId, $userId, $tokenHash, $expiresAt);

        return $rawToken;
    }

    /**
     * Read-only validation used to decide which page to show (setup form
     * vs. error page). Does NOT consume the token — only completeSetup()
     * does that, atomically, at the moment setup actually finishes.
     *
     * @return array{valid: bool, reason?: string, tenant?: array, token_row?: array}
     */
    public function validateToken(string $rawToken): array
    {
        if ($rawToken === '') {
            return ['valid' => false, 'reason' => 'missing'];
        }

        $tokenRow = $this->setupTokenModel->findByHash(SetupToken::hash($rawToken));

        if ($tokenRow === null) {
            return ['valid' => false, 'reason' => 'invalid'];
        }

        if ($tokenRow['used_at'] !== null) {
            return ['valid' => false, 'reason' => 'used'];
        }

        if (strtotime($tokenRow['expires_at']) < time()) {
            return ['valid' => false, 'reason' => 'expired'];
        }

        $tenant = $this->tenantModel->findById((int) $tokenRow['tenant_id']);
        if ($tenant === null) {
            return ['valid' => false, 'reason' => 'invalid'];
        }

        return ['valid' => true, 'tenant' => $tenant, 'token_row' => $tokenRow];
    }

    /**
     * Validates the organization-profile fields. Server-side is the
     * source of truth; any client-side JS validation is UX only.
     *
     * @return string[] field => error message
     */
    public function validateProfile(array $input): array
    {
        $errors = [];

        if (empty($input['organization_name']) || strlen(trim((string) $input['organization_name'])) < 2) {
            $errors['organization_name'] = 'Organization name is required (min 2 characters).';
        }

        if (empty($input['industry'])) {
            $errors['industry'] = 'Industry is required.';
        }

        $timezone = (string) ($input['timezone'] ?? '');
        if ($timezone === '' || !in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            $errors['timezone'] = 'A valid timezone is required.';
        }

        $currency = (string) ($input['currency'] ?? '');
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            $errors['currency'] = 'A valid 3-letter currency code is required (e.g. USD).';
        }

        $language = (string) ($input['language'] ?? '');
        if (!preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $language)) {
            $errors['language'] = 'A valid language code is required (e.g. en).';
        }

        return $errors;
    }

    /**
     * Completes onboarding in a single transaction:
     *   re-validate + atomically claim the token -> save org profile
     *   -> mark onboarding complete -> audit log -> commit.
     *
     * @param array $profile organization_name, industry, timezone, currency, language
     * @return array{success: bool, message: string, session?: array}
     */
    public function completeSetup(string $rawToken, array $profile): array
    {
        $check = $this->validateToken($rawToken);
        if (!$check['valid']) {
            return ['success' => false, 'message' => $this->reasonMessage($check['reason'])];
        }

        $tenantId = (int) $check['token_row']['tenant_id'];
        $userId   = (int) $check['token_row']['user_id'];
        $tokenId  = (int) $check['token_row']['id'];

        $this->db->beginTransaction();

        try {
            // Atomically claim the token. If another request already used
            // it (or it expired) between validateToken() above and here,
            // this fails and nothing is written.
            if (!$this->setupTokenModel->markUsed($tokenId)) {
                throw new RuntimeException('This setup link has already been used or has expired.');
            }

            // Organization Profile Completion + Default Tenant Settings —
            // reuses the existing tenants row (already the tenant's
            // settings record) rather than a duplicate settings table.
            $this->tenantModel->updateProfile(
                $tenantId,
                trim((string) $profile['organization_name']),
                trim((string) $profile['industry']),
                (string) $profile['timezone'],
                strtoupper((string) $profile['currency']),
                (string) $profile['language']
            );

            $this->tenantModel->markOnboardingCompleted($tenantId);

            $this->auditLog->record($tenantId, $userId, 'Onboarding Completed', 'First-time setup finished.');

            // Module 3 (CRM-1.1) Part 3 — initialize and verify the
            // tenant's workspace as the final step, inside this same
            // transaction so any failure rolls the whole thing back.
            $this->workspaceInitService->initialize($tenantId, $userId);

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Onboarding completion failed: ' . $e->getMessage());

            $clientMessage = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Setup could not be completed due to a server error. Please try again.';

            return ['success' => false, 'message' => $clientMessage];
        }

        // The token itself proved the caller is the tenant admin who
        // just had this account provisioned, so the session can be
        // established directly here — same session shape AuthService
        // produces on a normal password login.
        $user = $this->userModel->findById($tenantId, $userId);

        return [
            'success' => true,
            'message' => 'Onboarding completed successfully.',
            'session' => [
                'tenant_id' => $tenantId,
                'user_id'   => $userId,
                'name'      => $user['name'] ?? '',
                'roles'     => $this->roleModel->getRolesForUser($userId),
            ],
        ];
    }

    private function reasonMessage(?string $reason): string
    {
        return match ($reason) {
            'used'    => 'This setup link has already been used.',
            'expired' => 'This setup link has expired. Please contact support for a new one.',
            'missing' => 'No setup token was provided.',
            default   => 'This setup link is invalid.',
        };
    }
}
