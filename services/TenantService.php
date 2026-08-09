<?php
/**
 * services/TenantService.php
 *
 * Orchestrates the full tenant onboarding workflow (CRM-1.1 Part 1:
 * Organization Registration) inside a single database transaction:
 *
 *   Ensure Default Roles Exist -> Create Tenant -> Assign Basic Plan
 *   -> Create Workspace -> Create Admin User (agent-limit enforced)
 *   -> Assign Tenant Admin Role -> Issue Setup Token (Part 2) ->
 *   Log Welcome Email -> Commit
 *
 * If any step fails, the whole transaction is rolled back and
 * nothing is persisted. Steps 7-8 are CRM-1.1 Part 2 (see
 * services/OnboardingService.php for the rest of Part 2: token
 * confirmation, profile completion, and finishing onboarding).
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/Workspace.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Role.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../models/Plan.php';
require_once __DIR__ . '/../models/Subscription.php';
require_once __DIR__ . '/SubscriptionService.php';
require_once __DIR__ . '/OnboardingService.php';
require_once __DIR__ . '/TenantBrandingService.php';

class TenantService
{
    private PDO $db;
    private Tenant $tenantModel;
    private Workspace $workspaceModel;
    private User $userModel;
    private Role $roleModel;
    private AuditLog $auditLog;
    private Plan $planModel;
    private Subscription $subscriptionModel;
    private SubscriptionService $subscriptionService;
    private OnboardingService $onboardingService;
    private TenantBrandingService $brandingService;

    public function __construct(PDO $db)
    {
        $this->db             = $db;
        $this->tenantModel    = new Tenant($db);
        $this->workspaceModel = new Workspace($db);
        $this->userModel      = new User($db);
        $this->roleModel      = new Role($db);
        $this->auditLog       = new AuditLog($db);
        $this->planModel      = new Plan($db);
        $this->subscriptionModel = new Subscription($db);
        $this->subscriptionService = new SubscriptionService($db);
        // Module 3 (CRM-1.1) Part 2 — issues the onboarding setup token
        // referenced by the welcome-email placeholder below.
        $this->onboardingService = new OnboardingService($db);
        // Sprint 02, Module 2 (CRM-1.4) Part 3 — applies tenant branding
        // to the welcome email below.
        $this->brandingService = new TenantBrandingService($db);
    }

    /**
     * @param array $data Validated input: organization_name, industry,
     *                     admin_name, admin_email, password
     * @return array{success: bool, message: string, tenant_id?: int}
     */
    public function onboardTenant(array $data): array
    {
        // Pre-transaction uniqueness checks give clean error messages
        // without relying solely on DB constraint violations.
        if ($this->tenantModel->existsByName($data['organization_name'])) {
            return ['success' => false, 'message' => 'An organization with this name already exists.'];
        }

        $this->db->beginTransaction();

        try {
            // 1. Ensure the default role catalog exists (CRM-1.1 Part 1:
            //    "Create default roles"). Idempotent — safe even if this
            //    isn't the first tenant to register.
            $this->roleModel->ensureDefaultRolesExist();

            // 2. Create Tenant
            $tenantId = $this->tenantModel->create($data['organization_name'], $data['industry']);
            $this->auditLog->record($tenantId, null, 'Tenant Created', $data['organization_name']);

            // 3. Assign the default "Basic" subscription plan, only if one
            //    isn't already in place. In this architecture a brand-new
            //    tenant never has one yet, so this always runs for a fresh
            //    registration — but the check keeps onboardTenant() safe to
            //    reuse without ever double-assigning a subscription.
            //    Done before any user is created so agent-limit enforcement
            //    below always has a subscription to check against.
            if ($this->subscriptionModel->findByTenantId($tenantId) === null) {
                $basicPlan = $this->planModel->findByName('Basic');
                if ($basicPlan === null) {
                    throw new RuntimeException('Default "Basic" plan is missing. Run database.sql seed data.');
                }
                $this->subscriptionModel->create($tenantId, (int) $basicPlan['id']);
            }

            // 4. Create isolated Workspace
            $this->workspaceModel->create($tenantId, $data['organization_name'], $data['admin_email']);
            $this->auditLog->record($tenantId, null, 'Workspace Created', $data['organization_name']);

            // 5. Create Tenant Admin user (tenant-scoped uniqueness re-checked here too)
            if ($this->userModel->existsByEmailInTenant($tenantId, $data['admin_email'])) {
                throw new RuntimeException('This email is already in use for this organization.');
            }
            $this->subscriptionService->enforceAgentLimit($tenantId);
            $adminUserId = $this->userModel->create(
                $tenantId,
                $data['admin_name'],
                $data['admin_email'],
                $data['password']
            );
            $this->auditLog->record($tenantId, $adminUserId, 'User Created', $data['admin_email']);

            // 6. Assign the "Tenant Admin" role
            $tenantAdminRole = $this->roleModel->findByName('Tenant Admin');
            if ($tenantAdminRole === null) {
                throw new RuntimeException('Default role "Tenant Admin" is missing. Run database.sql seed data.');
            }
            $this->roleModel->assignToUser($adminUserId, (int) $tenantAdminRole['id']);
            $this->auditLog->record($tenantId, $adminUserId, 'Role Assigned', 'Tenant Admin');

            // 7. Module 3 (CRM-1.1) Part 2 — issue the secure, single-use
            //    setup token this tenant admin will use to complete
            //    first-time onboarding (org profile + settings).
            $setupToken = $this->onboardingService->issueSetupToken($tenantId, $adminUserId);

            // 8. Simulate the welcome email (SMTP is a future module - Step 6),
            //    now carrying the real setup link instead of a placeholder.
            $this->logWelcomeEmail($tenantId, $data['admin_email'], $data['organization_name'], $setupToken);

            $this->db->commit();

            return [
                'success'   => true,
                'message'   => 'Tenant onboarded successfully.',
                'tenant_id' => $tenantId,
            ];
        } catch (Throwable $e) {
            $this->db->rollBack();
            // Full detail stays server-side only — never echoed to the client (avoids leaking SQL/internal errors).
            error_log('Tenant onboarding failed: ' . $e->getMessage());

            $clientMessage = $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Onboarding failed due to a server error. Please try again.';

            return [
                'success' => false,
                'message' => $clientMessage,
            ];
        }
    }

    /**
     * Step 8 stub — no SMTP yet. Writes a row to email_log instead of
     * actually sending mail, so the workflow step is fully wired up
     * and easy to swap for a real mailer later. As of Module 3 Part 2,
     * the setup link is real (points at the onboarding confirmation
     * route with the raw, single-use setup token).
     */
    private function logWelcomeEmail(int $tenantId, string $recipientEmail, string $orgName, string $setupToken): void
    {
        $setupLink = 'index.php?route=setup&token=' . urlencode($setupToken);

        $subject = 'Welcome to DevSpire CRM, ' . $orgName;
        $body    = "Welcome Email Placeholder\n\n"
                 . "Your organization \"{$orgName}\" has been created.\n"
                 . "Complete your setup here: {$setupLink}\n"
                 . "This link expires in 24 hours and can only be used once.";

        // Sprint 02, Module 2 (CRM-1.4) Part 3 — branding is almost
        // always still unset at this exact moment (this fires during
        // tenant creation, before the admin has visited Branding
        // Settings), so this call mostly exercises the graceful
        // default path; it still centralizes the lookup rather than
        // skipping it.
        $branded = $this->brandingService->applyBrandingToEmail($tenantId, $subject, $body);

        $stmt = $this->db->prepare(
            'INSERT INTO email_log (tenant_id, recipient_email, subject, body) VALUES (:tenant_id, :email, :subject, :body)'
        );
        $stmt->execute([
            'tenant_id' => $tenantId,
            'email'     => $recipientEmail,
            'subject'   => $branded['subject'],
            'body'      => $branded['body'],
        ]);
    }

    public function listTenants(): array
    {
        return $this->tenantModel->all();
    }
}
