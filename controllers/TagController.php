<?php
/**
 * controllers/TagController.php
 *
 * Sprint 03, Module 1 (CRM-2.4) Part 1 — Contact Tagging &
 * Segmentation, Tag Foundation & Database.
 *
 * Handles HTTP requests for Tags and the Contact<->Tag relationship:
 * authorization (via routes/crm.php middleware), CSRF, input
 * validation, and delegating to TagService. Contains no business
 * logic — same "controller stays thin" convention as
 * controllers/ContactController.php.
 *
 * Backend/data-layer endpoints only for Part 1 — no tagging UI or
 * segmentation views are wired up here (Part 2/Part 3).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../services/TagService.php';

class TagController
{
    private TagService $tagService;

    public function __construct()
    {
        $db = getDbConnection();
        $this->tagService = new TagService($db);
    }

    /** GET /routes/crm.php?action=list-tags */
    public function index(): void
    {
        header('Content-Type: application/json');

        $result = $this->tagService->listTags((int) Session::tenantId());
        http_response_code(200);
        echo json_encode($result);
    }

    /** POST /routes/crm.php?action=create-tag */
    public function create(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $error = Validator::required($input['name'] ?? null, 'Tag name', 1);
        if ($error) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => ['name' => $error]]);
            return;
        }

        $error = Validator::optionalMaxLength($input['name'] ?? null, 'Tag name', 50);
        if ($error) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => ['name' => $error]]);
            return;
        }

        $result = $this->tagService->createTag(
            (int) Session::tenantId(),
            (string) $input['name'],
            Session::userId(),
            $this->clientIp()
        );

        http_response_code($result['success'] ? 201 : 400);
        echo json_encode($result);
    }

    /** POST /routes/crm.php?action=delete-tag (expects id in body) */
    public function delete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $tagId = $this->requireIntParam($input['id'] ?? null);
        if ($tagId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid tag id is required.']);
            return;
        }

        $result = $this->tagService->deleteTag($tagId, (int) Session::tenantId(), Session::userId(), $this->clientIp());

        http_response_code($result['success'] ? 200 : ($result['message'] === 'Tag not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /** GET /routes/crm.php?action=get-contact-tags&contact_id=123 */
    public function contactTags(): void
    {
        header('Content-Type: application/json');

        $contactId = $this->requireIntParam($_GET['contact_id'] ?? null);
        if ($contactId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid contact id is required.']);
            return;
        }

        $result = $this->tagService->getContactTags($contactId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** POST /routes/crm.php?action=assign-tag (expects contact_id, tag_id in body) */
    public function assign(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $contactId = $this->requireIntParam($input['contact_id'] ?? null);
        $tagId     = $this->requireIntParam($input['tag_id'] ?? null);
        if ($contactId === null || $tagId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid contact id and tag id are required.']);
            return;
        }

        $result = $this->tagService->assignTag($contactId, $tagId, (int) Session::tenantId(), Session::userId(), $this->clientIp());

        http_response_code($result['success'] ? 200 : $this->resolveRelationshipStatus($result));
        echo json_encode($result);
    }

    /** POST /routes/crm.php?action=remove-tag (expects contact_id, tag_id in body) */
    public function remove(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $contactId = $this->requireIntParam($input['contact_id'] ?? null);
        $tagId     = $this->requireIntParam($input['tag_id'] ?? null);
        if ($contactId === null || $tagId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid contact id and tag id are required.']);
            return;
        }

        $result = $this->tagService->removeTag($contactId, $tagId, (int) Session::tenantId(), Session::userId(), $this->clientIp());

        http_response_code($result['success'] ? 200 : $this->resolveRelationshipStatus($result));
        echo json_encode($result);
    }

    private function resolveRelationshipStatus(array $result): int
    {
        return in_array($result['message'], ['Contact not found.', 'Tag not found.'], true) ? 404 : 400;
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
}
