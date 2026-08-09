<?php
/**
 * routes/crm.php
 *
 * Contact & Account Management API actions (Sprint 02, Module 3 /
 * CRM-2.1 Part 1), dispatched through the shared Router. Every action
 * requires an authenticated tenant session — tenant_id always comes
 * from Session::tenantId() inside the controllers, never a
 * client-supplied value (same convention as routes/tenant.php and
 * routes/billing.php).
 *
 *   POST ?action=create-account   -> AccountController::create()
 *   GET  ?action=get-account      -> AccountController::show()
 *   GET  ?action=list-accounts    -> AccountController::index()
 *   POST ?action=update-account   -> AccountController::update()
 *   POST ?action=delete-account   -> AccountController::delete()
 *
 *   POST ?action=create-contact   -> ContactController::create()
 *   GET  ?action=get-contact      -> ContactController::show()
 *   GET  ?action=list-contacts    -> ContactController::index()
 *        (Sprint 03, Module 1 (CRM-2.4) Part 3 extends this same
 *        endpoint with tag_ids/industry/region filters — see
 *        services/ContactService.php::listContacts())
 *   GET  ?action=get-contact-filter-options -> ContactController::filterOptions()
 *        (Sprint 03, Module 1 (CRM-2.4) Part 3 — Industry/Region
 *        dropdown values for the Contact list filters)
 *   POST ?action=update-contact   -> ContactController::update()
 *   POST ?action=delete-contact   -> ContactController::delete()
 *   GET  ?action=get-contact-timeline -> ContactController::timeline()
 *        (Sprint 03, Module 1 — Contact Activity Timeline; read-only
 *        projection of the existing audit_log entries for one contact.
 *        Sprint 06, Module 3, Part 2 extends this same projection to
 *        also include manually-logged Call/Meeting activities — see
 *        services/ContactService.php::getActivityTimeline().)
 *   POST ?action=import-contacts -> ContactController::import()
 *        (Sprint 03, Module 2 — Contact CSV Import; multipart upload,
 *        see services/ContactImportService.php)
 *
 *   GET  ?action=list-tags        -> TagController::index()
 *   POST ?action=create-tag       -> TagController::create()
 *   POST ?action=delete-tag       -> TagController::delete()
 *   GET  ?action=get-contact-tags -> TagController::contactTags()
 *   POST ?action=assign-tag       -> TagController::assign()
 *   POST ?action=remove-tag       -> TagController::remove()
 *        (Sprint 03, Module 1 (CRM-2.4) Part 1 — Contact Tagging &
 *        Segmentation, Tag Foundation & Database. Backend/data-layer
 *        only; see services/TagService.php. Part 2/3 build the
 *        tagging UI and segmentation filters on top of this
 *        unchanged.)
 *
 *   POST ?action=create-activity -> ActivityController::create()
 *        (Sprint 06, Module 3, Part 2 — Manual Call & Meeting Logging.
 *        Reuses services/ActivityService.php from Part 1 unchanged;
 *        the created activity shows up via get-contact-timeline
 *        above, not a separate read endpoint.)
 *
 *   POST ?action=send-email          -> EmailLogController::send()
 *   GET  ?action=get-contact-emails  -> EmailLogController::forContact()
 *        (Sprint 06, Module 1, Part 1 — Outbound Email Logging
 *        Foundation. Shared with routes/deals.php; see
 *        services/EmailLogService.php)
 *
 *   POST ?action=create-email-template     -> EmailTemplateController::create()     [Tenant Admin/Manager]
 *   GET  ?action=get-email-template        -> EmailTemplateController::show()       [Tenant Admin/Manager]
 *   GET  ?action=list-email-templates      -> EmailTemplateController::index()      [Tenant Admin/Manager]
 *   POST ?action=update-email-template     -> EmailTemplateController::update()     [Tenant Admin/Manager]
 *   POST ?action=delete-email-template     -> EmailTemplateController::delete()     [Tenant Admin/Manager]
 *   POST ?action=activate-email-template   -> EmailTemplateController::activate()   [Tenant Admin/Manager]
 *   POST ?action=deactivate-email-template -> EmailTemplateController::deactivate() [Tenant Admin/Manager]
 *   GET  ?action=list-active-email-templates -> EmailTemplateController::activeList()
 *   GET  ?action=render-email-template       -> EmailTemplateController::render()
 *        (Sprint 06, Module 1, Part 2 — Email Template System.
 *        Management actions mirror the Pipeline Stage config pattern
 *        in routes/deals.php: restricted to Tenant Admin/Manager,
 *        everything else CRM-authenticated. list-active/render are
 *        read-only lookups the "Send Email" compose modal — shared
 *        with routes/deals.php — needs regardless of role; see
 *        services/EmailTemplateService.php)
 *
 * Backend only for Part 1 — no view files are wired up here (Part 2
 * adds the Contact & Account Management UI on top of this API).
 *
 * TenantMiddleware (reused, not duplicated) already blocks every
 * write (POST/PUT/PATCH/DELETE) here if the tenant is suspended — see
 * core/TenantMiddleware.php — so Account/ContactController do not
 * re-check suspension state themselves.
 *
 * $authGuard also applies PlanMiddleware::handle('crm') — the same
 * module gate index.php uses for the 'dashboard' route — so a tenant
 * whose plan excludes the CRM module is blocked here too, not just at
 * the dashboard link.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/AccountController.php';
require_once __DIR__ . '/../controllers/ContactController.php';
require_once __DIR__ . '/../controllers/EmailLogController.php';
require_once __DIR__ . '/../controllers/EmailTemplateController.php';
require_once __DIR__ . '/../controllers/ActivityController.php';
require_once __DIR__ . '/../controllers/TagController.php';

$accountController      = new AccountController();
$contactController       = new ContactController();
$emailLogController      = new EmailLogController();
$emailTemplateController = new EmailTemplateController();
$activityController       = new ActivityController();
$tagController            = new TagController();
$router = new Router();

$authGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
    // Same module gate index.php applies to the 'dashboard' route
    // (PlanMiddleware::handle('crm')) — without this, a tenant on a
    // plan that excludes the CRM module could bypass the UI gate and
    // hit this API directly (the dashboard link would be hidden, but
    // the underlying create/read/update/delete actions were still
    // reachable). Reuses the existing SubscriptionService-backed
    // check; no new authorization mechanism introduced.
    fn() => PlanMiddleware::handle('crm'),
];

// Email Template management (create/edit/delete/activate/list) is an
// org-config action, same class of decision as Pipeline Stage config
// in routes/deals.php — restricted to Tenant Admin/Manager.
$configGuard = [
    fn() => AuthMiddleware::handle(),
    fn() => TenantMiddleware::handle(),
    fn() => PlanMiddleware::handle('crm'),
    fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager']),
];

// Accounts
$router->post('create-account', fn() => $accountController->create(), $authGuard);
$router->get('get-account', fn() => $accountController->show(), $authGuard);
$router->get('list-accounts', fn() => $accountController->index(), $authGuard);
$router->post('update-account', fn() => $accountController->update(), $authGuard);
$router->post('delete-account', fn() => $accountController->delete(), $authGuard);

// Contacts
$router->post('create-contact', fn() => $contactController->create(), $authGuard);
$router->get('get-contact', fn() => $contactController->show(), $authGuard);
$router->get('get-contact-timeline', fn() => $contactController->timeline(), $authGuard);
$router->get('list-contacts', fn() => $contactController->index(), $authGuard);
$router->get('get-contact-filter-options', fn() => $contactController->filterOptions(), $authGuard);
$router->post('update-contact', fn() => $contactController->update(), $authGuard);
$router->post('delete-contact', fn() => $contactController->delete(), $authGuard);
$router->post('import-contacts', fn() => $contactController->import(), $authGuard);

// Contact Tagging & Segmentation — Tag Foundation (Sprint 03, Module 1 / CRM-2.4 Part 1)
$router->get('list-tags', fn() => $tagController->index(), $authGuard);
$router->post('create-tag', fn() => $tagController->create(), $authGuard);
$router->post('delete-tag', fn() => $tagController->delete(), $authGuard);
$router->get('get-contact-tags', fn() => $tagController->contactTags(), $authGuard);
$router->post('assign-tag', fn() => $tagController->assign(), $authGuard);
$router->post('remove-tag', fn() => $tagController->remove(), $authGuard);

// Manual Call & Meeting Logging (Sprint 06, Module 3, Part 2)
$router->post('create-activity', fn() => $activityController->create(), $authGuard);

// Outbound Email Logging (Sprint 06, Module 1, Part 1)
$router->post('send-email', fn() => $emailLogController->send(), $authGuard);
$router->get('get-contact-emails', fn() => $emailLogController->forContact(), $authGuard);

// Email Template System (Sprint 06, Module 1, Part 2)
$router->post('create-email-template', fn() => $emailTemplateController->create(), $configGuard);
$router->get('get-email-template', fn() => $emailTemplateController->show(), $configGuard);
$router->get('list-email-templates', fn() => $emailTemplateController->index(), $configGuard);
$router->post('update-email-template', fn() => $emailTemplateController->update(), $configGuard);
$router->post('delete-email-template', fn() => $emailTemplateController->delete(), $configGuard);
$router->post('activate-email-template', fn() => $emailTemplateController->activate(), $configGuard);
$router->post('deactivate-email-template', fn() => $emailTemplateController->deactivate(), $configGuard);
// Read-only lookups the "Send Email" compose modal needs regardless
// of role (any CRM-authenticated user can send email against a
// template, same as they can already send a blank one).
$router->get('list-active-email-templates', fn() => $emailTemplateController->activeList(), $authGuard);
$router->get('render-email-template', fn() => $emailTemplateController->render(), $authGuard);

$action = $_GET['action'] ?? '';
$router->dispatch($_SERVER['REQUEST_METHOD'], $action);
