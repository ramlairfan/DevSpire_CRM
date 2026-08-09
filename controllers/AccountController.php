<?php
/**
 * controllers/AccountController.php
 *
 * Sprint 02, Module 3 (CRM-2.1) Part 1 — Contact & Account
 * Management backend foundation. Part 2 added the page-rendering
 * methods below (listPage/createPage/viewPage/editPage). Part 3
 * (CRM Integration & Data Quality) added the duplicate-override flag
 * and client IP passed into AccountService, max-length validation,
 * and 409 status codes for duplicate/conflict responses.
 *
 * Handles HTTP requests for Accounts: authorization (via
 * routes/crm.php middleware), CSRF, input validation, and
 * delegating to AccountService. Contains no business logic.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../services/AccountService.php';

class AccountController
{
    private AccountService $accountService;

    public function __construct()
    {
        $db = getDbConnection();
        $this->accountService = new AccountService($db);
    }

    /** POST /routes/crm.php?action=create-account */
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

        $result = $this->accountService->createAccount(
            (int) Session::tenantId(),
            $this->extractFields($input),
            Session::userId(),
            $this->readOverrideFlag($input),
            $this->clientIp()
        );

        http_response_code($this->resolveCreateStatus($result));
        echo json_encode($result);
    }

    /** GET /routes/crm.php?action=get-account&id=123 */
    public function show(): void
    {
        header('Content-Type: application/json');

        $accountId = $this->requireIntParam($_GET['id'] ?? null);
        if ($accountId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid account id is required.']);
            return;
        }

        $result = $this->accountService->getAccount($accountId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** GET /routes/crm.php?action=list-accounts&page=1&per_page=25&search=&status= */
    public function index(): void
    {
        header('Content-Type: application/json');

        $page    = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $perPage = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT) ?: 25;
        $search  = isset($_GET['search']) ? trim((string) $_GET['search']) : null;
        $status  = isset($_GET['status']) ? trim((string) $_GET['status']) : null;

        $result = $this->accountService->listAccounts(
            (int) Session::tenantId(),
            (int) $page,
            (int) $perPage,
            $search,
            $status
        );

        http_response_code(200);
        echo json_encode($result);
    }

    /** POST /routes/crm.php?action=update-account (expects id in body) */
    public function update(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $accountId = $this->requireIntParam($input['id'] ?? null);
        if ($accountId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid account id is required.']);
            return;
        }

        $errors = $this->validate($input, partial: true);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->accountService->updateAccount(
            $accountId,
            (int) Session::tenantId(),
            $this->extractFields($input),
            Session::userId(),
            $this->readOverrideFlag($input),
            $this->clientIp()
        );

        http_response_code($this->resolveUpdateStatus($result));
        echo json_encode($result);
    }

    /** POST /routes/crm.php?action=delete-account (expects id in body) */
    public function delete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $accountId = $this->requireIntParam($input['id'] ?? null);
        if ($accountId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid account id is required.']);
            return;
        }

        $result = $this->accountService->deleteAccount($accountId, (int) Session::tenantId(), Session::userId(), $this->clientIp());

        http_response_code($this->resolveDeleteStatus($result));
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // Sprint 02, Module 3 (CRM-2.1) Part 2 — Contact & Account
    // Management UI. These render the actual HTML pages; the JSON
    // action methods above (create/show/index/update/delete) are
    // unchanged and are exactly what the pages' JS calls via fetch().
    // Every method still resolves tenant_id from Session::tenantId()
    // only, and reuses AccountService — no business logic is
    // duplicated here.
    // -----------------------------------------------------------------

    /** GET index.php?route=accounts */
    public function listPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/accounts/list.php';
    }

    /** GET index.php?route=accounts/create */
    public function createPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/accounts/create.php';
    }

    /** GET index.php?route=accounts/view&id=123 */
    public function viewPage(): void
    {
        $accountId = $this->requireIntParam($_GET['id'] ?? null);
        if ($accountId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/accounts/not_found.php';
            return;
        }

        $result = $this->accountService->getAccount($accountId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/accounts/not_found.php';
            return;
        }

        $account  = $result['account'];
        $db       = getDbConnection();
        require_once __DIR__ . '/../models/User.php';
        $userModel   = new User($db);
        $tenantId    = (int) Session::tenantId();
        $createdBy   = $account['created_by'] ? $userModel->findById($tenantId, (int) $account['created_by']) : null;
        $updatedBy   = $account['updated_by'] ? $userModel->findById($tenantId, (int) $account['updated_by']) : null;
        $stats       = $this->accountService->getAccountStatistics($accountId, $tenantId);
        $csrfToken   = Csrf::token();

        require __DIR__ . '/../views/accounts/view.php';
    }

    /** GET index.php?route=accounts/edit&id=123 */
    public function editPage(): void
    {
        $accountId = $this->requireIntParam($_GET['id'] ?? null);
        if ($accountId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/accounts/not_found.php';
            return;
        }

        $result = $this->accountService->getAccount($accountId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/accounts/not_found.php';
            return;
        }

        $account   = $result['account'];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/accounts/edit.php';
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
        return $result['message'] === 'Account not found.' ? 404 : 400;
    }

    private function resolveDeleteStatus(array $result): int
    {
        if ($result['success']) {
            return 200;
        }
        if ($result['message'] === 'Account not found.') {
            return 404;
        }
        // The "contacts still linked" business rule (AccountService::
        // deleteAccount) is a conflict with existing data, not a plain
        // bad request.
        return str_contains($result['message'], 'still linked') ? 409 : 400;
    }

    private function requireIntParam($value): ?int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT);
        return ($result === false || $result === null || $result < 1) ? null : (int) $result;
    }

    /** Only the columns Account/AccountService understand; anything else is ignored. */
    private function extractFields(array $input): array
    {
        $fields = [
            'company_name', 'industry', 'website', 'phone', 'email',
            'billing_address', 'shipping_address', 'city', 'state',
            'country', 'postal_code', 'notes', 'status',
        ];

        $data = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $data[$field] = is_string($value) ? trim($value) : $value;
            }
        }

        return $data;
    }

    /**
     * Server-side validation — the real source of truth. Reuses the
     * shared core/Validator.php helpers (same convention future
     * Lead/Opportunity controllers should follow).
     *
     * @param bool $partial When true (update), required fields are
     *                       only checked if present in $input.
     */
    private function validate(array $input, bool $partial = false): array
    {
        $errors = [];

        if (!$partial || array_key_exists('company_name', $input)) {
            $error = Validator::required($input['company_name'] ?? null, 'Company name', 2);
            if ($error) {
                $errors['company_name'] = $error;
            }
        }
        $error = Validator::optionalMaxLength($input['company_name'] ?? null, 'Company name', 150);
        if ($error) {
            $errors['company_name'] = $error;
        }

        $error = Validator::optionalEmail($input['email'] ?? null, 'Email');
        if ($error) {
            $errors['email'] = $error;
        }
        $error = Validator::optionalMaxLength($input['email'] ?? null, 'Email', 150);
        if ($error) {
            $errors['email'] = $error;
        }

        $error = Validator::optionalUrl($input['website'] ?? null, 'Website');
        if ($error) {
            $errors['website'] = $error;
        }
        $error = Validator::optionalMaxLength($input['website'] ?? null, 'Website', 255);
        if ($error) {
            $errors['website'] = $error;
        }

        $error = Validator::optionalPhone($input['phone'] ?? null, 'Phone');
        if ($error) {
            $errors['phone'] = $error;
        }

        $error = Validator::inEnum($input['status'] ?? null, 'Status', ['active', 'inactive']);
        if ($error) {
            $errors['status'] = $error;
        }

        foreach ([
            'industry'          => 100,
            'billing_address'   => 255,
            'shipping_address'  => 255,
            'city'              => 100,
            'state'             => 100,
            'country'           => 100,
            'postal_code'       => 20,
        ] as $field => $maxLength) {
            $error = Validator::optionalMaxLength($input[$field] ?? null, ucfirst(str_replace('_', ' ', $field)), $maxLength);
            if ($error) {
                $errors[$field] = $error;
            }
        }

        return $errors;
    }
}
