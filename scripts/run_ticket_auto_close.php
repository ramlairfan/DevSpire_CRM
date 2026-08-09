<?php
/**
 * scripts/run_ticket_auto_close.php
 *
 * CLI entry point that runs TicketService::processAutoCloseForTenant()
 * across every tenant. TicketController::index() already runs this
 * lazily whenever an agent loads the ticket list, same as
 * scripts/run_subscription_checks.php does for billing — this script
 * is only needed to catch tenants nobody visits around a ticket's
 * auto-close deadline. No scheduler exists in this project; wire this
 * into cron, e.g.:
 *
 *   0 * * * *  php /path/to/devspire-crm/scripts/run_ticket_auto_close.php
 *
 * Run directly: php scripts/run_ticket_auto_close.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../services/TicketService.php';

$db = getDbConnection();
$tenants = (new Tenant($db))->all();

$ticketService = new TicketService($db);

$tenantCount = 0;
$closedCount = 0;
foreach ($tenants as $tenant) {
    $tenantId = (int) $tenant['id'];
    $closedCount += $ticketService->processAutoCloseForTenant($tenantId);
    $tenantCount++;
}

echo "Auto-close sweep completed for {$tenantCount} tenant(s); {$closedCount} ticket(s) closed.\n";
