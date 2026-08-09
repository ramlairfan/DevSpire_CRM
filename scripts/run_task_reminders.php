<?php
/**
 * scripts/run_task_reminders.php
 *
 * CLI entry point that runs TaskService::processDueReminders() across
 * every tenant. TaskController::index() and DashboardController::show()
 * already run this lazily whenever an agent visits the tasks list or
 * dashboard, same as scripts/run_ticket_auto_close.php does for ticket
 * auto-close — this script is only needed to catch tenants nobody
 * visits around a reminder's due time. No scheduler exists in this
 * project; wire this into cron, e.g.:
 *
 *   * * * * *  php /path/to/devspire-crm/scripts/run_task_reminders.php
 *
 * Run directly: php scripts/run_task_reminders.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../services/TaskService.php';

$db = getDbConnection();
$tenants = (new Tenant($db))->all();

$taskService = new TaskService($db);

$tenantCount = 0;
$sentCount = 0;
foreach ($tenants as $tenant) {
    $tenantId = (int) $tenant['id'];
    $sentCount += $taskService->processDueReminders($tenantId);
    $tenantCount++;
}

echo "Task reminder sweep completed for {$tenantCount} tenant(s); {$sentCount} reminder(s) sent.\n";
