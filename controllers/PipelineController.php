<?php
/**
 * controllers/PipelineController.php
 *
 * Sprint 03, Module 3 — Configurable Pipeline Stages & Deal Movement.
 *
 * Handles HTTP requests for pipeline_stages: authorization (via
 * routes/deals.php middleware — stage configuration is restricted to
 * Tenant Admin/Manager, unlike deal CRUD which any authenticated CRM
 * user can do), CSRF, input validation, and delegating to
 * PipelineService. Contains no business logic.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../services/PipelineService.php';

class PipelineController
{
    private PipelineService $pipelineService;

    public function __construct()
    {
        $this->pipelineService = new PipelineService(getDbConnection());
    }

    /** GET /routes/deals.php?action=list-stages */
    public function index(): void
    {
        header('Content-Type: application/json');
        $result = $this->pipelineService->listStages((int) Session::tenantId());
        http_response_code(200);
        echo json_encode($result);
    }

    /** POST /routes/deals.php?action=create-stage */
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

        $result = $this->pipelineService->createStage(
            (int) Session::tenantId(),
            $this->extractFields($input),
            Session::userId(),
            $this->clientIp()
        );

        http_response_code($result['success'] ? 201 : 400);
        echo json_encode($result);
    }

    /** POST /routes/deals.php?action=update-stage (expects id in body) */
    public function update(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $stageId = $this->requireIntParam($input['id'] ?? null);
        if ($stageId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid stage id is required.']);
            return;
        }

        $errors = $this->validate($input, partial: true);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->pipelineService->updateStage(
            $stageId,
            (int) Session::tenantId(),
            $this->extractFields($input),
            Session::userId(),
            $this->clientIp()
        );

        http_response_code($result['success'] ? 200 : ($result['message'] === 'Pipeline stage not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /** POST /routes/deals.php?action=reorder-stages (expects stage_ids: [3,1,2]) */
    public function reorder(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $ids = $input['stage_ids'] ?? null;
        if (!is_array($ids) || empty($ids)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'stage_ids must be a non-empty array.']);
            return;
        }

        $result = $this->pipelineService->reorderStages(
            (int) Session::tenantId(),
            array_map('intval', $ids),
            Session::userId(),
            $this->clientIp()
        );

        http_response_code($result['success'] ? 200 : 400);
        echo json_encode($result);
    }

    /** POST /routes/deals.php?action=delete-stage (expects id, optional reassign_to_stage_id) */
    public function delete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $stageId = $this->requireIntParam($input['id'] ?? null);
        if ($stageId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid stage id is required.']);
            return;
        }

        $reassignTo = isset($input['reassign_to_stage_id']) ? $this->requireIntParam($input['reassign_to_stage_id']) : null;

        $result = $this->pipelineService->deleteStage(
            $stageId,
            (int) Session::tenantId(),
            $reassignTo,
            Session::userId(),
            $this->clientIp()
        );

        http_response_code($result['success'] ? 200 : ($result['message'] === 'Pipeline stage not found.' ? 404 : 409));
        echo json_encode($result);
    }

    /** GET index.php?route=pipeline */
    public function settingsPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/pipeline/settings.php';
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
        foreach (['stage_name', 'stage_order', 'probability', 'color'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $data[$field] = is_string($value) ? trim($value) : $value;
            }
        }
        foreach (['is_won', 'is_lost'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = filter_var($input[$field], FILTER_VALIDATE_BOOLEAN);
            }
        }
        if (isset($data['stage_order'])) {
            $data['stage_order'] = (int) $data['stage_order'];
        }
        if (isset($data['probability'])) {
            $data['probability'] = (int) $data['probability'];
        }
        return $data;
    }

    private function validate(array $input, bool $partial = false): array
    {
        $errors = [];

        if (!$partial || array_key_exists('stage_name', $input)) {
            $error = Validator::required($input['stage_name'] ?? null, 'Stage name', 2);
            if ($error) {
                $errors['stage_name'] = $error;
            }
        }
        $error = Validator::optionalMaxLength($input['stage_name'] ?? null, 'Stage name', 100);
        if ($error) {
            $errors['stage_name'] = $error;
        }

        if (isset($input['probability']) && $input['probability'] !== '') {
            if (filter_var($input['probability'], FILTER_VALIDATE_INT) === false
                || (int) $input['probability'] < 0 || (int) $input['probability'] > 100) {
                $errors['probability'] = 'Probability must be a whole number between 0 and 100.';
            }
        }

        if (isset($input['color']) && $input['color'] !== '' && !preg_match('/^#[0-9a-fA-F]{3,8}$/', $input['color'])) {
            $errors['color'] = 'Color must be a valid hex value (e.g. #0e7c86).';
        }

        return $errors;
    }
}
