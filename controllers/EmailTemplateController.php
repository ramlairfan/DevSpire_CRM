<?php
/**
 * controllers/EmailTemplateController.php
 *
 * Sprint 06, Module 1, Part 2 — Email Template System.
 *
 * Handles HTTP requests for Email Templates: authorization (via
 * routes/crm.php + routes/deals.php middleware — CRUD/list/activate/
 * deactivate restricted to Tenant Admin/Manager via $configGuard,
 * same convention as PipelineController's stage config actions;
 * list-active/render are read-only lookups any authenticated CRM user
 * needs for the "Send Email" compose modal, so they use the plain
 * $authGuard), CSRF, input validation, and delegating to
 * EmailTemplateService. Contains no business logic — same thin-
 * controller convention as AccountController/EmailLogController.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../services/EmailTemplateService.php';

class EmailTemplateController
{
    private EmailTemplateService $templateService;

    public function __construct()
    {
        $db = getDbConnection();
        $this->templateService = new EmailTemplateService($db);
    }

    /** POST ?action=create-email-template */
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

        $result = $this->templateService->createTemplate((int) Session::tenantId(), $this->extractFields($input), Session::userId());

        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    /** GET ?action=get-email-template&id=123 */
    public function show(): void
    {
        header('Content-Type: application/json');

        $id = $this->requireIntParam($_GET['id'] ?? null);
        if ($id === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid template id is required.']);
            return;
        }

        $result = $this->templateService->getTemplate($id, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** GET ?action=list-email-templates&page=1&per_page=25&search=&status= */
    public function index(): void
    {
        header('Content-Type: application/json');

        $page    = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $perPage = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT) ?: 25;
        $search  = isset($_GET['search']) ? trim((string) $_GET['search']) : null;
        $status  = isset($_GET['status']) ? trim((string) $_GET['status']) : null;

        $result = $this->templateService->listTemplates((int) Session::tenantId(), (int) $page, (int) $perPage, $search, $status);

        http_response_code(200);
        echo json_encode($result);
    }

    /** GET ?action=list-active-email-templates — dropdown source for the "Send Email" compose modal. */
    public function activeList(): void
    {
        header('Content-Type: application/json');

        $result = $this->templateService->getActiveTemplates((int) Session::tenantId());

        http_response_code(200);
        echo json_encode($result);
    }

    /**
     * GET ?action=render-email-template&id=123&contact_id=&deal_id=
     *
     * Returns the template's subject/body with {{contact_name}} /
     * {{company_name}} placeholders replaced, so the compose modal
     * can pre-fill its existing subject/body fields. Read-only —
     * does not send or log anything (Part 1's send-email endpoint,
     * unchanged, does that once the user confirms).
     */
    public function render(): void
    {
        header('Content-Type: application/json');

        $id = $this->requireIntParam($_GET['id'] ?? null);
        if ($id === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid template id is required.']);
            return;
        }

        $contactId = isset($_GET['contact_id']) ? $this->requireIntParam($_GET['contact_id']) : null;
        $dealId    = isset($_GET['deal_id']) ? $this->requireIntParam($_GET['deal_id']) : null;

        $result = $this->templateService->renderTemplate((int) Session::tenantId(), $id, $contactId, $dealId);
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** POST ?action=update-email-template (expects id in body) */
    public function update(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $id = $this->requireIntParam($input['id'] ?? null);
        if ($id === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid template id is required.']);
            return;
        }

        $errors = $this->validate($input);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->templateService->updateTemplate($id, (int) Session::tenantId(), $this->extractFields($input));

        http_response_code($this->resolveStatus($result));
        echo json_encode($result);
    }

    /** POST ?action=delete-email-template (expects id in body) */
    public function delete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $id = $this->requireIntParam($input['id'] ?? null);
        if ($id === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid template id is required.']);
            return;
        }

        $result = $this->templateService->deleteTemplate($id, (int) Session::tenantId());

        http_response_code($this->resolveStatus($result));
        echo json_encode($result);
    }

    /** POST ?action=activate-email-template (expects id in body) */
    public function activate(): void
    {
        $this->setActive(true);
    }

    /** POST ?action=deactivate-email-template (expects id in body) */
    public function deactivate(): void
    {
        $this->setActive(false);
    }

    private function setActive(bool $isActive): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $id = $this->requireIntParam($input['id'] ?? null);
        if ($id === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid template id is required.']);
            return;
        }

        $result = $this->templateService->setActiveStatus($id, (int) Session::tenantId(), $isActive);

        http_response_code($this->resolveStatus($result));
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // Page-rendering methods, same split as AccountController's
    // listPage/createPage/editPage: JSON actions above are exactly
    // what these pages' JS calls via fetch().
    // -----------------------------------------------------------------

    /** GET index.php?route=email-templates */
    public function listPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/email_templates/list.php';
    }

    /** GET index.php?route=email-templates/create */
    public function createPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/email_templates/create.php';
    }

    /** GET index.php?route=email-templates/edit&id=123 */
    public function editPage(): void
    {
        $id = $this->requireIntParam($_GET['id'] ?? null);
        if ($id === null) {
            http_response_code(404);
            require __DIR__ . '/../views/email_templates/not_found.php';
            return;
        }

        $result = $this->templateService->getTemplate($id, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/email_templates/not_found.php';
            return;
        }

        $template  = $result['template'];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/email_templates/edit.php';
    }

    private function readJsonOrPostInput(): array
    {
        $raw  = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }

    private function requireIntParam($value): ?int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT);
        return ($result === false || $result === null || $result < 1) ? null : (int) $result;
    }

    /** Only the columns EmailTemplate/EmailTemplateService understand; anything else is ignored. */
    private function extractFields(array $input): array
    {
        $data = [];
        foreach (['template_name', 'email_subject', 'email_body'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $data[$field] = is_string($value) ? trim($value) : $value;
            }
        }
        if (array_key_exists('is_active', $input)) {
            $data['is_active'] = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        return $data;
    }

    /** Server-side validation — reuses the shared core/Validator.php helpers, same convention as AccountController::validate(). */
    private function validate(array $input): array
    {
        $errors = [];

        $error = Validator::required($input['template_name'] ?? null, 'Template name');
        if ($error) {
            $errors['template_name'] = $error;
        }
        $error = Validator::optionalMaxLength($input['template_name'] ?? null, 'Template name', 150);
        if ($error) {
            $errors['template_name'] = $error;
        }

        $error = Validator::required($input['email_subject'] ?? null, 'Subject');
        if ($error) {
            $errors['email_subject'] = $error;
        }
        $error = Validator::optionalMaxLength($input['email_subject'] ?? null, 'Subject', 200);
        if ($error) {
            $errors['email_subject'] = $error;
        }

        $error = Validator::required($input['email_body'] ?? null, 'Email body');
        if ($error) {
            $errors['email_body'] = $error;
        }

        return $errors;
    }

    private function resolveStatus(array $result): int
    {
        if ($result['success']) {
            return 200;
        }
        if ($result['message'] === 'Email template not found.') {
            return 404;
        }
        return str_contains($result['message'], 'already exists') ? 409 : 400;
    }
}
