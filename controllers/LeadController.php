<?php
/**
 * controllers/LeadController.php
 *
 * Sprint 03, Module 4 — Lead Capture & Auto-Routing Engine.
 *
 * Handles HTTP requests for leads and lead routing rules. capture()
 * is the one PUBLIC action here (no session) — everything else
 * requires the same Auth+Tenant+Plan('crm') guard as
 * ContactController, applied in routes/leads.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../services/LeadService.php';
require_once __DIR__ . '/../services/LeadRoutingService.php';

class LeadController
{
    private LeadService $leadService;
    private LeadRoutingService $routingService;
    private Tenant $tenantModel;

    public function __construct()
    {
        $db = getDbConnection();
        $this->leadService    = new LeadService($db);
        $this->routingService = new LeadRoutingService($db);
        $this->tenantModel    = new Tenant($db);
    }

    // -----------------------------------------------------------------
    // Public capture endpoint — no session, identifies the tenant by
    // its lead_api_key instead. This is the "Lead Capture" front door:
    // an external website form or webhook posts here directly.
    // -----------------------------------------------------------------

    /**
     * POST /routes/leads.php?action=capture-lead
     * Body: { tenant_key, first_name, last_name?, email?, phone?, company?, source?, message? }
     * No CSRF check (no session exists to hold a token) — the
     * tenant_key itself is what authorizes this request, the same way
     * an API key would on any public webhook endpoint.
     */
    public function capture(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        $tenantKey = trim((string) ($input['tenant_key'] ?? ''));
        if ($tenantKey === '') {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'A valid tenant_key is required.']);
            return;
        }

        $tenant = $this->tenantModel->findByLeadApiKey($tenantKey);
        if ($tenant === null) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Invalid tenant_key.']);
            return;
        }
        if ($tenant['status'] === 'suspended') {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'This organization\'s account is currently suspended.']);
            return;
        }

        $data = [
            'first_name' => trim((string) ($input['first_name'] ?? '')),
            'last_name'  => isset($input['last_name']) ? trim((string) $input['last_name']) : null,
            'email'      => isset($input['email']) ? trim((string) $input['email']) : null,
            'phone'      => isset($input['phone']) ? trim((string) $input['phone']) : null,
            'company'    => isset($input['company']) ? trim((string) $input['company']) : null,
            'source'     => trim((string) ($input['source'] ?? 'website')),
            'message'    => isset($input['message']) ? trim((string) $input['message']) : null,
        ];

        $result = $this->leadService->captureLead((int) $tenant['id'], $data, null, $this->clientIp());
        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // Authenticated lead CRUD
    // -----------------------------------------------------------------

    /** POST /routes/leads.php?action=create-lead — internal "Add Lead" form, still routes through captureLead(). */
    public function create(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $errors = $this->validate($input);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $data = $this->extractFields($input);
        $data['source'] = $data['source'] ?? 'manual';

        $result = $this->leadService->captureLead((int) Session::tenantId(), $data, Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    /** GET /routes/leads.php?action=list-leads&page=1&per_page=25&search=&status=&assigned_to= */
    public function index(): void
    {
        header('Content-Type: application/json');

        $page       = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $perPage    = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT) ?: 25;
        $search     = isset($_GET['search']) ? trim((string) $_GET['search']) : null;
        $status     = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
        $assignedTo = isset($_GET['assigned_to']) ? $this->requireIntParam($_GET['assigned_to']) : null;

        $result = $this->leadService->listLeads((int) Session::tenantId(), (int) $page, (int) $perPage, $search, $status, $assignedTo);
        http_response_code(200);
        echo json_encode($result);
    }

    /** GET /routes/leads.php?action=get-lead&id=123 */
    public function show(): void
    {
        header('Content-Type: application/json');

        $leadId = $this->requireIntParam($_GET['id'] ?? null);
        if ($leadId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid lead id is required.']);
            return;
        }

        $result = $this->leadService->getLead($leadId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** GET /routes/leads.php?action=get-lead-timeline&id=123 */
    public function timeline(): void
    {
        header('Content-Type: application/json');

        $leadId = $this->requireIntParam($_GET['id'] ?? null);
        if ($leadId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid lead id is required.']);
            return;
        }

        $result = $this->leadService->getLeadTimeline($leadId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** POST /routes/leads.php?action=update-lead (expects id in body) */
    public function update(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $leadId = $this->requireIntParam($input['id'] ?? null);
        if ($leadId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid lead id is required.']);
            return;
        }

        $errors = $this->validate($input, partial: true);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->leadService->updateLead($leadId, (int) Session::tenantId(), $this->extractFields($input, partial: true), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Lead not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /** POST /routes/leads.php?action=delete-lead (expects id in body) */
    public function delete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $leadId = $this->requireIntParam($input['id'] ?? null);
        if ($leadId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid lead id is required.']);
            return;
        }

        $result = $this->leadService->deleteLead($leadId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Lead not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /** POST /routes/leads.php?action=convert-lead — Body: { id, create_deal?, deal_value?, deal_title? } */
    public function convert(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $leadId = $this->requireIntParam($input['id'] ?? null);
        if ($leadId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid lead id is required.']);
            return;
        }

        $createDeal = filter_var($input['create_deal'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $dealValue  = isset($input['deal_value']) && $input['deal_value'] !== '' ? (float) $input['deal_value'] : null;
        $dealTitle  = isset($input['deal_title']) ? trim((string) $input['deal_title']) : null;

        $result = $this->leadService->convertLead($leadId, (int) Session::tenantId(), Session::userId(), $this->clientIp(), $createDeal, $dealValue, $dealTitle);
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Lead not found.' ? 404 : 400));
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // Routing rules CRUD (Tenant Admin / Manager only — enforced via
    // RoleMiddleware in routes/leads.php)
    // -----------------------------------------------------------------

    /** GET /routes/leads.php?action=list-routing-rules */
    public function listRoutingRules(): void
    {
        header('Content-Type: application/json');
        $result = $this->routingService->listRules((int) Session::tenantId());
        http_response_code(200);
        echo json_encode($result);
    }

    /** POST /routes/leads.php?action=create-routing-rule */
    public function createRoutingRule(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $data = $this->extractRuleFields($input);
        $result = $this->routingService->createRule((int) Session::tenantId(), $data, Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    /** POST /routes/leads.php?action=update-routing-rule (expects id in body) */
    public function updateRoutingRule(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $ruleId = $this->requireIntParam($input['id'] ?? null);
        if ($ruleId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid rule id is required.']);
            return;
        }

        $data = $this->extractRuleFields($input);
        $result = $this->routingService->updateRule($ruleId, (int) Session::tenantId(), $data, Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Routing rule not found.' ? 404 : 422));
        echo json_encode($result);
    }

    /** POST /routes/leads.php?action=delete-routing-rule (expects id in body) */
    public function deleteRoutingRule(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $ruleId = $this->requireIntParam($input['id'] ?? null);
        if ($ruleId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid rule id is required.']);
            return;
        }

        $result = $this->routingService->deleteRule($ruleId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Routing rule not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /** GET /routes/leads.php?action=get-api-key — Tenant Admin/Manager only. */
    public function getApiKey(): void
    {
        header('Content-Type: application/json');
        $tenant = $this->tenantModel->findById((int) Session::tenantId());
        echo json_encode(['success' => true, 'lead_api_key' => $tenant['lead_api_key'] ?? null]);
    }

    /** POST /routes/leads.php?action=regenerate-api-key — Tenant Admin only. */
    public function regenerateApiKey(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $newKey = $this->tenantModel->regenerateLeadApiKey((int) Session::tenantId());
        echo json_encode(['success' => true, 'lead_api_key' => $newKey]);
    }

    // -----------------------------------------------------------------
    // Page renderers
    // -----------------------------------------------------------------

    /** GET index.php?route=leads */
    public function listPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/leads/list.php';
    }

    /** GET index.php?route=leads/create */
    public function createPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/leads/create.php';
    }

    /** GET index.php?route=leads/view&id=123 */
    public function viewPage(): void
    {
        $leadId = $this->requireIntParam($_GET['id'] ?? null);
        if ($leadId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/leads/not_found.php';
            return;
        }

        $result = $this->leadService->getLead($leadId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/leads/not_found.php';
            return;
        }

        $lead      = $result['lead'];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/leads/view.php';
    }

    /** GET index.php?route=leads/edit&id=123 */
    public function editPage(): void
    {
        $leadId = $this->requireIntParam($_GET['id'] ?? null);
        if ($leadId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/leads/not_found.php';
            return;
        }

        $result = $this->leadService->getLead($leadId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/leads/not_found.php';
            return;
        }

        $lead      = $result['lead'];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/leads/edit.php';
    }

    /** GET index.php?route=leads/routing — routing rules + API key settings page. */
    public function routingSettingsPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/leads/routing.php';
    }

    private function readJsonOrPostInput(): array
    {
        $raw  = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }

    private function checkCsrf(array $input): bool
    {
        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return false;
        }
        return true;
    }

    private function clientIp(): ?string
    {
        return $_SERVER['REMOTE_ADDR'] ?? null;
    }

    private function requireIntParam($value): ?int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT);
        return ($result === false || $result === null || $result < 1) ? null : (int) $result;
    }

    private function extractFields(array $input, bool $partial = false): array
    {
        $data = [];
        foreach (['first_name', 'last_name', 'email', 'phone', 'company', 'source', 'message', 'status'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $data[$field] = is_string($value) ? trim($value) : $value;
            }
        }
        if (array_key_exists('assigned_to', $input)) {
            $data['assigned_to'] = $input['assigned_to'] === null || $input['assigned_to'] === '' ? null : (int) $input['assigned_to'];
        }
        return $data;
    }

    private function extractRuleFields(array $input): array
    {
        $data = [];
        foreach (['rule_name', 'match_field', 'match_value'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = trim((string) $input[$field]);
            }
        }
        if (array_key_exists('assign_to_user_id', $input)) {
            $data['assign_to_user_id'] = (int) $input['assign_to_user_id'];
        }
        if (array_key_exists('priority', $input)) {
            $data['priority'] = (int) $input['priority'];
        }
        if (array_key_exists('is_active', $input)) {
            $data['is_active'] = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN);
        }
        return $data;
    }

    private function validate(array $input, bool $partial = false): array
    {
        $errors = [];

        if (!$partial || array_key_exists('first_name', $input)) {
            $error = Validator::required($input['first_name'] ?? null, 'First name', 2);
            if ($error) {
                $errors['first_name'] = $error;
            }
        }

        $error = Validator::optionalEmail($input['email'] ?? null, 'Email');
        if ($error) {
            $errors['email'] = $error;
        }

        $error = Validator::optionalPhone($input['phone'] ?? null, 'Phone');
        if ($error) {
            $errors['phone'] = $error;
        }

        if (!$partial && empty($input['email']) && empty($input['phone'])) {
            $errors['email'] = 'Either an email or a phone number is required.';
        }

        if (isset($input['status']) && !in_array($input['status'], ['new', 'contacted', 'qualified', 'disqualified', 'converted'], true)) {
            $errors['status'] = 'Invalid status.';
        }

        return $errors;
    }
}
