<?php
/**
 * controllers/TaskController.php
 *
 * Sprint 06, Module 2, Part 1 — Follow-up Task Management: Task
 * Foundation & CRUD.
 *
 * Handles HTTP requests for tasks: CSRF, input validation, and
 * delegating to TaskService. Contains no business logic — same thin-
 * controller convention as DealController/LeadController.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../services/TaskService.php';

class TaskController
{
    private TaskService $taskService;

    public function __construct()
    {
        $db = getDbConnection();
        $this->taskService = new TaskService($db);
    }

    /** GET /routes/tasks.php?action=list-tasks&page=1&per_page=25&search=&status=&priority=&assigned_to= */
    public function index(): void
    {
        header('Content-Type: application/json');

        // Sprint 06, Module 2, Part 2 — Reminders & Overdue Task System.
        // Lazy evaluation on the task list page load, same pattern as
        // TicketService::processAutoCloseForTenant() in
        // TicketController::index() — also independently runnable from
        // scripts/run_task_reminders.php for tenants that don't log in
        // around a reminder's due time.
        $this->taskService->processDueReminders((int) Session::tenantId());

        $page       = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $perPage    = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT) ?: 25;
        $search     = isset($_GET['search']) ? trim((string) $_GET['search']) : null;
        $status     = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
        $priority   = isset($_GET['priority']) ? trim((string) $_GET['priority']) : null;
        $assignedTo = isset($_GET['assigned_to']) ? $this->requireIntParam($_GET['assigned_to']) : null;

        $result = $this->taskService->listTasks((int) Session::tenantId(), (int) $page, (int) $perPage, $search, $status, $priority, $assignedTo);
        http_response_code(200);
        echo json_encode($result);
    }

    /** GET /routes/tasks.php?action=get-task&id=123 */
    public function show(): void
    {
        header('Content-Type: application/json');

        $taskId = $this->requireIntParam($_GET['id'] ?? null);
        if ($taskId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid task id is required.']);
            return;
        }

        $result = $this->taskService->getTask($taskId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** POST /routes/tasks.php?action=create-task */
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

        $result = $this->taskService->createTask((int) Session::tenantId(), $this->extractFields($input), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 201 : 400);
        echo json_encode($result);
    }

    /** POST /routes/tasks.php?action=update-task (expects id in body) */
    public function update(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $taskId = $this->requireIntParam($input['id'] ?? null);
        if ($taskId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid task id is required.']);
            return;
        }

        $errors = $this->validate($input, partial: true);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->taskService->updateTask($taskId, (int) Session::tenantId(), $this->extractFields($input), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Task not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /** POST /routes/tasks.php?action=complete-task (expects id in body) */
    public function complete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $taskId = $this->requireIntParam($input['id'] ?? null);
        if ($taskId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid task id is required.']);
            return;
        }

        $result = $this->taskService->completeTask($taskId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Task not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /** POST /routes/tasks.php?action=reopen-task (expects id in body) */
    public function reopen(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $taskId = $this->requireIntParam($input['id'] ?? null);
        if ($taskId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid task id is required.']);
            return;
        }

        $result = $this->taskService->reopenTask($taskId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Task not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /** POST /routes/tasks.php?action=delete-task (expects id in body) */
    public function delete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $taskId = $this->requireIntParam($input['id'] ?? null);
        if ($taskId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid task id is required.']);
            return;
        }

        $result = $this->taskService->deleteTask($taskId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Task not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /**
     * GET /routes/tasks.php?action=list-team-tasks&page=1&per_page=25&search=&status=&priority=&assigned_to=&due=&contact_id=&deal_id=&ticket_id=
     *
     * Sprint 06, Module 2, Part 3 — Team Task View & Final Integration.
     * Route-level RoleMiddleware(['Tenant Admin', 'Manager']) (see
     * routes/tasks.php) already blocks regular agents before this runs;
     * tenant scope still comes only from Session::tenantId(), same as
     * every other action here.
     */
    public function team(): void
    {
        header('Content-Type: application/json');

        // Same lazy reminder sweep index() already does, so opening
        // the team view doesn't skip reminders for tenants that only
        // ever visit this page.
        $this->taskService->processDueReminders((int) Session::tenantId());

        $page       = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $perPage    = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT) ?: 25;
        $search     = isset($_GET['search']) ? trim((string) $_GET['search']) : null;
        $status     = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
        $priority   = isset($_GET['priority']) ? trim((string) $_GET['priority']) : null;
        $assignedTo = isset($_GET['assigned_to']) ? $this->requireIntParam($_GET['assigned_to']) : null;
        $dueFilter  = isset($_GET['due']) ? trim((string) $_GET['due']) : null;
        $contactId  = isset($_GET['contact_id']) ? $this->requireIntParam($_GET['contact_id']) : null;
        $dealId     = isset($_GET['deal_id']) ? $this->requireIntParam($_GET['deal_id']) : null;
        $ticketId   = isset($_GET['ticket_id']) ? $this->requireIntParam($_GET['ticket_id']) : null;

        if ($status !== null && $status !== '' && !in_array($status, TaskService::STATUSES, true)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Invalid status filter.']);
            return;
        }
        if ($priority !== null && $priority !== '' && !in_array($priority, TaskService::PRIORITIES, true)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Invalid priority filter.']);
            return;
        }
        if ($dueFilter !== null && $dueFilter !== '' && !in_array($dueFilter, ['today', 'upcoming', 'overdue'], true)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Invalid due date filter.']);
            return;
        }

        $result = $this->taskService->listTeamTasks(
            (int) Session::tenantId(),
            (int) $page,
            (int) $perPage,
            $search,
            $status,
            $priority,
            $assignedTo,
            ($dueFilter === '' ? null : $dueFilter),
            $contactId,
            $dealId,
            $ticketId
        );
        http_response_code(200);
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // Page renderers
    // -----------------------------------------------------------------

    /** GET index.php?route=tasks/team — Sprint 06, Module 2, Part 3 (Tenant Admin/Manager only, see index.php's RoleMiddleware guard). */
    public function teamPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/tasks/team.php';
    }

    /** GET index.php?route=tasks */
    public function listPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/tasks/list.php';
    }

    /** GET index.php?route=tasks/create */
    public function createPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/tasks/create.php';
    }

    /** GET index.php?route=tasks/edit&id=123 */
    public function editPage(): void
    {
        $taskId = $this->requireIntParam($_GET['id'] ?? null);
        if ($taskId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/tasks/not_found.php';
            return;
        }

        $result = $this->taskService->getTask($taskId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/tasks/not_found.php';
            return;
        }

        $task      = $result['task'];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/tasks/edit.php';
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

        foreach (['title', 'description', 'priority', 'due_date', 'reminder_at'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $data[$field] = is_string($value) ? trim($value) : $value;
                if ($data[$field] === '') {
                    $data[$field] = null;
                }
            }
        }

        // Normalize the <input type="datetime-local"> 'YYYY-MM-DDTHH:MM'
        // value into MySQL DATETIME format for storage — same spot
        // due_date's already-compatible 'YYYY-MM-DD' needs no conversion.
        if (!empty($data['reminder_at'])) {
            $reminder = DateTime::createFromFormat('Y-m-d\TH:i', $data['reminder_at'])
                ?: DateTime::createFromFormat('Y-m-d H:i:s', $data['reminder_at']);
            if ($reminder) {
                $data['reminder_at'] = $reminder->format('Y-m-d H:i:s');
            }
        }

        foreach (['assigned_to', 'contact_id', 'deal_id', 'ticket_id'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $input[$field] === null || $input[$field] === '' ? null : (int) $input[$field];
            }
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

        if (isset($input['priority']) && $input['priority'] !== '') {
            $error = Validator::inEnum($input['priority'], 'Priority', TaskService::PRIORITIES);
            if ($error) {
                $errors['priority'] = $error;
            }
        }

        if (isset($input['status']) && $input['status'] !== '') {
            $error = Validator::inEnum($input['status'], 'Status', TaskService::STATUSES);
            if ($error) {
                $errors['status'] = $error;
            }
        }

        if (isset($input['due_date']) && $input['due_date'] !== '') {
            $date = DateTime::createFromFormat('Y-m-d', $input['due_date']);
            if (!$date || $date->format('Y-m-d') !== $input['due_date']) {
                $errors['due_date'] = 'Due date must be a valid date (YYYY-MM-DD).';
            }
        }

        // Sprint 06, Module 2, Part 2 — reminder_at is optional; when
        // present it must be a valid datetime-local value. Accepts the
        // 'YYYY-MM-DDTHH:MM' format the <input type="datetime-local">
        // field submits (same style due_date's <input type="date">
        // submits 'YYYY-MM-DD').
        if (isset($input['reminder_at']) && $input['reminder_at'] !== '') {
            $reminder = DateTime::createFromFormat('Y-m-d\TH:i', $input['reminder_at'])
                ?: DateTime::createFromFormat('Y-m-d H:i:s', $input['reminder_at']);
            if (!$reminder) {
                $errors['reminder_at'] = 'Reminder must be a valid date and time.';
            }
        }

        foreach (['assigned_to', 'contact_id', 'deal_id', 'ticket_id'] as $field) {
            if (isset($input[$field]) && $input[$field] !== '' && $input[$field] !== null
                && filter_var($input[$field], FILTER_VALIDATE_INT) === false) {
                $errors[$field] = ucfirst(str_replace('_', ' ', $field)) . ' must be a valid integer.';
            }
        }

        // Part 1 spec: a task links to at most one of Contact/Deal/Ticket.
        $linked = 0;
        foreach (['contact_id', 'deal_id', 'ticket_id'] as $field) {
            if (!empty($input[$field])) {
                $linked++;
            }
        }
        if ($linked > 1) {
            $errors['contact_id'] = 'A task can be linked to only one of Contact, Deal, or Ticket.';
        }

        return $errors;
    }
}
