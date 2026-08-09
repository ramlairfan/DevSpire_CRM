<?php
/**
 * controllers/ActivityController.php
 *
 * Sprint 06, Module 3, Part 2 — Manual Call & Meeting Logging:
 * Activity Creation & Contact Timeline Integration.
 *
 * Handles the one HTTP entry point Part 2 adds: manually logging a
 * Call or Meeting against a Contact. Same thin-controller convention
 * as every other controller in this codebase (ContactController,
 * TaskController, EmailLogController) — CSRF, input shaping, and
 * server-side validation only. All business logic (activity-type
 * validation, notes/outcome limits, tenant-ownership checks on both
 * the Contact and the acting user) stays in the existing
 * services/ActivityService.php from Part 1; nothing here duplicates
 * it.
 *
 * tenant_id and user_id always come from Session::tenantId()/
 * Session::userId() — never from client input — same convention
 * ContactController/TaskController/EmailLogController already follow.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../services/ActivityService.php';

class ActivityController
{
    private ActivityService $activityService;

    public function __construct()
    {
        $db = getDbConnection();
        $this->activityService = new ActivityService($db);
    }

    /**
     * POST /routes/crm.php?action=create-activity
     *
     * Body: { contact_id, activity_type ('call'|'meeting'), notes?, outcome? }
     */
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

        $result = $this->activityService->createActivity(
            (int) Session::tenantId(),
            $this->extractFields($input),
            Session::userId()
        );

        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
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

    /** Only the fields ActivityService/Activity understand; anything else is ignored. */
    private function extractFields(array $input): array
    {
        return [
            'contact_id'    => $this->requireIntParam($input['contact_id'] ?? null),
            'activity_type' => isset($input['activity_type']) ? trim((string) $input['activity_type']) : null,
            'notes'         => isset($input['notes']) ? trim((string) $input['notes']) : null,
            'outcome'       => isset($input['outcome']) ? trim((string) $input['outcome']) : null,
        ];
    }

    /**
     * Controller-layer shape/format checks only (matches the existing
     * split every other controller uses — e.g. ContactController
     * checks first_name is a string of min length, but the *business*
     * rule of "must this field be unique" stays in the service).
     * ActivityService::validate() re-checks activity_type/contact_id/
     * notes/outcome regardless — this is UX-speed feedback, not the
     * source of truth.
     */
    private function validate(array $input): array
    {
        $errors = [];

        if ($this->requireIntParam($input['contact_id'] ?? null) === null) {
            $errors['contact_id'] = 'A valid contact is required.';
        }

        $error = Validator::required(isset($input['activity_type']) ? (string) $input['activity_type'] : null, 'Activity type');
        if ($error) {
            $errors['activity_type'] = $error;
        } else {
            $error = Validator::inEnum((string) $input['activity_type'], 'Activity type', ActivityService::TYPES);
            if ($error) {
                $errors['activity_type'] = $error;
            }
        }

        $error = Validator::optionalMaxLength($input['notes'] ?? null, 'Notes', 5000);
        if ($error) {
            $errors['notes'] = $error;
        }

        $error = Validator::optionalMaxLength($input['outcome'] ?? null, 'Outcome', 100);
        if ($error) {
            $errors['outcome'] = $error;
        }

        return $errors;
    }
}
