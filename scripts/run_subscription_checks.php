<?php
/**
 * scripts/run_subscription_checks.php
 *
 * CLI entry point that runs GracePeriodService + ReminderService across
 * every tenant. BillingController already runs these lazily whenever a
 * tenant visits their billing page, so this script is only needed to
 * catch tenants who *don't* log in around their renewal date (e.g. to
 * still fire the 7-day reminder). No scheduler exists in this project;
 * wire this into cron, e.g.:
 *
 *   0 * * * *  php /path/to/devspire-crm/scripts/run_subscription_checks.php
 *
 * Run directly: php scripts/run_subscription_checks.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../services/GracePeriodService.php';
require_once __DIR__ . '/../services/ReminderService.php';

$db = getDbConnection();
$tenants = (new Tenant($db))->all();

$gracePeriodService = new GracePeriodService($db);
$reminderService = new ReminderService($db);

$count = 0;
foreach ($tenants as $tenant) {
    $tenantId = (int) $tenant['id'];
    $gracePeriodService->checkAndApply($tenantId);
    $reminderService->checkAndSendReminders($tenantId);
    $count++;
}

echo "Subscription checks completed for {$count} tenant(s).\n";
