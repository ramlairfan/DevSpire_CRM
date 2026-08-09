<?php
/**
 * tests/task_management_test.php
 *
 * Sprint 06, Module 2, Part 1 verification tests: create/update/
 * delete/complete/reopen, assignment, due date, priority, Contact/
 * Deal/Ticket linking (including mutual exclusivity and unlinked
 * tasks), validation, tenant isolation, and tenant-scoped listing.
 *
 * Part 2 (Reminders & Overdue Task System) verification is appended
 * at the end of this same file per the "reuse and extend the
 * existing test style" rule — reminder creation/edit/removal,
 * duplicate-reminder protection, unassigned/deactivated-assignee
 * safety, overdue detection excluding completed tasks, and
 * cross-tenant reminder isolation.
 *
 * No framework/Composer dependency (same pattern as
 * tests/outbound_email_logging_test.php) — run directly:
 * php tests/task_management_test.php
 *
 * Uses an in-memory SQLite database with a minimal mirror of the
 * relevant tables so this runs standalone without a MySQL server.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Task.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/Deal.php';
require_once __DIR__ . '/../models/Ticket.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../models/Notification.php';
require_once __DIR__ . '/../services/TaskService.php';

$failures = 0;
function check(string $desc, bool $condition): void
{
    global $failures;
    echo ($condition ? "PASS" : "FAIL") . " - {$desc}\n";
    if (!$condition) {
        $failures++;
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, workspace_name TEXT)');
$pdo->exec('CREATE TABLE users (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, email TEXT, password TEXT, status TEXT DEFAULT "active",
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE contacts (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, account_id INTEGER, first_name TEXT, last_name TEXT,
    email TEXT, phone TEXT, mobile TEXT, job_title TEXT, notes TEXT,
    status TEXT DEFAULT "active", created_by INTEGER, updated_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY, tenant_id INTEGER, company_name TEXT)');
$pdo->exec('CREATE TABLE pipeline_stages (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, stage_name TEXT, is_won INTEGER DEFAULT 0, is_lost INTEGER DEFAULT 0
)');
$pdo->exec('CREATE TABLE deals (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, title TEXT, account_id INTEGER, contact_id INTEGER,
    stage_id INTEGER, value REAL DEFAULT 0, currency TEXT DEFAULT "USD", expected_close_date TEXT,
    owner_id INTEGER, status TEXT DEFAULT "open", lost_reason TEXT, notes TEXT,
    created_by INTEGER, updated_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE ticket_categories (id INTEGER PRIMARY KEY, tenant_id INTEGER, category_name TEXT, color TEXT)');
$pdo->exec('CREATE TABLE tickets (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, subject TEXT, description TEXT,
    status TEXT DEFAULT "open", priority TEXT DEFAULT "medium", category_id INTEGER, source TEXT DEFAULT "manual",
    requester_name TEXT, requester_email TEXT, account_id INTEGER, contact_id INTEGER, assigned_to INTEGER,
    routed_by_rule_id INTEGER, created_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE tasks (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, title TEXT, description TEXT,
    status TEXT DEFAULT "open", priority TEXT DEFAULT "medium", due_date TEXT,
    reminder_at TEXT, reminder_sent_at TEXT,
    assigned_to INTEGER, contact_id INTEGER, deal_id INTEGER, ticket_id INTEGER,
    completed_at TEXT, created_by INTEGER, updated_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE audit_log (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, action TEXT,
    entity_type TEXT, entity_id INTEGER, description TEXT, ip_address TEXT, metadata TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE notifications (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, type TEXT,
    title TEXT, message TEXT, is_read INTEGER DEFAULT 0,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');

// --- Fixtures: two tenants, each with a user/contact/deal/ticket ------
$pdo->exec("INSERT INTO tenants (id, workspace_name) VALUES (1, 'Tenant One')");
$pdo->exec("INSERT INTO tenants (id, workspace_name) VALUES (2, 'Tenant Two')");

$pdo->exec("INSERT INTO users (id, tenant_id, name, email, password, status) VALUES (10, 1, 'Alice Agent', 'alice@t1.test', 'x', 'active')");
$pdo->exec("INSERT INTO users (id, tenant_id, name, email, password, status) VALUES (20, 2, 'Bob Agent', 'bob@t2.test', 'x', 'active')");

$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name, email) VALUES (1, 1, 'Ada', 'Lovelace', 'ada@example.com')");
$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name, email) VALUES (2, 2, 'Grace', 'Hopper', 'grace@example.com')");

$pdo->exec("INSERT INTO pipeline_stages (id, tenant_id, stage_name) VALUES (1, 1, 'Negotiation')");
$pdo->exec("INSERT INTO deals (id, tenant_id, title, stage_id) VALUES (1, 1, 'Acme Renewal', 1)");
$pdo->exec("INSERT INTO pipeline_stages (id, tenant_id, stage_name) VALUES (2, 2, 'Negotiation')");
$pdo->exec("INSERT INTO deals (id, tenant_id, title, stage_id) VALUES (2, 2, 'Globex Deal', 2)");

$pdo->exec("INSERT INTO tickets (id, tenant_id, subject) VALUES (1, 1, 'Login issue')");
$pdo->exec("INSERT INTO tickets (id, tenant_id, subject) VALUES (2, 2, 'Billing question')");

$taskService = new TaskService($pdo);
$taskModel   = new Task($pdo);
$auditLog    = new AuditLog($pdo);

// =========================================================
// 1. Create — unlinked, with priority + due date
// =========================================================
$created = $taskService->createTask(1, [
    'title'    => 'Follow up with Ada',
    'priority' => 'high',
    'due_date' => '2026-09-01',
], 10, '127.0.0.1');

check('createTask succeeds for a valid unlinked task', $created['success'] === true);
check('created task defaults to status open', ($created['task']['status'] ?? null) === 'open');
check('created task keeps the given priority', ($created['task']['priority'] ?? null) === 'high');
check('created task keeps the given due date', ($created['task']['due_date'] ?? null) === '2026-09-01');
check('created task is tenant-scoped', (int) ($created['task']['tenant_id'] ?? 0) === 1);

$createdEvents = array_filter($auditLog->findByTenantId(1), fn($e) => $e['action'] === 'Task Created');
check('createTask writes a "Task Created" audit_log event', count($createdEvents) === 1);

$taskId = (int) $created['task']['id'];

// =========================================================
// 2. Create — with assignment, and each link type individually
// =========================================================
$assigned = $taskService->createTask(1, ['title' => 'Call Ada', 'assigned_to' => 10], 10, null);
check('createTask succeeds with a valid same-tenant assignee', $assigned['success'] === true);
check('assigned task records assigned_to', (int) ($assigned['task']['assigned_to'] ?? 0) === 10);

$linkedContact = $taskService->createTask(1, ['title' => 'Prep for call', 'contact_id' => 1], 10, null);
check('createTask succeeds when linked to a same-tenant contact', $linkedContact['success'] === true);
check('linked task records contact_id', (int) ($linkedContact['task']['contact_id'] ?? 0) === 1);

$linkedDeal = $taskService->createTask(1, ['title' => 'Send contract', 'deal_id' => 1], 10, null);
check('createTask succeeds when linked to a same-tenant deal', $linkedDeal['success'] === true);
check('linked task records deal_id', (int) ($linkedDeal['task']['deal_id'] ?? 0) === 1);

$linkedTicket = $taskService->createTask(1, ['title' => 'Resolve login issue', 'ticket_id' => 1], 10, null);
check('createTask succeeds when linked to a same-tenant ticket', $linkedTicket['success'] === true);
check('linked task records ticket_id', (int) ($linkedTicket['task']['ticket_id'] ?? 0) === 1);

// =========================================================
// 3. Validation: mutually exclusive links, invalid relations
// =========================================================
$multiLink = $taskService->createTask(1, ['title' => 'Bad link', 'contact_id' => 1, 'deal_id' => 1], 10, null);
check('createTask rejects a task linked to more than one of Contact/Deal/Ticket', $multiLink['success'] === false);

$badAssignee = $taskService->createTask(1, ['title' => 'Bad assignee', 'assigned_to' => 999], 10, null);
check('createTask rejects a non-existent assignee', $badAssignee['success'] === false);

$badContact = $taskService->createTask(1, ['title' => 'Bad contact', 'contact_id' => 999], 10, null);
check('createTask rejects a non-existent contact', $badContact['success'] === false);

$badDeal = $taskService->createTask(1, ['title' => 'Bad deal', 'deal_id' => 999], 10, null);
check('createTask rejects a non-existent deal', $badDeal['success'] === false);

$badTicket = $taskService->createTask(1, ['title' => 'Bad ticket', 'ticket_id' => 999], 10, null);
check('createTask rejects a non-existent ticket', $badTicket['success'] === false);

// --- Cross-tenant relation rejection (tenant 1 task, tenant 2 records) --
$crossAssignee = $taskService->createTask(1, ['title' => 'Cross tenant assignee', 'assigned_to' => 20], 10, null);
check('createTask rejects an assignee belonging to a different tenant', $crossAssignee['success'] === false);

$crossContact = $taskService->createTask(1, ['title' => 'Cross tenant contact', 'contact_id' => 2], 10, null);
check('createTask rejects a contact belonging to a different tenant', $crossContact['success'] === false);

$crossDeal = $taskService->createTask(1, ['title' => 'Cross tenant deal', 'deal_id' => 2], 10, null);
check('createTask rejects a deal belonging to a different tenant', $crossDeal['success'] === false);

$crossTicket = $taskService->createTask(1, ['title' => 'Cross tenant ticket', 'ticket_id' => 2], 10, null);
check('createTask rejects a ticket belonging to a different tenant', $crossTicket['success'] === false);

// =========================================================
// 4. Update
// =========================================================
$updated = $taskService->updateTask($taskId, 1, ['title' => 'Follow up with Ada Lovelace', 'priority' => 'low'], 10, null);
check('updateTask succeeds for an existing task in the same tenant', $updated['success'] === true);
check('updateTask persists the new title', ($updated['task']['title'] ?? null) === 'Follow up with Ada Lovelace');
check('updateTask persists the new priority', ($updated['task']['priority'] ?? null) === 'low');

$updatedEvents = array_filter($auditLog->findByEntity(1, 'task', $taskId), fn($e) => $e['action'] === 'Task Updated');
check('updateTask writes a "Task Updated" audit_log event', count($updatedEvents) === 1);

// updateTask ignores status/completed_at — completeTask()/reopenTask() own that.
$statusIgnored = $taskService->updateTask($taskId, 1, ['status' => 'completed'], 10, null);
check('updateTask does not change status directly (use completeTask instead)', $statusIgnored['success'] === false);
$afterStatusIgnored = $taskModel->findByIdForTenant($taskId, 1);
check('the task is still open after a no-op updateTask status attempt', $afterStatusIgnored['status'] === 'open');

// =========================================================
// 5. Complete / Reopen
// =========================================================
$completed = $taskService->completeTask($taskId, 1, 10, '127.0.0.1');
check('completeTask succeeds', $completed['success'] === true);
check('completeTask sets status to completed', ($completed['task']['status'] ?? null) === 'completed');
check('completeTask sets completed_at', !empty($completed['task']['completed_at']));

$completedEvents = array_filter($auditLog->findByEntity(1, 'task', $taskId), fn($e) => $e['action'] === 'Task Completed');
check('completeTask writes a "Task Completed" audit_log event', count($completedEvents) === 1);

$completedAgain = $taskService->completeTask($taskId, 1, 10, null);
check('completing an already-completed task is a no-op success', $completedAgain['success'] === true && ($completedAgain['unchanged'] ?? false) === true);

$reopened = $taskService->reopenTask($taskId, 1, 10, '127.0.0.1');
check('reopenTask succeeds', $reopened['success'] === true);
check('reopenTask sets status back to open', ($reopened['task']['status'] ?? null) === 'open');
check('reopenTask clears completed_at', empty($reopened['task']['completed_at']));

// =========================================================
// 6. Delete
// =========================================================
$toDelete = $taskService->createTask(1, ['title' => 'Disposable task'], 10, null);
$deleteResult = $taskService->deleteTask((int) $toDelete['task']['id'], 1, 10, '127.0.0.1');
check('deleteTask succeeds for an existing task in the same tenant', $deleteResult['success'] === true);
check('deleted task can no longer be fetched', $taskModel->findByIdForTenant((int) $toDelete['task']['id'], 1) === null);

// =========================================================
// 7. Not-found handling
// =========================================================
check('getTask fails gracefully for a non-existent id', $taskService->getTask(999999, 1)['success'] === false);
check('updateTask fails gracefully for a non-existent id', $taskService->updateTask(999999, 1, ['title' => 'x'], 10, null)['success'] === false);
check('completeTask fails gracefully for a non-existent id', $taskService->completeTask(999999, 1, 10, null)['success'] === false);
check('deleteTask fails gracefully for a non-existent id', $taskService->deleteTask(999999, 1, 10, null)['success'] === false);

// =========================================================
// 8. Tenant isolation
// =========================================================
check('a task from tenant 1 cannot be read via tenant 2', $taskService->getTask($taskId, 2)['success'] === false);
check('a task from tenant 1 cannot be updated via tenant 2', $taskService->updateTask($taskId, 2, ['title' => 'Hijacked'], 20, null)['success'] === false);
check('a task from tenant 1 cannot be completed via tenant 2', $taskService->completeTask($taskId, 2, 20, null)['success'] === false);
check('a task from tenant 1 cannot be deleted via tenant 2', $taskService->deleteTask($taskId, 2, 20, null)['success'] === false);
check('the tenant-1 task still exists after the failed cross-tenant delete attempt', $taskModel->findByIdForTenant($taskId, 1) !== null);

// =========================================================
// 9. Tenant-scoped listing
// =========================================================
$taskService->createTask(2, ['title' => 'Tenant 2 only task'], 20, null);

$tenant1List = $taskService->listTasks(1, 1, 25, null, null, null, null);
$tenant2List = $taskService->listTasks(2, 1, 25, null, null, null, null);

check('tenant 1 listing only returns tenant 1 tasks', $tenant1List['total'] > 0 && count(array_filter($tenant1List['tasks'], fn($t) => (int) $t['tenant_id'] !== 1)) === 0);
check('tenant 2 listing only returns tenant 2 tasks', $tenant2List['total'] === 1 && (int) $tenant2List['tasks'][0]['tenant_id'] === 2);

$statusFiltered = $taskService->listTasks(1, 1, 25, null, 'open', null, null);
check('status filter excludes the completed task', count(array_filter($statusFiltered['tasks'], fn($t) => $t['status'] !== 'open')) === 0);

$taskService->createTask(1, ['title' => 'Escalate outage', 'priority' => 'high'], 10, null);
$priorityFiltered = $taskService->listTasks(1, 1, 25, null, null, 'high', null);
check('priority filter only returns high-priority tasks', count($priorityFiltered['tasks']) > 0 && count(array_filter($priorityFiltered['tasks'], fn($t) => $t['priority'] !== 'high')) === 0);

$assigneeFiltered = $taskService->listTasks(1, 1, 25, null, null, null, 10);
check('assignee filter only returns tasks assigned to that user', count($assigneeFiltered['tasks']) > 0 && count(array_filter($assigneeFiltered['tasks'], fn($t) => (int) $t['assigned_to'] !== 10)) === 0);

// =========================================================
// 10. Part 2 — Reminders & Overdue Task System
// =========================================================
$notificationModel = new Notification($pdo);

// --- Create/edit/remove reminder --------------------------------
$noReminder = $taskService->createTask(1, ['title' => 'Task without a reminder', 'assigned_to' => 10], 10, null);
check('a task can be created without a reminder', $noReminder['success'] === true && ($noReminder['task']['reminder_at'] ?? null) === null);

$pastReminder = date('Y-m-d H:i:s', strtotime('-1 hour'));
$withReminder = $taskService->createTask(1, ['title' => 'Call the client back', 'assigned_to' => 10, 'reminder_at' => $pastReminder], 10, null);
check('a task can be created with a reminder', $withReminder['success'] === true && ($withReminder['task']['reminder_at'] ?? null) === $pastReminder);
$reminderTaskId = (int) $withReminder['task']['id'];

$newReminderTime = date('Y-m-d H:i:s', strtotime('-30 minutes'));
$editedReminder = $taskService->updateTask($reminderTaskId, 1, ['reminder_at' => $newReminderTime], 10, null);
check('a task\'s reminder can be edited', $editedReminder['success'] === true && $editedReminder['task']['reminder_at'] === $newReminderTime);

$removedReminder = $taskService->updateTask($reminderTaskId, 1, ['reminder_at' => null], 10, null);
check('a task\'s reminder can be removed', $removedReminder['success'] === true && $removedReminder['task']['reminder_at'] === null);

// --- Reminder notification: sent once, to the correct assignee --
$dueNow = date('Y-m-d H:i:s', strtotime('-5 minutes'));
$taskService->updateTask($reminderTaskId, 1, ['reminder_at' => $dueNow], 10, null);

$firstSweep = $taskService->processDueReminders(1);
check('processDueReminders sends exactly one reminder for the one due task', $firstSweep === 1);

$sentNotifications = array_filter($notificationModel->findByTenantId(1, 100), fn($n) => $n['type'] === 'task_reminder');
check('the reminder notification reaches the task\'s assigned user', count($sentNotifications) === 1 && (int) array_values($sentNotifications)[0]['user_id'] === 10);

$secondSweep = $taskService->processDueReminders(1);
check('running the reminder sweep again does not send a duplicate notification', $secondSweep === 0);
$sentNotificationsAfterRerun = array_filter($notificationModel->findByTenantId(1, 100), fn($n) => $n['type'] === 'task_reminder');
check('still exactly one reminder notification exists after re-running the sweep', count($sentNotificationsAfterRerun) === 1);

// --- Notification safety: unassigned / deactivated assignee ------
$unassignedReminder = $taskService->createTask(1, ['title' => 'Unassigned reminder task', 'reminder_at' => $dueNow], 10, null);
$unassignedSweep = $taskService->processDueReminders(1);
check('an unassigned task\'s reminder is skipped safely (no notification, no crash)', $unassignedSweep === 0);

$pdo->exec("INSERT INTO users (id, tenant_id, name, email, password, status) VALUES (11, 1, 'Deactivated Dan', 'dan@t1.test', 'x', 'inactive')");
$deactivatedAssigneeTask = $taskService->createTask(1, ['title' => 'Reminder for a deactivated user', 'assigned_to' => 11, 'reminder_at' => $dueNow], 10, null);
$deactivatedSweep = $taskService->processDueReminders(1);
check('a deactivated assignee\'s reminder is skipped safely (no notification, no crash)', $deactivatedSweep === 0);

// --- Overdue detection --------------------------------------------
$yesterday = date('Y-m-d', strtotime('-1 day'));
$tomorrow  = date('Y-m-d', strtotime('+1 day'));

$overdueTask = $taskService->createTask(1, ['title' => 'Was due yesterday', 'assigned_to' => 10, 'due_date' => $yesterday], 10, null);
check('a task past its due date and still open is overdue', $taskService->isOverdue($overdueTask['task']) === true);

$futureTask = $taskService->createTask(1, ['title' => 'Due tomorrow', 'assigned_to' => 10, 'due_date' => $tomorrow], 10, null);
check('a task due in the future is not overdue', $taskService->isOverdue($futureTask['task']) === false);

$overdueButCompletedId = (int) $overdueTask['task']['id'];
$taskService->completeTask($overdueButCompletedId, 1, 10, null);
$completedOverdueTask = $taskService->getTask($overdueButCompletedId, 1)['task'];
check('a completed task is never shown as overdue even if its due date has passed', $taskService->isOverdue($completedOverdueTask) === false);

$overdueSummary = $taskService->getOverdueSummary(1);
check('getOverdueSummary excludes the now-completed task', count(array_filter($overdueSummary['tasks'], fn($t) => (int) $t['id'] === $overdueButCompletedId)) === 0);
check('getOverdueSummary count matches its task list', $overdueSummary['count'] === count($overdueSummary['tasks']));

// --- Cross-tenant reminder protection -----------------------------
$tenant2ReminderTask = $taskService->createTask(2, ['title' => 'Tenant 2 reminder', 'assigned_to' => 20, 'reminder_at' => $dueNow], 20, null);
check('cross-tenant reminder setup succeeded for the isolation check below', $tenant2ReminderTask['success'] === true);

$tenant1NotificationsBefore = count($notificationModel->findByTenantId(1, 100));
$tenant2Sweep = $taskService->processDueReminders(2);
$tenant1NotificationsAfter = count($notificationModel->findByTenantId(1, 100));
check('processing tenant 2\'s reminders sends a notification scoped to tenant 2', $tenant2Sweep === 1);
check('processing tenant 2\'s reminders never creates a notification visible to tenant 1', $tenant1NotificationsBefore === $tenant1NotificationsAfter);

$tenant2Notifications = array_filter($notificationModel->findByTenantId(2, 100), fn($n) => $n['type'] === 'task_reminder');
check('the tenant 2 reminder notification is scoped to tenant 2', count($tenant2Notifications) === 1 && (int) array_values($tenant2Notifications)[0]['tenant_id'] === 2);

// --- Existing Part 1 CRUD still works after Part 2 changes --------
$part1StillWorks = $taskService->createTask(1, ['title' => 'Plain Part 1 task, no reminder'], 10, null);
check('Part 1 task creation still works unaffected by the reminder/overdue additions', $part1StillWorks['success'] === true);

// =====================================================================
// Sprint 06, Module 2, Part 3 — Team Task View & Final Integration
// listTeamTasks()/getTeamTaskSummary() verification, appended per the
// "reuse and extend the existing test style" rule (same as Part 2
// above). RBAC/RoleMiddleware itself is enforced at the routes/tasks.php
// + index.php layer (RoleMiddleware::handle(['Tenant Admin','Manager'])),
// not in TaskService, so it isn't re-tested here — this file only
// exercises the service/model layer, same scope as the rest of it.
// =====================================================================

$pdo->exec("INSERT INTO users (id, tenant_id, name, email, password, status) VALUES (12, 1, 'Second Agent', 'second@t1.test', 'x', 'active')");

$teamOverdue = $taskService->createTask(1, ['title' => 'Team view: overdue', 'assigned_to' => 10, 'due_date' => $yesterday], 10, null);
$teamToday   = $taskService->createTask(1, ['title' => 'Team view: due today', 'assigned_to' => 12, 'due_date' => date('Y-m-d')], 10, null);
$teamUpcoming = $taskService->createTask(1, ['title' => 'Team view: upcoming', 'assigned_to' => 12, 'due_date' => $tomorrow, 'priority' => 'high'], 10, null);
$teamOther2   = $taskService->createTask(2, ['title' => 'Tenant 2 team task', 'assigned_to' => 20, 'due_date' => $yesterday], 20, null);

// --- Tenant isolation ------------------------------------------------
$team1 = $taskService->listTeamTasks(1, 1, 100, null, null, null, null, null, null, null, null);
$team2 = $taskService->listTeamTasks(2, 1, 100, null, null, null, null, null, null, null, null);
check('team view for tenant 1 never includes a tenant 2 task', count(array_filter($team1['tasks'], fn($t) => (int) $t['id'] === (int) $teamOther2['task']['id'])) === 0);
check('team view for tenant 2 only contains tenant 2 tasks', count(array_filter($team2['tasks'], fn($t) => (int) $t['tenant_id'] !== 2)) === 0);

// --- Filters -----------------------------------------------------------
$byAgent = $taskService->listTeamTasks(1, 1, 100, null, null, null, 12, null, null, null, null);
check('team view agent filter only returns that agent\'s tasks', count(array_filter($byAgent['tasks'], fn($t) => (int) $t['assigned_to'] !== 12)) === 0);

$byPriority = $taskService->listTeamTasks(1, 1, 100, null, null, 'high', null, null, null, null, null);
check('team view priority filter only returns high-priority tasks', count(array_filter($byPriority['tasks'], fn($t) => $t['priority'] !== 'high')) === 0);

$byDueOverdue = $taskService->listTeamTasks(1, 1, 100, null, null, null, null, 'overdue', null, null, null);
check('team view overdue due-filter only returns overdue tasks', count(array_filter($byDueOverdue['tasks'], fn($t) => !$taskService->isOverdue($t))) === 0);
check('team view overdue due-filter includes the known overdue task', count(array_filter($byDueOverdue['tasks'], fn($t) => (int) $t['id'] === (int) $teamOverdue['task']['id'])) === 1);

$byDueToday = $taskService->listTeamTasks(1, 1, 100, null, null, null, null, 'today', null, null, null);
check('team view "today" due-filter only returns tasks due today', count(array_filter($byDueToday['tasks'], fn($t) => $t['due_date'] !== date('Y-m-d'))) === 0);

$byDueUpcoming = $taskService->listTeamTasks(1, 1, 100, null, null, null, null, 'upcoming', null, null, null);
check('team view "upcoming" due-filter excludes the overdue task', count(array_filter($byDueUpcoming['tasks'], fn($t) => (int) $t['id'] === (int) $teamOverdue['task']['id'])) === 0);

// --- Sorting: overdue first, then nearest due date ---------------------
$sorted = $taskService->listTeamTasks(1, 1, 100, null, 'open', null, null, null, null, null, null)['tasks'];
$firstOverdueIndex = null;
foreach ($sorted as $index => $t) {
    if ($taskService->isOverdue($t)) { $firstOverdueIndex = $index; break; }
}
$firstNonOverdueIndex = null;
foreach ($sorted as $index => $t) {
    if (!$taskService->isOverdue($t)) { $firstNonOverdueIndex = $index; break; }
}
check('team view sorting puts an overdue task before a non-overdue task', $firstOverdueIndex !== null && $firstNonOverdueIndex !== null && $firstOverdueIndex < $firstNonOverdueIndex);

// --- Summary counts reuse Part 2's overdue logic ------------------------
$summary = $taskService->getTeamTaskSummary(1);
$directOverdueCount = $taskService->getOverdueSummary(1)['count'];
check('team task summary overdue count matches getOverdueSummary() exactly (no duplicate overdue logic)', $summary['overdue'] === $directOverdueCount);
check('team task summary total/open/completed are non-negative integers that sum sanely', $summary['total'] >= $summary['open'] + $summary['completed'] - 0 && $summary['open'] + $summary['completed'] <= $summary['total']);

$summary2 = $taskService->getTeamTaskSummary(2);
check('tenant 2 team summary counts only tenant 2 tasks (isolated from tenant 1\'s much larger total)', $summary2['total'] < $summary['total']);

// --- Search --------------------------------------------------------------
$searchResult = $taskService->listTeamTasks(1, 1, 100, 'upcoming', null, null, null, null, null, null, null);
check('team view search matches by title', count(array_filter($searchResult['tasks'], fn($t) => (int) $t['id'] === (int) $teamUpcoming['task']['id'])) === 1);

// --- Pagination ------------------------------------------------------------
$page1 = $taskService->listTeamTasks(1, 1, 2, null, null, null, null, null, null, null, null);
check('team view pagination respects per_page', count($page1['tasks']) <= 2);
check('team view pagination total reflects the full tenant-1 task count, not just the page', $page1['total'] >= 3);

// --- Linked record display data is present for the team view table --------
check('team view rows still expose the assigned_to_name join used by the individual list', count($team1['tasks']) > 0 && array_key_exists('assigned_to_name', $team1['tasks'][0]));

echo "\n";
if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All tests PASSED\n";
