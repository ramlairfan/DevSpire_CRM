<?php
/**
 * routes/tenant.php
 *
 * Tenant onboarding routes, dispatched through the shared Router so
 * method checking (GET/POST/PUT/DELETE), 404, and 405 behave the same
 * way as every other route file.
 *
 *   POST ?action=create           -> TenantController::create()
 *   GET  ?action=list             -> TenantController::list()
 *   POST ?action=suspend          -> TenantController::suspend()          (Super Admin)
 *   POST ?action=reactivate       -> TenantController::reactivate()       (Super Admin)
 *   GET  ?action=get-branding     -> TenantController::getBranding()      (authenticated tenant)
 *   POST ?action=update-branding  -> TenantController::updateBranding()   (authenticated tenant)
 *   POST ?action=upload-logo      -> TenantController::uploadLogo()       (authenticated tenant)
 *
 * Sprint 02, Module 2 (CRM-1.4) Part 1 — get-branding/update-branding
 * use the same authGuard (Auth + Tenant) as routes/billing.php: a
 * tenant managing its own branding, not a platform-level action, so
 * tenant_id always comes from Session::tenantId() rather than being
 * Super-Admin-gated.
 *
 * Sprint 02, Module 1 (CRM-1.3) — suspend/reactivate deliberately do
 * NOT go through TenantMiddleware: they are platform-level actions
 * performed by a Super Admin about *another* tenant, not actions
 * scoped to the Super Admin's own tenant session (and gating them on
 * TenantMiddleware would risk locking a Super Admin out of
 * reactivating tenants if their own tenant were ever suspended).
 * RoleMiddleware alone — reusing existing RBAC — is what enforces
 * "only Super Admin", the same way admin/rbac-test enforces "Tenant
 * Admin" in index.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/TenantController.php';

$controller = new TenantController();
$router = new Router();

$superAdminGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => RoleMiddleware::handle(['Super Admin']),
];

$authGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
];

$router->get('list', fn() => $controller->list());
$router->post('create', fn() => $controller->create());
$router->post('suspend', fn() => $controller->suspend(), $superAdminGuard);
$router->post('reactivate', fn() => $controller->reactivate(), $superAdminGuard);
$router->get('get-branding', fn() => $controller->getBranding(), $authGuard);
$router->post('update-branding', fn() => $controller->updateBranding(), $authGuard);
$router->post('upload-logo', fn() => $controller->uploadLogo(), $authGuard);

$action = $_GET['action'] ?? '';
$router->dispatch($_SERVER['REQUEST_METHOD'], $action);
