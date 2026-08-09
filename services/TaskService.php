<?php
/**
 * services/TaskService.php
 *
 * Sprint 06, Module 2, Part 1 — Follow-up Task Management: Task
 * Foundation & CRUD.
 *
 * Business rules for tasks: CRUD, status lifecycle (Open/Completed),
 * and tenant-ownership validation of the assignee and the single
 * linked Contact/Deal/Ticket. Reuses the existing Contact/Deal/
 * Ticket/User models purely for their tenant-scoped
 * findByIdForTenant()-style lookups — no CRM business logic for those
 * modules is touched.
 *
 * Audit logging reuses the existing audit_log table (entity_type=
 * 'task'), the same pattern DealService/ContactService already
 * establish — no new history table.
 *
 * Sprint 06, Module 2, Part 2 — Reminders & Overdue Task System adds
 * isOverdue()/getOverdueSummary() (derived from due_date + status,
 * no persisted overdue flag) and processDueReminders(), which reuses
 * the existing Notification model exactly as ReminderService/
 * TicketService::processAutoCloseForTenant() already do — same lazy-
 * evaluation-on-page-load pattern, plus scripts/run_task_reminders.php
 * for tenants nobody visits. reminder_sent_at on the task row is the
 * dedupe guard, the same role subscription_reminders plays for
 * ReminderService, kept as a column here since a task has at most one
 * reminder rather than a repeating cycle.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Task.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/Deal.php';
require_once __DIR__ . '/../models/Ticket.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../models/Notification.php';

class TaskService
{
    /** Sprint 06, Module 2, Part 1 foundation — Part 2 adds overdue automation, not a new status. */
    public const STATUSES = ['open', 'completed'];
    public const PRIORITIES = ['low', 'medium', 'high'];

    private PDO $db;
    private Task $taskModel;
    private Contact $contactModel;
    private Deal $dealModel;
    private Ticket $ticketModel;
    private User $userModel;
    private AuditLog $auditLog;
    private Notification $notificationModel;

    public function __construct(PDO $db)
    {
        $this->db                = $db;
        $this->taskModel         = new Task($db);
        $this->contactModel      = new Contact($db);
        $this->dealModel         = new Deal($db);
        $this->ticketModel       = new Ticket($db);
        $this->userModel         = new User($db);
        $this->auditLog          = new AuditLog($db);
        $this->notificationModel = new Notification($db);
    }

    public function listTasks(
        int $tenantId,
        int $page,
        int $perPage,
        ?string $search,
        ?string $status,
        ?string $priority,
        ?int $assignedTo
    ): array {
        $page    = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $offset  = ($page - 1) * $perPage;

        $result = $this->taskModel->findByTenantId($tenantId, $perPage, $offset, $search, $status, $priority, $assignedTo);

        return [
            'success'  => true,
            'tasks'    => array_map(fn(array $t) => $this->withOverdueFlag($t), $result['rows']),
            'total'    => $result['total'],
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    public function getTask(int $taskId, int $tenantId): array
    {
        $task = $this->taskModel->findByIdForTenant($taskId, $tenantId);
        if ($task === null) {
            return ['success' => false, 'message' => 'Task not found.'];
        }
        return ['success' => true, 'task' => $this->withOverdueFlag($task)];
    }

    /** Sprint 06, Module 2, Part 2 — annotates a task row with the derived overdue flag for the list/edit UI. */
    private function withOverdueFlag(array $task): array
    {
        $task['is_overdue'] = $this->isOverdue($task);
        return $task;
    }

    /**
     * Sprint 06, Module 2, Part 3 — Team Task View & Final Integration.
     *
     * Tenant-wide task listing for managers/admins (TaskController::team(),
     * gated by RoleMiddleware(['Tenant Admin', 'Manager']) same as the
     * Email Templates module). Reuses Task::findTeamTasksForTenant() and
     * the same withOverdueFlag()/isOverdue() the individual task list
     * already uses — no second overdue definition.
     */
    public function listTeamTasks(
        int $tenantId,
        int $page,
        int $perPage,
        ?string $search,
        ?string $status,
        ?string $priority,
        ?int $assignedTo,
        ?string $dueFilter,
        ?int $contactId,
        ?int $dealId,
        ?int $ticketId
    ): array {
        $page    = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $offset  = ($page - 1) * $perPage;

        $result = $this->taskModel->findTeamTasksForTenant(
            $tenantId,
            $perPage,
            $offset,
            $search,
            $status,
            $priority,
            $assignedTo,
            $dueFilter,
            $contactId,
            $dealId,
            $ticketId,
            date('Y-m-d')
        );

        return [
            'success'  => true,
            'tasks'    => array_map(fn(array $t) => $this->withOverdueFlag($t), $result['rows']),
            'total'    => $result['total'],
            'page'     => $page,
            'per_page' => $perPage,
            'summary'  => $this->getTeamTaskSummary($tenantId),
        ];
    }

    /**
     * Sprint 06, Module 2, Part 3 — total/open/completed/overdue counts
     * for the team view's summary strip. Overdue count is sourced from
     * getOverdueSummary() (Part 2) — the one existing overdue
     * definition — rather than a new count query.
     */
    public function getTeamTaskSummary(int $tenantId): array
    {
        $counts = $this->taskModel->countsForTenant($tenantId);
        $counts['overdue'] = $this->getOverdueSummary($tenantId)['count'];
        return $counts;
    }

    /**
     * @param array $data title, description?, priority?, due_date?,
     *                     assigned_to?, contact_id?, deal_id?, ticket_id?
     */
    public function createTask(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $error = $this->validateRelations($tenantId, $data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $data['status'] = 'open';

        $taskId = $this->taskModel->create($tenantId, $data, $actorId);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Task Created',
            "Task \"{$data['title']}\" created.",
            'task',
            $taskId,
            $ip
        );

        return ['success' => true, 'task' => $this->taskModel->findByIdForTenant($taskId, $tenantId)];
    }

    /** Field edits (title, description, priority, due date, assignee, linked record). Use completeTask()/reopenTask() for status. */
    public function updateTask(int $taskId, int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $existing = $this->taskModel->findByIdForTenant($taskId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Task not found.'];
        }

        // Status changes go through completeTask()/reopenTask() so
        // completed_at stays consistent and gets its own audit event,
        // same split DealService uses (updateDeal() vs moveDeal()).
        unset($data['status'], $data['completed_at']);

        // Sprint 06, Module 2, Part 2 — reminder_sent_at is never
        // client-settable (see TaskController::extractFields(), which
        // never populates it), but changing reminder_at to a new value
        // must re-arm the reminder so it can fire again for the new
        // time rather than staying permanently "already sent".
        if (array_key_exists('reminder_at', $data) && $data['reminder_at'] !== $existing['reminder_at']) {
            $data['reminder_sent_at'] = null;
        }

        $error = $this->validateRelations($tenantId, $data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $updated = $this->taskModel->update($taskId, $tenantId, $data, $actorId);
        if (!$updated) {
            return ['success' => false, 'message' => 'No changes were made.'];
        }

        $this->auditLog->record($tenantId, $actorId, 'Task Updated', "Task \"{$existing['title']}\" updated.", 'task', $taskId, $ip);

        return ['success' => true, 'task' => $this->taskModel->findByIdForTenant($taskId, $tenantId)];
    }

    /** Marks a task Completed. Idempotent — completing an already-completed task is a no-op success, not an error. */
    public function completeTask(int $taskId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $task = $this->taskModel->findByIdForTenant($taskId, $tenantId);
        if ($task === null) {
            return ['success' => false, 'message' => 'Task not found.'];
        }

        if ($task['status'] === 'completed') {
            return ['success' => true, 'task' => $task, 'unchanged' => true];
        }

        $this->taskModel->update($taskId, $tenantId, [
            'status'       => 'completed',
            'completed_at' => date('Y-m-d H:i:s'),
        ], $actorId);

        $this->auditLog->record($tenantId, $actorId, 'Task Completed', "Task \"{$task['title']}\" marked completed.", 'task', $taskId, $ip);

        return ['success' => true, 'task' => $this->taskModel->findByIdForTenant($taskId, $tenantId)];
    }

    /** Reopens a previously-completed task — the counterpart to completeTask(), needed by the Mark Completed toggle in the Part 1 UI. */
    public function reopenTask(int $taskId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $task = $this->taskModel->findByIdForTenant($taskId, $tenantId);
        if ($task === null) {
            return ['success' => false, 'message' => 'Task not found.'];
        }

        if ($task['status'] === 'open') {
            return ['success' => true, 'task' => $task, 'unchanged' => true];
        }

        $this->taskModel->update($taskId, $tenantId, [
            'status'       => 'open',
            'completed_at' => null,
        ], $actorId);

        $this->auditLog->record($tenantId, $actorId, 'Task Reopened', "Task \"{$task['title']}\" reopened.", 'task', $taskId, $ip);

        return ['success' => true, 'task' => $this->taskModel->findByIdForTenant($taskId, $tenantId)];
    }

    public function deleteTask(int $taskId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->taskModel->findByIdForTenant($taskId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Task not found.'];
        }

        $this->taskModel->delete($taskId, $tenantId);

        $this->auditLog->record($tenantId, $actorId, 'Task Deleted', "Task \"{$existing['title']}\" deleted.", 'task', $taskId, $ip);

        return ['success' => true];
    }

    /**
     * Sprint 06, Module 2, Part 2 — a task is overdue when it has a
     * due date, is not completed, and that date is in the past. One
     * definition, reused by getOverdueSummary() and the Task list/edit
     * views (via the `is_overdue` flag getTask()/listTasks() already
     * expose on every row) rather than re-deriving this in multiple
     * places. due_date is a DATE (no time-of-day), so a task is
     * overdue starting the day after it's due, not partway through
     * its due date.
     */
    public function isOverdue(array $task): bool
    {
        if (($task['status'] ?? null) !== 'open' || empty($task['due_date'])) {
            return false;
        }
        return substr((string) $task['due_date'], 0, 10) < date('Y-m-d');
    }

    /** Overdue open tasks for the tenant's dashboard indicator + task list flagging. */
    public function getOverdueSummary(int $tenantId): array
    {
        $tasks = $this->taskModel->findOverdueForTenant($tenantId, date('Y-m-d'));
        return ['count' => count($tasks), 'tasks' => $tasks];
    }

    /**
     * Sends the reminder notification for every open task in this
     * tenant whose reminder_at has arrived and hasn't fired yet, via
     * the existing Notification model (database channel — same one
     * TicketService/ReminderService already write to). Safe to call
     * repeatedly: reminder_sent_at is set right after each task is
     * evaluated, so a reminder is never re-sent. Called lazily from
     * TaskController::index()/DashboardController::show() (same
     * pattern as TicketService::processAutoCloseForTenant()) and from
     * scripts/run_task_reminders.php for tenants nobody visits.
     */
    public function processDueReminders(int $tenantId, ?DateTimeImmutable $now = null): int
    {
        $now = $now ?? new DateTimeImmutable('now');
        $due = $this->taskModel->findDueRemindersForTenant($tenantId, $now->format('Y-m-d H:i:s'));

        $sentCount = 0;
        foreach ($due as $task) {
            $taskId = (int) $task['id'];

            // Notification safety: an unassigned or deactivated assignee
            // means nobody to notify — mark evaluated and move on rather
            // than skipping silently forever or crashing the sweep.
            $assignedTo = $task['assigned_to'] !== null ? (int) $task['assigned_to'] : null;
            $recipient  = $assignedTo !== null ? $this->userModel->findById($tenantId, $assignedTo) : null;

            if ($recipient !== null && ($recipient['status'] ?? 'active') === 'active') {
                $title   = 'Task reminder: ' . $task['title'];
                $message = $task['due_date']
                    ? "\"{$task['title']}\" is due on {$task['due_date']}."
                    : "\"{$task['title']}\" has a reminder due now.";

                $this->notificationModel->create($tenantId, $assignedTo, 'task_reminder', $title, $message);
                $sentCount++;
            }

            $this->taskModel->markReminderSent($taskId, $tenantId, date('Y-m-d H:i:s'));
        }

        return $sentCount;
    }

    /**
     * Confirms assigned_to/contact_id/deal_id/ticket_id (whichever
     * are present) belong to this tenant, and enforces the "linked to
     * Contact OR Deal OR Ticket, never more than one" rule from the
     * Part 1 spec. Mirrors DealService::validateRelations() exactly
     * for the ownership checks.
     */
    private function validateRelations(int $tenantId, array $data): ?string
    {
        $linkedCount = 0;
        foreach (['contact_id', 'deal_id', 'ticket_id'] as $field) {
            if (!empty($data[$field])) {
                $linkedCount++;
            }
        }
        if ($linkedCount > 1) {
            return 'A task can be linked to only one of Contact, Deal, or Ticket.';
        }

        if (!empty($data['assigned_to']) && $this->userModel->findById($tenantId, (int) $data['assigned_to']) === null) {
            return 'Selected assignee not found.';
        }
        if (!empty($data['contact_id']) && $this->contactModel->findByIdForTenant((int) $data['contact_id'], $tenantId) === null) {
            return 'Linked contact not found.';
        }
        if (!empty($data['deal_id']) && $this->dealModel->findByIdForTenant((int) $data['deal_id'], $tenantId) === null) {
            return 'Linked deal not found.';
        }
        if (!empty($data['ticket_id']) && $this->ticketModel->findByIdForTenant((int) $data['ticket_id'], $tenantId) === null) {
            return 'Linked ticket not found.';
        }

        return null;
    }
}
