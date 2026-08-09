<?php
/**
 * controllers/EmailLogController.php
 *
 * Sprint 06, Module 1, Part 1 — Outbound Email Logging Foundation.
 *
 * Handles HTTP requests for logging outbound CRM email: authorization
 * (via routes/crm.php and routes/deals.php middleware, same
 * $authGuard every Contact/Deal action already uses — no new RBAC
 * mechanism), CSRF, input validation, and delegating to
 * EmailLogService. Contains no business logic.
 *
 * One controller reused from both routes/crm.php (contact_id) and
 * routes/deals.php (deal_id) — send() accepts either, or both, so
 * there is exactly one HTTP entry point for outbound email instead of
 * a Contact-flavoured and a Deal-flavoured copy of the same logic.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../services/EmailLogService.php';

class EmailLogController
{
    private EmailLogService $emailLogService;

    public function __construct()
    {
        $db = getDbConnection();
        $this->emailLogService = new EmailLogService($db);
    }

    /**
     * POST /routes/crm.php?action=send-email
     * POST /routes/deals.php?action=send-email
     *
     * Body: { contact_id?, deal_id?, receiver, subject, body }
     * At least one of contact_id / deal_id is required; both may be
     * supplied at once (e.g. emailing a deal's primary contact logs
     * the activity on both timelines).
     */
    public function send(): void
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

        $result = $this->emailLogService->sendEmail(
            (int) Session::tenantId(),
            Session::userId(),
            $this->extractFields($input),
            $this->clientIp()
        );

        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    /** GET /routes/crm.php?action=get-contact-emails&id=123 */
    public function forContact(): void
    {
        header('Content-Type: application/json');

        $contactId = $this->requireIntParam($_GET['id'] ?? null);
        if ($contactId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid contact id is required.']);
            return;
        }

        $result = $this->emailLogService->getContactEmails($contactId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** GET /routes/deals.php?action=get-deal-emails&id=123 */
    public function forDeal(): void
    {
        header('Content-Type: application/json');

        $dealId = $this->requireIntParam($_GET['id'] ?? null);
        if ($dealId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid deal id is required.']);
            return;
        }

        $result = $this->emailLogService->getDealEmails($dealId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    private function readJsonOrPostInput(): array
    {
        $raw  = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }

    /** Best-effort client IP for the audit log; never trusted for security decisions. */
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
        return [
            'contact_id' => isset($input['contact_id']) ? $this->requireIntParam($input['contact_id']) : null,
            'deal_id'    => isset($input['deal_id']) ? $this->requireIntParam($input['deal_id']) : null,
            'receiver'   => isset($input['receiver']) ? trim((string) $input['receiver']) : null,
            'subject'    => isset($input['subject']) ? trim((string) $input['subject']) : null,
            'body'       => isset($input['body']) ? trim((string) $input['body']) : null,
        ];
    }

    private function validate(array $input): array
    {
        $errors = [];

        if (empty($input['contact_id']) && empty($input['deal_id'])) {
            $errors['contact_id'] = 'A contact or a deal must be selected.';
        }

        $error = Validator::requiredEmail($input['receiver'] ?? null, 'Receiver email');
        if ($error) {
            $errors['receiver'] = $error;
        }

        $error = Validator::required($input['subject'] ?? null, 'Subject');
        if ($error) {
            $errors['subject'] = $error;
        }

        $error = Validator::optionalMaxLength($input['subject'] ?? null, 'Subject', 200);
        if ($error) {
            $errors['subject'] = $error;
        }

        $error = Validator::required($input['body'] ?? null, 'Email body');
        if ($error) {
            $errors['body'] = $error;
        }

        return $errors;
    }
}
