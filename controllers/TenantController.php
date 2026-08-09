<?php
/**
 * controllers/TenantController.php
 *
 * Handles HTTP requests for tenant onboarding: validates input,
 * delegates the actual work to TenantService, and returns JSON.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../services/TenantService.php';
require_once __DIR__ . '/../services/TenantSuspensionService.php';
require_once __DIR__ . '/../services/TenantBrandingService.php';
require_once __DIR__ . '/../services/TenantLogoService.php';

class TenantController
{
    private TenantService $tenantService;
    private TenantSuspensionService $tenantSuspensionService;
    private TenantBrandingService $tenantBrandingService;
    private TenantLogoService $tenantLogoService;

    public function __construct()
    {
        $db                            = getDbConnection();
        $this->tenantService           = new TenantService($db);
        $this->tenantSuspensionService = new TenantSuspensionService($db);
        $this->tenantBrandingService   = new TenantBrandingService($db);
        $this->tenantLogoService       = new TenantLogoService($db);
    }

    /** POST /routes/tenant.php?action=create */
    public function create(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $errors = $this->validate($input);

        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->tenantService->onboardTenant([
            'organization_name' => trim($input['organization_name']),
            'industry'          => trim($input['industry']),
            'admin_name'        => trim($input['admin_name']),
            'admin_email'       => strtolower(trim($input['admin_email'])),
            'password'          => $input['password'],
        ]);

        http_response_code($result['success'] ? 201 : 400);
        echo json_encode($result);
    }

    /** GET /routes/tenant.php?action=list */
    public function list(): void
    {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'tenants' => $this->tenantService->listTenants(),
        ]);
    }

    /**
     * POST /routes/tenant.php?action=suspend
     * Sprint 02, Module 1 (CRM-1.3) — Super Admin only (enforced by
     * RoleMiddleware in routes/tenant.php, not re-checked here).
     */
    public function suspend(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $tenantId = filter_var($input['tenant_id'] ?? null, FILTER_VALIDATE_INT);
        if ($tenantId === false || $tenantId === null || $tenantId < 1) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid tenant_id is required.']);
            return;
        }

        $reason = isset($input['reason']) ? trim((string) $input['reason']) : null;
        if ($reason !== null && strlen($reason) > 255) {
            $reason = substr($reason, 0, 255);
        }

        $result = $this->tenantSuspensionService->suspend($tenantId, Session::userId(), $reason);

        http_response_code($result['success'] ? 200 : 400);
        echo json_encode($result);
    }

    /**
     * POST /routes/tenant.php?action=reactivate
     * Sprint 02, Module 1 (CRM-1.3) — Super Admin only (enforced by
     * RoleMiddleware in routes/tenant.php, not re-checked here).
     */
    public function reactivate(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $tenantId = filter_var($input['tenant_id'] ?? null, FILTER_VALIDATE_INT);
        if ($tenantId === false || $tenantId === null || $tenantId < 1) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid tenant_id is required.']);
            return;
        }

        $result = $this->tenantSuspensionService->reactivate($tenantId, (int) Session::userId());

        http_response_code($result['success'] ? 200 : 400);
        echo json_encode($result);
    }

    /**
     * GET /routes/tenant.php?action=get-branding
     * Sprint 02, Module 2 (CRM-1.4) Part 1 — returns the current
     * tenant's branding settings. Tenant id always comes from
     * Session::tenantId(), never a client-supplied value (same
     * convention as BillingController).
     */
    public function getBranding(): void
    {
        header('Content-Type: application/json');

        $result = $this->tenantBrandingService->getBranding((int) Session::tenantId());

        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /**
     * POST /routes/tenant.php?action=update-branding
     * Sprint 02, Module 2 (CRM-1.4) Part 1 — updates the current
     * tenant's branding settings (workspace name, support email,
     * reply-to email). Logo upload is not part of this part.
     */
    public function updateBranding(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $errors = $this->validateBranding($input);

        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->tenantBrandingService->updateBranding(
            (int) Session::tenantId(),
            Session::userId(),
            [
                'workspace_name' => trim($input['workspace_name']),
                'support_email'  => strtolower(trim($input['support_email'])),
                'reply_to_email' => strtolower(trim($input['reply_to_email'])),
            ]
        );

        http_response_code($result['success'] ? 200 : 400);
        echo json_encode($result);
    }

    /**
     * GET /index.php?route=branding
     * Sprint 02, Module 2 (CRM-1.4) Part 2 — renders the Workspace
     * Branding settings page for the authenticated tenant. Guarded in
     * index.php by the same Auth + Tenant `$authGuard` convention Part
     * 1 used for get-branding/update-branding (branding is the tenant
     * managing its own settings, not a platform-level action).
     */
    public function brandingSettings(): void
    {
        $tenantId  = (int) Session::tenantId();
        $result    = $this->tenantBrandingService->getBranding($tenantId);
        $branding  = $result['success'] ? $result['branding'] : [];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/tenant/branding.php';
    }

    /**
     * POST /routes/tenant.php?action=upload-logo
     * Sprint 02, Module 2 (CRM-1.4) Part 2 — uploads/replaces the
     * current tenant's workspace logo. Sent as multipart/form-data
     * (not JSON) since it carries a file; the CSRF token travels as a
     * regular `csrf_token` form field instead of the JSON body Part
     * 1's actions read, so it's validated directly from $_POST here.
     */
    public function uploadLogo(): void
    {
        header('Content-Type: application/json');

        if (!Csrf::validate(Csrf::fromRequest($_POST))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        if (empty($_FILES['logo'])) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'message' => 'Please choose a logo file to upload.',
                'errors'  => ['logo' => 'Please choose a logo file to upload.'],
            ]);
            return;
        }

        $result = $this->tenantLogoService->uploadLogo((int) Session::tenantId(), Session::userId(), $_FILES['logo']);

        http_response_code($result['success'] ? 200 : 422);
        echo json_encode($result);
    }

    private function readJsonOrPostInput(): array
    {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }

    /** Server-side validation — the real source of truth (JS validation is UX only). */
    private function validate(array $input): array
    {
        $errors = [];

        if (empty($input['organization_name']) || strlen(trim($input['organization_name'])) < 2) {
            $errors['organization_name'] = 'Organization name is required (min 2 characters).';
        }

        if (empty($input['industry'])) {
            $errors['industry'] = 'Industry is required.';
        }

        if (empty($input['admin_name']) || strlen(trim($input['admin_name'])) < 2) {
            $errors['admin_name'] = 'Admin name is required (min 2 characters).';
        }

        if (empty($input['admin_email']) || !filter_var($input['admin_email'], FILTER_VALIDATE_EMAIL)) {
            $errors['admin_email'] = 'A valid admin email is required.';
        }

        if (empty($input['password']) || strlen($input['password']) < 8) {
            $errors['password'] = 'Password must be at least 8 characters.';
        }

        return $errors;
    }

    /**
     * Server-side validation for branding settings — same style/rules
     * as validate() above. Sprint 02, Module 2 (CRM-1.4) Part 1.
     */
    private function validateBranding(array $input): array
    {
        $errors = [];

        if (empty($input['workspace_name']) || strlen(trim($input['workspace_name'])) < 2) {
            $errors['workspace_name'] = 'Workspace name is required (min 2 characters).';
        }

        if (empty($input['support_email']) || !filter_var($input['support_email'], FILTER_VALIDATE_EMAIL)) {
            $errors['support_email'] = 'A valid support email is required.';
        }

        if (empty($input['reply_to_email']) || !filter_var($input['reply_to_email'], FILTER_VALIDATE_EMAIL)) {
            $errors['reply_to_email'] = 'A valid reply-to email is required.';
        }

        return $errors;
    }
}
