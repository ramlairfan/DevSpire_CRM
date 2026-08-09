<?php
/**
 * routes/deals.php
 *
 * Configurable Pipeline Stages & Deal Movement API (Sprint 03,
 * Module 3), dispatched through the shared Router. Every action
 * requires an authenticated tenant session — tenant_id always comes
 * from Session::tenantId() inside the controllers, never a
 * client-supplied value (same convention as routes/crm.php).
 *
 *   GET  ?action=list-stages     -> PipelineController::index()
 *   POST ?action=create-stage    -> PipelineController::create()   [Tenant Admin/Manager]
 *   POST ?action=update-stage    -> PipelineController::update()   [Tenant Admin/Manager]
 *   POST ?action=reorder-stages  -> PipelineController::reorder()  [Tenant Admin/Manager]
 *   POST ?action=delete-stage    -> PipelineController::delete()   [Tenant Admin/Manager]
 *
 *   GET  ?action=get-board        -> DealController::board()
 *   GET  ?action=list-deals       -> DealController::index()
 *   GET  ?action=get-deal         -> DealController::show()
 *   GET  ?action=get-deal-timeline -> DealController::timeline()
 *   POST ?action=create-deal      -> DealController::create()
 *   POST ?action=update-deal      -> DealController::update()
 *   POST ?action=move-deal        -> DealController::move()   (drag-and-drop endpoint)
 *   POST ?action=delete-deal      -> DealController::delete()
 *
 *   POST ?action=send-email       -> EmailLogController::send()
 *   GET  ?action=get-deal-emails  -> EmailLogController::forDeal()
 *        (Sprint 06, Module 1, Part 1 — Outbound Email Logging
 *        Foundation. Shared with routes/crm.php; see
 *        services/EmailLogService.php)
 *
 * Pipeline configuration (create/update/reorder/delete stage) is
 * restricted to Tenant Admin/Manager — changing the sales process
 * shape is an org-config action, not something every Sales Agent
 * should be able to do. Deal CRUD and movement itself has no role
 * restriction beyond authentication, same as Contacts/Accounts.
 *
 * TenantMiddleware already blocks every write (POST/PUT/PATCH/DELETE)
 * here if the tenant is suspended, and PlanMiddleware::handle('crm')
 * gates the whole module the same way routes/crm.php does.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/PipelineController.php';
require_once __DIR__ . '/../controllers/DealController.php';
require_once __DIR__ . '/../controllers/TeamController.php';
require_once __DIR__ . '/../controllers/EmailLogController.php';

$pipelineController  = new PipelineController();
$dealController       = new DealController();
$teamController       = new TeamController();
$emailLogController   = new EmailLogController();
$router = new Router();

$authGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
    fn() => PlanMiddleware::handle('crm'),
];

$configGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
    fn() => PlanMiddleware::handle('crm'),
    fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager']),
];

// Pipeline stage configuration
$router->get('list-stages', fn() => $pipelineController->index(), $authGuard);
$router->post('create-stage', fn() => $pipelineController->create(), $configGuard);
$router->post('update-stage', fn() => $pipelineController->update(), $configGuard);
$router->post('reorder-stages', fn() => $pipelineController->reorder(), $configGuard);
$router->post('delete-stage', fn() => $pipelineController->delete(), $configGuard);

// Deals
$router->get('get-board', fn() => $dealController->board(), $authGuard);
$router->get('list-deals', fn() => $dealController->index(), $authGuard);
$router->get('get-deal', fn() => $dealController->show(), $authGuard);
$router->get('get-deal-timeline', fn() => $dealController->timeline(), $authGuard);
$router->post('create-deal', fn() => $dealController->create(), $authGuard);
$router->post('update-deal', fn() => $dealController->update(), $authGuard);
$router->post('move-deal', fn() => $dealController->move(), $authGuard);
$router->post('delete-deal', fn() => $dealController->delete(), $authGuard);

// Shared: users list, for the deal Owner dropdown
$router->get('list-users', fn() => $teamController->index(), $authGuard);

// Outbound Email Logging (Sprint 06, Module 1, Part 1)
$router->post('send-email', fn() => $emailLogController->send(), $authGuard);
$router->get('get-deal-emails', fn() => $emailLogController->forDeal(), $authGuard);

$action = $_GET['action'] ?? '';
$router->dispatch($_SERVER['REQUEST_METHOD'], $action);
