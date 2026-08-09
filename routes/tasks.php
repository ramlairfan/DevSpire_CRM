<?php
/**
 * routes/tasks.php
 *
 * Follow-up Task Management API (Sprint 06, Module 2, Part 1),
 * dispatched through the shared Router. Every action requires an
 * authenticated tenant session — tenant_id always comes from
 * Session::tenantId() inside the controller, never a client-supplied
 * value (same convention as routes/deals.php).
 *
 *   GET  ?action=list-tasks    -> TaskController::index()
 *   GET  ?action=get-task      -> TaskController::show()
 *   POST ?action=create-task   -> TaskController::create()
 *   POST ?action=update-task   -> TaskController::update()
 *   POST ?action=complete-task -> TaskController::complete()
 *   POST ?action=reopen-task   -> TaskController::reopen()
 *   POST ?action=delete-task   -> TaskController::delete()
 *   GET  ?action=list-team-tasks -> TaskController::team() (Sprint 06,
 *        Module 2, Part 3 — Tenant Admin/Manager only, RoleMiddleware)
 *
 * Task CRUD/assignment/completion has no role restriction beyond
 * authentication — same convention Deals/Contacts already use (see
 * routes/deals.php's docblock: "Deal CRUD ... has no role restriction
 * beyond authentication, same as Contacts/Accounts"). The assignee
 * dropdown reuses routes/deals.php?action=list-users (TeamController)
 * rather than duplicating that endpoint here.
 *
 * TenantMiddleware already blocks every write (POST/PUT/PATCH/DELETE)
 * here if the tenant is suspended, and PlanMiddleware::handle('crm')
 * gates the whole module the same way routes/deals.php does.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/TaskController.php';
require_once __DIR__ . '/../core/RoleMiddleware.php';

$taskController = new TaskController();
$router = new Router();

$authGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
    fn() => PlanMiddleware::handle('crm'),
];

// Sprint 06, Module 2, Part 3 — Team Task View is manager/admin only,
// same RoleMiddleware convention routes/deals.php and routes/tickets.php
// already use for their team-wide endpoints.
$teamAuthGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
    fn() => PlanMiddleware::handle('crm'),
    fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager']),
];

$router->get('list-tasks', fn() => $taskController->index(), $authGuard);
$router->get('get-task', fn() => $taskController->show(), $authGuard);
$router->post('create-task', fn() => $taskController->create(), $authGuard);
$router->post('update-task', fn() => $taskController->update(), $authGuard);
$router->post('complete-task', fn() => $taskController->complete(), $authGuard);
$router->post('reopen-task', fn() => $taskController->reopen(), $authGuard);
$router->post('delete-task', fn() => $taskController->delete(), $authGuard);
$router->get('list-team-tasks', fn() => $taskController->team(), $teamAuthGuard);

$action = $_GET['action'] ?? '';
$router->dispatch($_SERVER['REQUEST_METHOD'], $action);
