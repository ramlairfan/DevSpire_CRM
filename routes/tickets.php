<?php
/**
 * routes/tickets.php
 *
 * Inbound Email-to-Ticket Engine & Ticket Categorization/Priority
 * System API (Sprint 04), dispatched through the shared Router.
 *
 *   POST ?action=inbound-email   -> TicketController::inboundEmail()
 *        PUBLIC — no session. Identifies the tenant via tenant_key
 *        (query param or body field, tenants.ticket_api_key,
 *        migration 012). This is configured as the "webhook URL" /
 *        "inbound parse" target in Postmark, Mailgun, or SendGrid.
 *        Same deliberate exception to "tenant_id always from session"
 *        as routes/leads.php's capture-lead, for the same reason.
 *
 *   GET  ?action=list-tickets        -> TicketController::index()
 *   GET  ?action=get-ticket          -> TicketController::show()
 *   GET  ?action=get-ticket-timeline -> TicketController::timeline()
 *   POST ?action=create-ticket       -> TicketController::create()
 *   POST ?action=update-ticket       -> TicketController::update()
 *   POST ?action=delete-ticket       -> TicketController::delete()
 *   POST ?action=reply-ticket        -> TicketController::reply()
 *
 *   Sprint 05, Module 3, Part 1 — Ticket Reassignment Foundation.
 *   POST ?action=reassign-ticket     -> TicketController::reassign()
 *
 *   Sprint 05, Module 3, Part 2 — Ticket Escalation Foundation.
 *   POST ?action=escalate-ticket     -> TicketController::escalate()
 *
 *   Sprint 05, Module 3, Part 3 — Ticket Resolution Workflow
 *   (Auto-Close & Customer Reopen Window).
 *   POST ?action=reopen-ticket              -> TicketController::reopen()
 *   GET  ?action=get-resolution-settings    -> TicketController::getResolutionSettings()   [Tenant Admin/Manager]
 *   POST ?action=save-resolution-settings   -> TicketController::saveResolutionSettings()  [Tenant Admin/Manager]
 *
 *   GET  ?action=list-categories    -> TicketController::listCategories()
 *   POST ?action=create-category    -> TicketController::createCategory()   [Tenant Admin/Manager]
 *   POST ?action=update-category    -> TicketController::updateCategory()   [Tenant Admin/Manager]
 *   POST ?action=delete-category    -> TicketController::deleteCategory()   [Tenant Admin/Manager]
 *
 *   GET  ?action=list-ticket-routing-rules  -> TicketController::listRoutingRules()
 *   POST ?action=create-ticket-routing-rule -> TicketController::createRoutingRule()  [Tenant Admin/Manager]
 *   POST ?action=update-ticket-routing-rule -> TicketController::updateRoutingRule()  [Tenant Admin/Manager]
 *   POST ?action=delete-ticket-routing-rule -> TicketController::deleteRoutingRule()  [Tenant Admin/Manager]
 *   GET  ?action=get-ticket-api-key          -> TicketController::getApiKey()          [Tenant Admin/Manager]
 *   POST ?action=regenerate-ticket-api-key   -> TicketController::regenerateApiKey()   [Tenant Admin]
 *
 *   Sprint 05, Module 2, Part 1 — SLA Policy Foundation.
 *   GET  ?action=list-sla-policies   -> TicketController::listSlaPolicies()   [Tenant Admin/Manager]
 *   POST ?action=create-sla-policy   -> TicketController::createSlaPolicy()   [Tenant Admin/Manager]
 *   POST ?action=update-sla-policy   -> TicketController::updateSlaPolicy()   [Tenant Admin/Manager]
 *   POST ?action=delete-sla-policy   -> TicketController::deleteSlaPolicy()   [Tenant Admin/Manager]
 *
 *   Sprint 05, Module 2, Part 2 — Business Hours & SLA Countdown Engine.
 *   GET  ?action=get-business-hours    -> TicketController::getBusinessHours()    [Tenant Admin/Manager]
 *   POST ?action=save-business-hours   -> TicketController::saveBusinessHours()   [Tenant Admin/Manager]
 *   GET  ?action=list-holidays         -> TicketController::listHolidays()        [Tenant Admin/Manager]
 *   POST ?action=create-holiday        -> TicketController::createHoliday()       [Tenant Admin/Manager]
 *   POST ?action=update-holiday        -> TicketController::updateHoliday()       [Tenant Admin/Manager]
 *   POST ?action=delete-holiday        -> TicketController::deleteHoliday()       [Tenant Admin/Manager]
 *
 *   Sprint 05, Module 2, Part 4 — SLA Compliance Reporting.
 *   GET  ?action=get-sla-compliance-report    -> TicketController::complianceReport()        [Tenant Admin/Manager]
 *   GET  ?action=get-agent-performance-report -> TicketController::agentPerformanceReport()  [Tenant Admin/Manager]
 *   GET  ?action=export-sla-report            -> TicketController::exportSlaReport()         [Tenant Admin/Manager]
 *
 *   Sprint 05, Module 2, Part 5 — SLA Dashboard & Monitoring.
 *   GET  ?action=get-sla-dashboard-summary    -> TicketController::dashboardSummary()        [Tenant Admin/Manager]
 *   GET  ?action=get-near-breach-tickets      -> TicketController::nearBreachTickets()       [Tenant Admin/Manager]
 *   GET  ?action=get-breached-tickets         -> TicketController::breachedTickets()         [Tenant Admin/Manager]
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/TicketController.php';
require_once __DIR__ . '/../controllers/TeamController.php';

$ticketController = new TicketController();
$teamController    = new TeamController();
$router = new Router();

$authGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
    fn() => PlanMiddleware::handle('crm'),
];

$adminOrManagerGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
    fn() => PlanMiddleware::handle('crm'),
    fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager']),
];

$adminOnlyGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
    fn() => PlanMiddleware::handle('crm'),
    fn() => RoleMiddleware::handle(['Tenant Admin']),
];

// Public inbound-email webhook — deliberately no middleware.
$router->post('inbound-email', fn() => $ticketController->inboundEmail());

// Tickets
$router->get('list-tickets', fn() => $ticketController->index(), $authGuard);
$router->get('get-ticket', fn() => $ticketController->show(), $authGuard);
$router->get('get-ticket-timeline', fn() => $ticketController->timeline(), $authGuard);
$router->post('create-ticket', fn() => $ticketController->create(), $authGuard);
$router->post('update-ticket', fn() => $ticketController->update(), $authGuard);
$router->post('delete-ticket', fn() => $ticketController->delete(), $authGuard);
$router->post('reply-ticket', fn() => $ticketController->reply(), $authGuard);

// Ticket Reassignment (Sprint 05, Module 3, Part 1)
$router->post('reassign-ticket', fn() => $ticketController->reassign(), $authGuard);
$router->post('escalate-ticket', fn() => $ticketController->escalate(), $authGuard);
$router->post('reopen-ticket', fn() => $ticketController->reopen(), $authGuard);
$router->get('get-resolution-settings', fn() => $ticketController->getResolutionSettings(), $adminOrManagerGuard);
$router->post('save-resolution-settings', fn() => $ticketController->saveResolutionSettings(), $adminOrManagerGuard);

// Categories
$router->get('list-categories', fn() => $ticketController->listCategories(), $authGuard);
$router->post('create-category', fn() => $ticketController->createCategory(), $adminOrManagerGuard);
$router->post('update-category', fn() => $ticketController->updateCategory(), $adminOrManagerGuard);
$router->post('delete-category', fn() => $ticketController->deleteCategory(), $adminOrManagerGuard);

// Routing rules & webhook key
$router->get('list-ticket-routing-rules', fn() => $ticketController->listRoutingRules(), $authGuard);
$router->post('create-ticket-routing-rule', fn() => $ticketController->createRoutingRule(), $adminOrManagerGuard);
$router->post('update-ticket-routing-rule', fn() => $ticketController->updateRoutingRule(), $adminOrManagerGuard);
$router->post('delete-ticket-routing-rule', fn() => $ticketController->deleteRoutingRule(), $adminOrManagerGuard);
$router->get('get-ticket-api-key', fn() => $ticketController->getApiKey(), $adminOrManagerGuard);
$router->post('regenerate-ticket-api-key', fn() => $ticketController->regenerateApiKey(), $adminOnlyGuard);

// SLA Policies (Sprint 05, Module 2, Part 1)
$router->get('list-sla-policies', fn() => $ticketController->listSlaPolicies(), $adminOrManagerGuard);
$router->post('create-sla-policy', fn() => $ticketController->createSlaPolicy(), $adminOrManagerGuard);
$router->post('update-sla-policy', fn() => $ticketController->updateSlaPolicy(), $adminOrManagerGuard);
$router->post('delete-sla-policy', fn() => $ticketController->deleteSlaPolicy(), $adminOrManagerGuard);

// Business Hours & Holidays (Sprint 05, Module 2, Part 2)
$router->get('get-business-hours', fn() => $ticketController->getBusinessHours(), $adminOrManagerGuard);
$router->post('save-business-hours', fn() => $ticketController->saveBusinessHours(), $adminOrManagerGuard);
$router->get('list-holidays', fn() => $ticketController->listHolidays(), $adminOrManagerGuard);
$router->post('create-holiday', fn() => $ticketController->createHoliday(), $adminOrManagerGuard);
$router->post('update-holiday', fn() => $ticketController->updateHoliday(), $adminOrManagerGuard);
$router->post('delete-holiday', fn() => $ticketController->deleteHoliday(), $adminOrManagerGuard);

// SLA Compliance Reporting (Sprint 05, Module 2, Part 4)
$router->get('get-sla-compliance-report', fn() => $ticketController->complianceReport(), $adminOrManagerGuard);
$router->get('get-agent-performance-report', fn() => $ticketController->agentPerformanceReport(), $adminOrManagerGuard);
$router->get('export-sla-report', fn() => $ticketController->exportSlaReport(), $adminOrManagerGuard);

// SLA Dashboard & Monitoring (Sprint 05, Module 2, Part 5)
$router->get('get-sla-dashboard-summary', fn() => $ticketController->dashboardSummary(), $adminOrManagerGuard);
$router->get('get-near-breach-tickets', fn() => $ticketController->nearBreachTickets(), $adminOrManagerGuard);
$router->get('get-breached-tickets', fn() => $ticketController->breachedTickets(), $adminOrManagerGuard);

// Shared: users list, for Assigned To / routing-rule assignee dropdowns
$router->get('list-users', fn() => $teamController->index(), $authGuard);

$action = $_GET['action'] ?? '';
$router->dispatch($_SERVER['REQUEST_METHOD'], $action);
