<?php
/**
 * services/WorkspaceInitializationService.php
 *
 * Module 3 (CRM-1.1) Part 3 — Workspace Initialization & Verification.
 *
 * Runs once, immediately after a tenant admin finishes first-time
 * setup (see services/OnboardingService.php::completeSetup — Part 2):
 *
 *   Verify Tenant Isolation -> Seed Default Workspace Data
 *   -> Initialize Default CRM Settings -> Mark Workspace Initialized
 *   -> Log Onboarding Activity -> Log Setup-Complete Notification
 *   -> Verify Full Onboarding Flow
 *
 * Every seed step is idempotent (INSERT IGNORE / guarded UPDATE), and
 * the whole thing is safe to retry: a partially-failed attempt simply
 * re-runs the missing pieces next time without duplicating anything.
 * Intended to be called from inside the caller's existing DB
 * transaction so a failure here rolls back the whole onboarding
 * completion, keeping the database consistent.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/Workspace.php';
require_once __DIR__ . '/../models/WorkspaceSetting.php';
require_once __DIR__ . '/../models/Role.php';
require_once __DIR__ . '/../models/Plan.php';
require_once __DIR__ . '/../models/Subscription.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/SetupToken.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/TenantBrandingService.php';

class WorkspaceInitializationService
{
    /** Default CRM/workspace configuration applied unless already set. */
    private const DEFAULT_CONFIGURATION = [
        'default_dashboard_view' => 'summary',
        'notifications_enabled'  => true,
        'business_hours'         => '09:00-17:00',
        'lead_auto_assignment'   => false,
    ];

    /** Baseline permission map for the existing default role catalog. */
    private const DEFAULT_PERMISSIONS = [
        'Tenant Admin'  => ['manage_workspace', 'manage_users', 'manage_billing', 'manage_crm', 'manage_helpdesk'],
        'Manager'       => ['manage_crm', 'manage_helpdesk', 'view_reports'],
        'Sales Agent'   => ['manage_crm'],
        'Support Agent' => ['manage_helpdesk'],
    ];

    /** Fallback module set when a tenant has no resolvable subscription/plan. */
    private const FALLBACK_MODULES = ['crm'];

    private PDO $db;
    private Tenant $tenantModel;
    private Workspace $workspaceModel;
    private WorkspaceSetting $settingModel;
    private Role $roleModel;
    private Plan $planModel;
    private Subscription $subscriptionModel;
    private User $userModel;
    private SetupToken $setupTokenModel;
    private AuditLog $auditLog;
    private TenantBrandingService $brandingService;

    public function __construct(PDO $db)
    {
        $this->db                = $db;
        $this->tenantModel       = new Tenant($db);
        $this->workspaceModel    = new Workspace($db);
        $this->settingModel      = new WorkspaceSetting($db);
        $this->roleModel         = new Role($db);
        $this->planModel         = new Plan($db);
        $this->subscriptionModel = new Subscription($db);
        $this->userModel         = new User($db);
        $this->setupTokenModel   = new SetupToken($db);
        $this->auditLog          = new AuditLog($db);
        // Sprint 02, Module 2 (CRM-1.4) Part 3 — applies tenant branding
        // to the setup-complete email notice below.
        $this->brandingService   = new TenantBrandingService($db);
    }

    /**
     * Initializes the tenant's workspace after onboarding setup
     * completes. Idempotent: an already-initialized workspace is
     * detected and skipped rather than re-seeded.
     *
     * @throws RuntimeException on isolation or verification failure,
     *         so the caller's transaction rolls back cleanly.
     *
     * @return array{success: bool, message: string, skipped: bool, checks?: array<string,bool>}
     */
    public function initialize(int $tenantId, int $userId): array
    {
        // 1. Tenant Isolation Verification.
        $isolation = $this->verifyTenantIsolation($tenantId);
        if (!$isolation['valid']) {
            throw new RuntimeException('Tenant isolation verification failed: ' . $isolation['reason']);
        }

        $workspace   = $isolation['workspace'];
        $workspaceId = (int) $workspace['id'];

        // Duplicate-initialization guard — safe to call this method
        // more than once for the same tenant.
        if ((int) ($workspace['initialized'] ?? 0) === 1) {
            return ['success' => true, 'message' => 'Workspace already initialized.', 'skipped' => true];
        }

        // 2. Seed Default Workspace Data (roles / permissions / modules / config).
        //    ensureDefaultRolesExist() already exists from Part 1 and is
        //    idempotent — reused as-is, not redefined.
        $this->roleModel->ensureDefaultRolesExist();
        $this->seedDefaultPermissions($tenantId, $workspaceId);
        $this->seedDefaultModules($tenantId, $workspaceId);

        // 3. Initialize Default CRM Settings (remaining workspace configuration).
        $this->seedDefaultConfiguration($tenantId, $workspaceId);

        // Mark initialized — guarded UPDATE, so a concurrent/duplicate
        // call can never seed twice or double-log the events below.
        if (!$this->workspaceModel->markInitialized($workspaceId)) {
            return ['success' => true, 'message' => 'Workspace already initialized.', 'skipped' => true];
        }

        // 4. Log Onboarding Activity.
        $this->auditLog->record($tenantId, $userId, 'Workspace Initialized', 'Default workspace data seeded and verified.');
        $this->auditLog->record($tenantId, $userId, 'Default Data Seeded', 'Default roles, permissions, modules, and configuration initialized.');

        // 5. Welcome / Setup-Complete notification — reuses the existing
        //    email_log stub mechanism, no new email provider introduced.
        $this->logSetupCompleteEmail($tenantId, $userId);

        // 6. Verification — confirm the full onboarding flow succeeded.
        $verification = $this->verifyOnboardingFlow($tenantId);
        if (!$verification['success']) {
            throw new RuntimeException(
                'Onboarding verification failed: ' . implode('; ', $verification['failed_checks'])
            );
        }
        $this->auditLog->record($tenantId, $userId, 'Verification Successful', 'Onboarding flow verified end-to-end.');

        return [
            'success' => true,
            'message' => 'Workspace initialized successfully.',
            'skipped' => false,
            'checks'  => $verification['checks'],
        ];
    }

    /**
     * Confirms the tenant's workspace exists, belongs to this tenant,
     * and reuses the project's existing tenant-scoped query convention
     * (see Workspace::findByTenantId) rather than introducing a new
     * isolation mechanism.
     *
     * @return array{valid: bool, reason?: string, workspace?: array}
     */
    public function verifyTenantIsolation(int $tenantId): array
    {
        $tenant = $this->tenantModel->findById($tenantId);
        if ($tenant === null) {
            return ['valid' => false, 'reason' => 'Tenant not found.'];
        }

        $workspace = $this->workspaceModel->findByTenantId($tenantId);
        if ($workspace === null) {
            return ['valid' => false, 'reason' => 'No workspace found for tenant.'];
        }

        // Defends against any future query regression: the row returned
        // for this tenant_id lookup must actually belong to that tenant.
        if ((int) $workspace['tenant_id'] !== $tenantId) {
            return ['valid' => false, 'reason' => 'Workspace/tenant mismatch — possible cross-tenant leakage.'];
        }

        return ['valid' => true, 'workspace' => $workspace];
    }

    /**
     * Re-checks every step of Registration -> Tenant Provisioning ->
     * Setup Confirmation -> Workspace Initialization -> Dashboard
     * Access, so failures are detected automatically rather than
     * assumed. Read-only; safe to call at any time (e.g. diagnostics,
     * tests) independent of initialize().
     *
     * @return array{success: bool, checks: array<string,bool>, failed_checks: string[]}
     */
    public function verifyOnboardingFlow(int $tenantId): array
    {
        $tenant    = $this->tenantModel->findById($tenantId);
        $workspace = $this->workspaceModel->findByTenantId($tenantId);

        $checks = [
            'tenant_provisioned'      => $tenant !== null,
            'workspace_created'       => $workspace !== null,
            'workspace_isolated'      => $workspace !== null && (int) $workspace['tenant_id'] === $tenantId,
            'onboarding_completed'    => $tenant !== null && (int) ($tenant['onboarding_completed'] ?? 0) === 1,
            'admin_user_exists'       => count($this->userModel->findByTenantId($tenantId)) > 0,
            'default_roles_assigned'  => $this->tenantHasAssignedRole($tenantId),
            'workspace_settings_seeded' => $workspace !== null
                && count($this->settingModel->allForWorkspace((int) $workspace['id'])) > 0,
        ];

        $failedChecks = array_keys(array_filter($checks, static fn (bool $passed) => !$passed));

        return [
            'success'       => empty($failedChecks),
            'checks'        => $checks,
            'failed_checks' => $failedChecks,
        ];
    }

    private function tenantHasAssignedRole(int $tenantId): bool
    {
        foreach ($this->userModel->findByTenantId($tenantId) as $user) {
            if (!empty($this->roleModel->getRolesForUser((int) $user['id']))) {
                return true;
            }
        }
        return false;
    }

    /** Seeds the default permission map for the existing role catalog. */
    private function seedDefaultPermissions(int $tenantId, int $workspaceId): void
    {
        $this->settingModel->setIfMissing(
            $tenantId,
            $workspaceId,
            'default_permissions',
            json_encode(self::DEFAULT_PERMISSIONS, JSON_THROW_ON_ERROR)
        );
    }

    /** Seeds the tenant's enabled CRM modules, derived from its active plan when available. */
    private function seedDefaultModules(int $tenantId, int $workspaceId): void
    {
        $modules      = self::FALLBACK_MODULES;
        $subscription = $this->subscriptionModel->findByTenantId($tenantId);

        if ($subscription !== null) {
            $plan = $this->planModel->findById((int) $subscription['plan_id']);
            if ($plan !== null && !empty($plan['enabled_modules'])) {
                $decoded = json_decode((string) $plan['enabled_modules'], true);
                if (is_array($decoded) && !empty($decoded)) {
                    $modules = $decoded;
                }
            }
        }

        $this->settingModel->setIfMissing(
            $tenantId,
            $workspaceId,
            'enabled_modules',
            json_encode($modules, JSON_THROW_ON_ERROR)
        );
    }

    /** Seeds remaining default workspace/CRM configuration. */
    private function seedDefaultConfiguration(int $tenantId, int $workspaceId): void
    {
        $this->settingModel->setIfMissing(
            $tenantId,
            $workspaceId,
            'workspace_configuration',
            json_encode(self::DEFAULT_CONFIGURATION, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Logs the setup-complete notification the same way the existing
     * welcome email is logged (services/TenantService.php) — no new
     * email provider, just the existing email_log stub mechanism.
     */
    private function logSetupCompleteEmail(int $tenantId, int $userId): void
    {
        $user = $this->userModel->findById($tenantId, $userId);
        if ($user === null || empty($user['email'])) {
            return;
        }

        $subject = 'Your DevSpire workspace is ready';
        $body    = "Setup Complete\n\n"
                 . "Your workspace has been initialized with default roles, permissions, "
                 . "modules, and settings. You can now access your dashboard.";

        // Sprint 02, Module 2 (CRM-1.4) Part 3 — centralized branding lookup.
        $branded = $this->brandingService->applyBrandingToEmail($tenantId, $subject, $body);

        $stmt = $this->db->prepare(
            'INSERT INTO email_log (tenant_id, recipient_email, subject, body) VALUES (:tenant_id, :email, :subject, :body)'
        );
        $stmt->execute([
            'tenant_id' => $tenantId,
            'email'     => $user['email'],
            'subject'   => $branded['subject'],
            'body'      => $branded['body'],
        ]);
    }
}
