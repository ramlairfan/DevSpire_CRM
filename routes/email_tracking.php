<?php
/**
 * routes/email_tracking.php
 *
 * Sprint 06, Module 1, Part 3 — Email Open/Click Tracking & Final
 * Integration.
 *
 *   GET  ?action=get-tracking-settings     -> EmailTrackingController::getSettings()     (Tenant Admin/Manager)
 *   POST ?action=update-tracking-settings  -> EmailTrackingController::updateSettings()  (Tenant Admin/Manager)
 *
 * Same Auth + Tenant + Role guard shape as EmailTemplateController's
 * create/update/delete/activate actions (routes/crm.php) — email
 * tracking is org-level configuration, not a per-record CRM action,
 * so it's restricted the same way Pipeline settings and Email
 * Templates already are, not opened to every authenticated user the
 * way Branding is.
 *
 * The public, session-less pixel/click endpoints
 * (EmailTrackingController::pixel()/click()) are NOT here — they're
 * plain GET page routes registered directly in index.php, the same
 * way the public 'setup' confirmation route is, since they render an
 * image/redirect rather than JSON.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/EmailTrackingController.php';

$controller = new EmailTrackingController();
$router = new Router();

$settingsGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
    fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager']),
];

$router->get('get-tracking-settings', fn() => $controller->getSettings(), $settingsGuard);
$router->post('update-tracking-settings', fn() => $controller->updateSettings(), $settingsGuard);

$action = $_GET['action'] ?? '';
$router->dispatch($_SERVER['REQUEST_METHOD'], $action);
