<?php
/**
 * routes/leads.php
 *
 * Lead Capture & Auto-Routing Engine API (Sprint 03, Module 4),
 * dispatched through the shared Router.
 *
 *   POST ?action=capture-lead    -> LeadController::capture()
 *        PUBLIC — no session. Identifies the tenant via a tenant_key
 *        body field (tenants.lead_api_key, migration 011) instead of
 *        Session::tenantId(). This is the one deliberate exception to
 *        this project's "tenant_id always comes from the session"
 *        rule, for the same reason routes/onboarding.php's setup
 *        token is public: an external website form has no session to
 *        offer, and the key itself is what proves which tenant it
 *        belongs to.
 *
 *   GET  ?action=list-leads         -> LeadController::index()
 *   GET  ?action=get-lead           -> LeadController::show()
 *   GET  ?action=get-lead-timeline  -> LeadController::timeline()
 *   POST ?action=create-lead        -> LeadController::create()   (internal "Add Lead" form)
 *   POST ?action=update-lead        -> LeadController::update()
 *   POST ?action=delete-lead        -> LeadController::delete()
 *   POST ?action=convert-lead       -> LeadController::convert()
 *
 *   GET  ?action=list-routing-rules   -> LeadController::listRoutingRules()
 *   POST ?action=create-routing-rule  -> LeadController::createRoutingRule()  [Tenant Admin/Manager]
 *   POST ?action=update-routing-rule  -> LeadController::updateRoutingRule()  [Tenant Admin/Manager]
 *   POST ?action=delete-routing-rule  -> LeadController::deleteRoutingRule()  [Tenant Admin/Manager]
 *   GET  ?action=get-api-key           -> LeadController::getApiKey()          [Tenant Admin/Manager]
 *   POST ?action=regenerate-api-key    -> LeadController::regenerateApiKey()   [Tenant Admin]
 *
 * TenantMiddleware already blocks every authenticated write here if
 * the tenant is suspended; PlanMiddleware::handle('crm') gates the
 * module the same way routes/crm.php and routes/deals.php do. Neither
 * applies to capture-lead — a suspended tenant's public capture
 * endpoint is explicitly rejected inside LeadController::capture()
 * itself (see the status check there), and a tenant whose plan
 * excludes 'crm' has no lead_api_key exposed in the UI to begin with,
 * but the capture endpoint intentionally stays lightweight (no
 * session-dependent middleware can run against it anyway).
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/LeadController.php';
require_once __DIR__ . '/../controllers/TeamController.php';

$leadController = new LeadController();
$teamController = new TeamController();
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

// Public capture endpoint — deliberately no middleware.
$router->post('capture-lead', fn() => $leadController->capture());

// Leads
$router->get('list-leads', fn() => $leadController->index(), $authGuard);
$router->get('get-lead', fn() => $leadController->show(), $authGuard);
$router->get('get-lead-timeline', fn() => $leadController->timeline(), $authGuard);
$router->post('create-lead', fn() => $leadController->create(), $authGuard);
$router->post('update-lead', fn() => $leadController->update(), $authGuard);
$router->post('delete-lead', fn() => $leadController->delete(), $authGuard);
$router->post('convert-lead', fn() => $leadController->convert(), $authGuard);

// Routing rules & API key (config actions — Tenant Admin/Manager)
$router->get('list-routing-rules', fn() => $leadController->listRoutingRules(), $authGuard);
$router->post('create-routing-rule', fn() => $leadController->createRoutingRule(), $adminOrManagerGuard);
$router->post('update-routing-rule', fn() => $leadController->updateRoutingRule(), $adminOrManagerGuard);
$router->post('delete-routing-rule', fn() => $leadController->deleteRoutingRule(), $adminOrManagerGuard);
$router->get('get-api-key', fn() => $leadController->getApiKey(), $adminOrManagerGuard);
$router->post('regenerate-api-key', fn() => $leadController->regenerateApiKey(), $adminOnlyGuard);

// Shared: users list, for the Assigned To / routing-rule assignee dropdowns
$router->get('list-users', fn() => $teamController->index(), $authGuard);

$action = $_GET['action'] ?? '';
$router->dispatch($_SERVER['REQUEST_METHOD'], $action);
