<?php
/**
 * routes/billing.php
 *
 * Billing AJAX/API actions, dispatched through the shared Router.
 * All handlers additionally require an authenticated tenant session
 * (checked here, same pattern as routes/tenant.php + TenantController's
 * own CSRF checks) — never a client-supplied tenant_id.
 *
 *   POST ?action=preview-change    -> BillingController::previewChange()
 *   POST ?action=upgrade           -> BillingController::upgrade()
 *   POST ?action=downgrade         -> BillingController::downgrade()
 *   GET  ?action=invoice-download  -> BillingController::downloadInvoice()
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/BillingController.php';

$controller = new BillingController();
$router = new Router();

$authGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
];

$router->post('preview-change', fn() => $controller->previewChange(), $authGuard);
$router->post('upgrade', fn() => $controller->upgrade(), $authGuard);
$router->post('downgrade', fn() => $controller->downgrade(), $authGuard);
$router->get('invoice-download', fn() => $controller->downloadInvoice(), $authGuard);

$action = $_GET['action'] ?? '';
$router->dispatch($_SERVER['REQUEST_METHOD'], $action);
