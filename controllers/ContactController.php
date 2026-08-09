<?php
/**
 * controllers/ContactController.php
 *
 * Sprint 02, Module 3 (CRM-2.1) Part 1 — Contact & Account
 * Management backend foundation. Part 2 added the page-rendering
 * methods below (listPage/createPage/viewPage/editPage). Part 3
 * (CRM Integration & Data Quality) added the duplicate-override flag
 * and client IP passed into ContactService, max-length validation,
 * and 409 status codes for duplicate responses.
 *
 * Handles HTTP requests for Contacts: authorization (via
 * routes/crm.php middleware), CSRF, input validation, and
 * delegating to ContactService. Contains no business logic.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../services/ContactService.php';
require_once __DIR__ . '/../services/ContactImportService.php';

class ContactController
{
    private ContactService $contactService;
    private ContactImportService $contactImportService;

    public function __construct()
    {
        $db = getDbConnection();
        $this->contactService       = new ContactService($db);
        $this->contactImportService = new ContactImportService($db);
    }

    /** POST /routes/crm.php?action=create-contact */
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

        $result = $this->contactService->createContact(
            (int) Session::tenantId(),
            $this->extractFields($input),
            Session::userId(),
            $this->readOverrideFlag($input),
            $this->clientIp()
        );

        http_response_code($this->resolveCreateStatus($result));
        echo json_encode($result);
    }

    /** GET /routes/crm.php?action=get-contact&id=123 */
    public function show(): void
    {
        header('Content-Type: application/json');

        $contactId = $this->requireIntParam($_GET['id'] ?? null);
        if ($contactId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid contact id is required.']);
            return;
        }

        $result = $this->contactService->getContact($contactId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /**
     * GET /routes/crm.php?action=list-contacts&page=1&per_page=25&search=&status=&account_id=&tag_ids=&industry=&region=
     *
     * Sprint 03, Module 1 (CRM-2.4) Part 3 — tag_ids/industry/region
     * extend the existing endpoint rather than adding a new one.
     * tag_ids is a comma-separated list of tag ids (AND semantics,
     * see Contact::findByTenantId()); industry/region are exact-match
     * values sourced from get-contact-filter-options.
     */
    public function index(): void
    {
        header('Content-Type: application/json');

        $page      = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $perPage   = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT) ?: 25;
        $search    = isset($_GET['search']) ? trim((string) $_GET['search']) : null;
        $status    = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
        $accountId = isset($_GET['account_id']) ? $this->requireIntParam($_GET['account_id']) : null;
        $tagIds    = $this->readTagIdsParam($_GET['tag_ids'] ?? null);
        $industry  = isset($_GET['industry']) ? trim((string) $_GET['industry']) : null;
        $region    = isset($_GET['region']) ? trim((string) $_GET['region']) : null;

        $result = $this->contactService->listContacts(
            (int) Session::tenantId(),
            (int) $page,
            (int) $perPage,
            $search,
            $status,
            $accountId,
            $tagIds,
            $industry,
            $region
        );

        http_response_code(200);
        echo json_encode($result);
    }

    /**
     * GET /routes/crm.php?action=get-contact-filter-options
     *
     * Sprint 03, Module 1 (CRM-2.4) Part 3 — Industry/Region values
     * for the Contact list's filter dropdowns.
     */
    public function filterOptions(): void
    {
        header('Content-Type: application/json');

        $result = $this->contactService->getFilterOptions((int) Session::tenantId());
        http_response_code(200);
        echo json_encode($result);
    }

    /**
     * GET /routes/crm.php?action=get-contact-timeline&id=123
     *
     * Sprint 03, Module 1 — Contact Activity Timeline. Read-only;
     * delegates to ContactService::getActivityTimeline(), which
     * re-uses the audit trail already written by create/update/delete.
     */
    public function timeline(): void
    {
        header('Content-Type: application/json');

        $contactId = $this->requireIntParam($_GET['id'] ?? null);
        if ($contactId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid contact id is required.']);
            return;
        }

        $result = $this->contactService->getActivityTimeline($contactId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** POST /routes/crm.php?action=update-contact (expects id in body) */
    public function update(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $contactId = $this->requireIntParam($input['id'] ?? null);
        if ($contactId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid contact id is required.']);
            return;
        }

        $errors = $this->validate($input, partial: true);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->contactService->updateContact(
            $contactId,
            (int) Session::tenantId(),
            $this->extractFields($input),
            Session::userId(),
            $this->readOverrideFlag($input),
            $this->clientIp()
        );

        http_response_code($this->resolveUpdateStatus($result));
        echo json_encode($result);
    }

    /** POST /routes/crm.php?action=delete-contact (expects id in body) */
    public function delete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $contactId = $this->requireIntParam($input['id'] ?? null);
        if ($contactId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid contact id is required.']);
            return;
        }

        $result = $this->contactService->deleteContact($contactId, (int) Session::tenantId(), Session::userId(), $this->clientIp());

        http_response_code($result['success'] ? 200 : ($result['message'] === 'Contact not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /**
     * POST /routes/crm.php?action=import-contacts
     *
     * Sprint 03, Module 2 — Contact CSV Import. Multipart form upload
     * (not JSON — file uploads can't go through readJsonOrPostInput()),
     * so CSRF is read from the X-CSRF-Token header only, same as
     * TenantController's upload-logo action. Delegates all parsing,
     * validation, and duplicate handling to ContactImportService.
     */
    public function import(): void
    {
        header('Content-Type: application/json');

        if (!Csrf::validate(Csrf::fromRequest($_POST))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $file = $_FILES['csv_file'] ?? null;
        if (!is_array($file)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Please choose a CSV file to upload.']);
            return;
        }

        $result = $this->contactImportService->importFromFile(
            (int) Session::tenantId(),
            Session::userId(),
            $file,
            $this->clientIp()
        );

        http_response_code($result['success'] ? 200 : 422);
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // Sprint 02, Module 3 (CRM-2.1) Part 2 — Contact & Account
    // Management UI. These render the actual HTML pages; the JSON
    // action methods above (create/show/index/update/delete) are
    // unchanged and are exactly what the pages' JS calls via fetch().
    // Every method still resolves tenant_id from Session::tenantId()
    // only, and reuses ContactService — no business logic is
    // duplicated here.
    // -----------------------------------------------------------------

    /** GET index.php?route=contacts */
    public function listPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/contacts/list.php';
    }

    /** GET index.php?route=contacts/create */
    public function createPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/contacts/create.php';
    }

    /** GET index.php?route=contacts/import — Sprint 03, Module 2. */
    public function importPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/contacts/import.php';
    }

    /** GET index.php?route=contacts/view&id=123 */
    public function viewPage(): void
    {
        $contactId = $this->requireIntParam($_GET['id'] ?? null);
        if ($contactId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/contacts/not_found.php';
            return;
        }

        $result = $this->contactService->getContact($contactId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/contacts/not_found.php';
            return;
        }

        $contact   = $result['contact'];
        $db        = getDbConnection();
        require_once __DIR__ . '/../models/User.php';
        $userModel = new User($db);
        $tenantId  = (int) Session::tenantId();
        $createdBy = $contact['created_by'] ? $userModel->findById($tenantId, (int) $contact['created_by']) : null;
        $updatedBy = $contact['updated_by'] ? $userModel->findById($tenantId, (int) $contact['updated_by']) : null;
        $stats     = $this->contactService->getContactStatistics($contactId, $tenantId);
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/contacts/view.php';
    }

    /** GET index.php?route=contacts/edit&id=123 */
    public function editPage(): void
    {
        $contactId = $this->requireIntParam($_GET['id'] ?? null);
        if ($contactId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/contacts/not_found.php';
            return;
        }

        $result = $this->contactService->getContact($contactId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/contacts/not_found.php';
            return;
        }

        $contact   = $result['contact'];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/contacts/edit.php';
    }

    private function readJsonOrPostInput(): array
    {
        $raw  = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }

    /**
     * Sprint 02, Module 3 (CRM-2.1) Part 3 — the "Continue Anyway" choice
     * on the duplicate-warning dialog resubmits the exact same request
     * with this flag set, so the service bypasses its own duplicate
     * check and logs a "Duplicate Override" audit event instead.
     */
    private function readOverrideFlag(array $input): bool
    {
        return filter_var($input['override_duplicate'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** Best-effort client IP for the audit log; never trusted for security decisions. */
    private function clientIp(): ?string
    {
        return $_SERVER['REMOTE_ADDR'] ?? null;
    }

    private function resolveCreateStatus(array $result): int
    {
        if ($result['success']) {
            return 201;
        }
        return !empty($result['duplicate']) ? 409 : 400;
    }

    private function resolveUpdateStatus(array $result): int
    {
        if ($result['success']) {
            return 200;
        }
        if (!empty($result['duplicate'])) {
            return 409;
        }
        return $result['message'] === 'Contact not found.' ? 404 : 400;
    }

    private function requireIntParam($value): ?int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT);
        return ($result === false || $result === null || $result < 1) ? null : (int) $result;
    }

    /**
     * Sprint 03, Module 1 (CRM-2.4) Part 3 — parses the comma-separated
     * tag_ids query param into an int array for ContactService.
     * Returns null when the filter wasn't applied at all (param
     * absent/empty string), vs. an empty array if it was applied with
     * only invalid ids — Contact::findByTenantId() treats that as
     * "match nothing" rather than "no filter", so a client can never
     * turn off the tag filter by sending garbage ids.
     */
    private function readTagIdsParam($value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $ids = array_map('trim', explode(',', (string) $value));
        $ids = array_filter($ids, static fn($id) => filter_var($id, FILTER_VALIDATE_INT) !== false && (int) $id > 0);

        return array_values(array_map('intval', $ids));
    }

    /** Only the columns Contact/ContactService understand; anything else is ignored. */
    private function extractFields(array $input): array
    {
        $data = [];

        foreach (['first_name', 'last_name', 'email', 'phone', 'mobile', 'job_title', 'notes', 'status'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $data[$field] = is_string($value) ? trim($value) : $value;
            }
        }

        // account_id is nullable-by-design (see Contact model docblock):
        // an explicit null unlinks the contact from any account.
        if (array_key_exists('account_id', $input)) {
            $data['account_id'] = $input['account_id'] === null || $input['account_id'] === ''
                ? null
                : (int) $input['account_id'];
        }

        return $data;
    }

    /**
     * Server-side validation — the real source of truth. Reuses the
     * shared core/Validator.php helpers.
     *
     * @param bool $partial When true (update), required fields are
     *                       only checked if present in $input.
     */
    private function validate(array $input, bool $partial = false): array
    {
        $errors = [];

        if (!$partial || array_key_exists('first_name', $input)) {
            $error = Validator::required($input['first_name'] ?? null, 'First name', 2);
            if ($error) {
                $errors['first_name'] = $error;
            }
        }
        $error = Validator::optionalMaxLength($input['first_name'] ?? null, 'First name', 100);
        if ($error) {
            $errors['first_name'] = $error;
        }

        if (!$partial || array_key_exists('last_name', $input)) {
            $error = Validator::required($input['last_name'] ?? null, 'Last name', 2);
            if ($error) {
                $errors['last_name'] = $error;
            }
        }
        $error = Validator::optionalMaxLength($input['last_name'] ?? null, 'Last name', 100);
        if ($error) {
            $errors['last_name'] = $error;
        }

        $error = Validator::optionalEmail($input['email'] ?? null, 'Email');
        if ($error) {
            $errors['email'] = $error;
        }
        $error = Validator::optionalMaxLength($input['email'] ?? null, 'Email', 150);
        if ($error) {
            $errors['email'] = $error;
        }

        $error = Validator::optionalPhone($input['phone'] ?? null, 'Phone');
        if ($error) {
            $errors['phone'] = $error;
        }

        $error = Validator::optionalPhone($input['mobile'] ?? null, 'Mobile');
        if ($error) {
            $errors['mobile'] = $error;
        }

        $error = Validator::optionalMaxLength($input['job_title'] ?? null, 'Job title', 100);
        if ($error) {
            $errors['job_title'] = $error;
        }

        $error = Validator::inEnum($input['status'] ?? null, 'Status', ['active', 'inactive']);
        if ($error) {
            $errors['status'] = $error;
        }

        if (isset($input['account_id']) && $input['account_id'] !== '' && $input['account_id'] !== null) {
            if (filter_var($input['account_id'], FILTER_VALIDATE_INT) === false) {
                $errors['account_id'] = 'Account id must be a valid integer.';
            }
        }

        return $errors;
    }
}
