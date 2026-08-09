<?php
/**
 * controllers/DealController.php
 *
 * Sprint 03, Module 3 — Configurable Pipeline Stages & Deal Movement.
 *
 * Handles HTTP requests for deals: authorization (via routes/deals.php
 * middleware), CSRF, input validation, and delegating to DealService.
 * Contains no business logic. move() is the "Deal Movement" endpoint
 * the kanban board's drag-and-drop calls.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../services/DealService.php';
require_once __DIR__ . '/../services/PipelineService.php';

class DealController
{
    private DealService $dealService;
    private PipelineService $pipelineService;

    public function __construct()
    {
        $db = getDbConnection();
        $this->dealService     = new DealService($db);
        $this->pipelineService = new PipelineService($db);
    }

    /** GET /routes/deals.php?action=get-board */
    public function board(): void
    {
        header('Content-Type: application/json');
        $result = $this->dealService->getBoard((int) Session::tenantId());
        http_response_code(200);
        echo json_encode($result);
    }

    /** GET /routes/deals.php?action=list-deals&page=1&per_page=25&search=&status=&stage_id=&owner_id= */
    public function index(): void
    {
        header('Content-Type: application/json');

        $page     = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $perPage  = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT) ?: 25;
        $search   = isset($_GET['search']) ? trim((string) $_GET['search']) : null;
        $status   = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
        $stageId  = isset($_GET['stage_id']) ? $this->requireIntParam($_GET['stage_id']) : null;
        $ownerId  = isset($_GET['owner_id']) ? $this->requireIntParam($_GET['owner_id']) : null;

        $result = $this->dealService->listDeals((int) Session::tenantId(), (int) $page, (int) $perPage, $search, $status, $stageId, $ownerId);
        http_response_code(200);
        echo json_encode($result);
    }

    /** GET /routes/deals.php?action=get-deal&id=123 */
    public function show(): void
    {
        header('Content-Type: application/json');

        $dealId = $this->requireIntParam($_GET['id'] ?? null);
        if ($dealId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid deal id is required.']);
            return;
        }

        $result = $this->dealService->getDeal($dealId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** GET /routes/deals.php?action=get-deal-timeline&id=123 */
    public function timeline(): void
    {
        header('Content-Type: application/json');

        $dealId = $this->requireIntParam($_GET['id'] ?? null);
        if ($dealId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid deal id is required.']);
            return;
        }

        $result = $this->dealService->getDealTimeline($dealId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** POST /routes/deals.php?action=create-deal */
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

        $result = $this->dealService->createDeal((int) Session::tenantId(), $this->extractFields($input), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 201 : 400);
        echo json_encode($result);
    }

    /** POST /routes/deals.php?action=update-deal (expects id in body) */
    public function update(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $dealId = $this->requireIntParam($input['id'] ?? null);
        if ($dealId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid deal id is required.']);
            return;
        }

        $errors = $this->validate($input, partial: true);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->dealService->updateDeal($dealId, (int) Session::tenantId(), $this->extractFields($input), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Deal not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /**
     * POST /routes/deals.php?action=move-deal
     * Body: { id, stage_id, lost_reason? }
     * The kanban board's drag-and-drop calls this on drop.
     */
    public function move(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $dealId  = $this->requireIntParam($input['id'] ?? null);
        $stageId = $this->requireIntParam($input['stage_id'] ?? null);
        if ($dealId === null || $stageId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid deal id and stage id are required.']);
            return;
        }

        $lostReason = isset($input['lost_reason']) ? trim((string) $input['lost_reason']) : null;

        $result = $this->dealService->moveDeal($dealId, (int) Session::tenantId(), $stageId, $lostReason, Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Deal not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /** POST /routes/deals.php?action=delete-deal (expects id in body) */
    public function delete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $dealId = $this->requireIntParam($input['id'] ?? null);
        if ($dealId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid deal id is required.']);
            return;
        }

        $result = $this->dealService->deleteDeal($dealId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Deal not found.' ? 404 : 400));
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // Page renderers
    // -----------------------------------------------------------------

    /** GET index.php?route=deals */
    public function boardPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/deals/board.php';
    }

    /** GET index.php?route=deals/create */
    public function createPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/deals/create.php';
    }

    /** GET index.php?route=deals/view&id=123 */
    public function viewPage(): void
    {
        $dealId = $this->requireIntParam($_GET['id'] ?? null);
        if ($dealId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/deals/not_found.php';
            return;
        }

        $result = $this->dealService->getDeal($dealId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/deals/not_found.php';
            return;
        }

        $deal      = $result['deal'];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/deals/view.php';
    }

    /** GET index.php?route=deals/edit&id=123 */
    public function editPage(): void
    {
        $dealId = $this->requireIntParam($_GET['id'] ?? null);
        if ($dealId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/deals/not_found.php';
            return;
        }

        $result = $this->dealService->getDeal($dealId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/deals/not_found.php';
            return;
        }

        $deal      = $result['deal'];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/deals/edit.php';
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

    private function extractFields(array $input): array
    {
        $data = [];

        foreach (['title', 'currency', 'expected_close_date', 'notes'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $data[$field] = is_string($value) ? trim($value) : $value;
            }
        }

        foreach (['account_id', 'contact_id', 'owner_id', 'stage_id'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $input[$field] === null || $input[$field] === '' ? null : (int) $input[$field];
            }
        }

        if (array_key_exists('value', $input)) {
            $data['value'] = $input['value'] === '' || $input['value'] === null ? 0 : (float) $input['value'];
        }

        return $data;
    }

    private function validate(array $input, bool $partial = false): array
    {
        $errors = [];

        if (!$partial || array_key_exists('title', $input)) {
            $error = Validator::required($input['title'] ?? null, 'Title', 2);
            if ($error) {
                $errors['title'] = $error;
            }
        }
        $error = Validator::optionalMaxLength($input['title'] ?? null, 'Title', 150);
        if ($error) {
            $errors['title'] = $error;
        }

        if (isset($input['value']) && $input['value'] !== '' && !is_numeric($input['value'])) {
            $errors['value'] = 'Deal value must be a number.';
        }

        if (isset($input['currency']) && $input['currency'] !== '') {
            $error = Validator::optionalMaxLength($input['currency'], 'Currency', 3);
            if ($error) {
                $errors['currency'] = $error;
            }
        }

        if (isset($input['expected_close_date']) && $input['expected_close_date'] !== '') {
            $date = DateTime::createFromFormat('Y-m-d', $input['expected_close_date']);
            if (!$date || $date->format('Y-m-d') !== $input['expected_close_date']) {
                $errors['expected_close_date'] = 'Expected close date must be a valid date (YYYY-MM-DD).';
            }
        }

        foreach (['account_id', 'contact_id', 'owner_id', 'stage_id'] as $field) {
            if (isset($input[$field]) && $input[$field] !== '' && $input[$field] !== null
                && filter_var($input[$field], FILTER_VALIDATE_INT) === false) {
                $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' must be a valid integer.';
            }
        }

        return $errors;
    }
}
