<?php
/**
 * index.php
 *
 * Front Controller. Every page request enters here: it loads config,
 * starts the session, builds the route table, and dispatches. API-style
 * mutations (tenant creation, login) still post to routes/*.php, which
 * share the same bootstrap/Router/Middleware, so behavior is consistent
 * across both.
 */

declare(strict_types=1);

require_once __DIR__ . '/core/bootstrap.php';
require_once __DIR__ . '/controllers/AuthController.php';
require_once __DIR__ . '/controllers/DashboardController.php';
require_once __DIR__ . '/controllers/BillingController.php';
require_once __DIR__ . '/controllers/OnboardingController.php';
require_once __DIR__ . '/controllers/TenantController.php';
require_once __DIR__ . '/controllers/AccountController.php';
require_once __DIR__ . '/controllers/ContactController.php';
require_once __DIR__ . '/controllers/PipelineController.php';
require_once __DIR__ . '/controllers/DealController.php';
require_once __DIR__ . '/controllers/LeadController.php';
require_once __DIR__ . '/controllers/TicketController.php';
require_once __DIR__ . '/controllers/EmailTemplateController.php';
require_once __DIR__ . '/controllers/EmailTrackingController.php';
require_once __DIR__ . '/controllers/TaskController.php';

$router = new Router();

// Public: onboarding views (no login system covers the "Super Admin"
// who provisions new tenants -- this stays open, as in the original design).
$router->get('onboard', function () {
    $csrfToken = Csrf::token();
    require __DIR__ . '/views/tenant/create.php';
});

$router->get('tenants', function () {
    require __DIR__ . '/views/tenant/list.php';
});

$router->get('onboarded', function () {
    require __DIR__ . '/views/tenant/dashboard.php';
});

// Public: Module 3 (CRM-1.1) Part 2 — first-time setup confirmation.
// Deliberately not behind AuthMiddleware: the setup token itself (a
// single-use, expiring, cryptographically random value known only to
// the tenant admin who just received it) is what proves identity here,
// the same way a password-reset link works before the user is logged in.
$router->get('setup', function () {
    (new OnboardingController())->confirm();
});

// Public: login page. Redirects away if already authenticated.
$router->get('login', function () {
    if (Session::isAuthenticated()) {
        header('Location: index.php?route=dashboard');
        return;
    }
    $csrfToken = Csrf::token();
    require __DIR__ . '/views/auth/login.php';
});

// Protected: the authenticated tenant's home.
$router->get('dashboard', function () {
    (new DashboardController())->show();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Billing module (CRM-11.2/11.3/11.4). Deliberately NOT gated
// by PlanMiddleware -- a tenant whose subscription is in grace or
// suspended must still be able to reach billing to pay or change plans.
$router->get('billing', function () {
    (new BillingController())->dashboard();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle()]);

$router->get('billing/plans', function () {
    (new BillingController())->plans();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle()]);

$router->get('billing/invoices', function () {
    (new BillingController())->invoices();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle()]);

$router->get('billing/payments', function () {
    (new BillingController())->payments();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle()]);

// Protected: Sprint 02, Module 2 (CRM-1.4) Part 2 — Workspace Branding
// settings page. Same Auth + Tenant guard as routes/tenant.php's
// get-branding/update-branding/upload-logo (branding is the tenant
// managing its own settings, not a platform-level action).
$router->get('branding', function () {
    (new TenantController())->brandingSettings();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle()]);

// Protected: Sprint 02, Module 3 (CRM-2.1) Part 2 — Account
// Management UI. Same Auth + Tenant + Plan('crm') guard as the
// dashboard route (this is the CRM module's own presentation layer,
// on top of the Part 1 JSON API in routes/crm.php).
$router->get('accounts', function () {
    (new AccountController())->listPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

$router->get('accounts/create', function () {
    (new AccountController())->createPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

$router->get('accounts/view', function () {
    (new AccountController())->viewPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

$router->get('accounts/edit', function () {
    (new AccountController())->editPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Sprint 02, Module 3 (CRM-2.1) Part 2 — Contact
// Management UI. Same guard as above.
$router->get('contacts', function () {
    (new ContactController())->listPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

$router->get('contacts/create', function () {
    (new ContactController())->createPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Sprint 03, Module 2 — Contact CSV Import upload page.
$router->get('contacts/import', function () {
    (new ContactController())->importPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

$router->get('contacts/view', function () {
    (new ContactController())->viewPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

$router->get('contacts/edit', function () {
    (new ContactController())->editPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// ============================================================================
// SPRINT 03, MODULE 3 (CRM-3.1) — CONFIGURABLE PIPELINE STAGES & DEAL MOVEMENT
// ============================================================================

// Protected: Pipeline stage settings (add/rename/reorder/retire) — Tenant Admin/Manager only
$router->get('pipeline', function () {
    (new PipelineController())->settingsPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm'), fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager'])]);

// Protected: Deals board - kanban view with pipeline stages
$router->get('deals', function () {
    (new DealController())->boardPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Create new deal
$router->get('deals/create', function () {
    (new DealController())->createPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: View deal details
$router->get('deals/view', function () {
    (new DealController())->viewPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Edit deal
$router->get('deals/edit', function () {
    (new DealController())->editPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// ============================================================================
// SPRINT 03, MODULE 4 (CRM-3.2) — LEAD CAPTURE & AUTO-ROUTING ENGINE
// ============================================================================

// Protected: Lead management list page
$router->get('leads', function () {
    (new LeadController())->listPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Create new lead manually
$router->get('leads/create', function () {
    (new LeadController())->createPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: View lead details
$router->get('leads/view', function () {
    (new LeadController())->viewPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Edit lead
$router->get('leads/edit', function () {
    (new LeadController())->editPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Lead auto-routing rules + public capture key — Tenant Admin/Manager only
$router->get('leads/routing', function () {
    (new LeadController())->routingSettingsPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm'), fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager'])]);

// NOTE: the public lead-capture endpoint is NOT a page route — it's
// POST routes/leads.php?action=capture-lead, handled entirely outside
// this front controller (see routes/leads.php). There's no separate
// embeddable capture *page*; tenants POST to that endpoint directly
// from their own website's form.

// ============================================================================
// SPRINT 04 — HELPDESK: INBOUND EMAIL-TO-TICKET ENGINE & CATEGORIZATION
// ============================================================================

// Protected: Ticket list page
$router->get('tickets', function () {
    (new TicketController())->listPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Create ticket manually
$router->get('tickets/create', function () {
    (new TicketController())->createPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: View ticket details + replies
$router->get('tickets/view', function () {
    (new TicketController())->viewPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Edit ticket
$router->get('tickets/edit', function () {
    (new TicketController())->editPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Ticket categorization & routing rules + inbound webhook key — Tenant Admin/Manager only
$router->get('tickets/routing', function () {
    (new TicketController())->routingSettingsPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm'), fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager'])]);

// Protected: SLA Compliance Reporting (Sprint 05, Module 2, Part 4) — Tenant Admin/Manager only
$router->get('tickets/reports', function () {
    (new TicketController())->reportsPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm'), fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager'])]);

// Protected: SLA Dashboard & Monitoring (Sprint 05, Module 2, Part 5) — Tenant Admin/Manager only
$router->get('tickets/sla-dashboard', function () {
    (new TicketController())->dashboardPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm'), fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager'])]);

// NOTE: the inbound email webhook is NOT a page route — it's
// POST routes/tickets.php?action=inbound-email, a public endpoint
// (no session) that Postmark/Mailgun/SendGrid's inbound-parse feature
// POSTs to directly. See routes/tickets.php.

// ============================================================================
// SPRINT 06, MODULE 1, PART 2 — EMAIL TEMPLATE SYSTEM
// ============================================================================

// Protected: Email Template management — Tenant Admin/Manager only,
// same guard shape as 'pipeline' and 'leads/routing' above (an
// org-config page, not a per-record CRM action).
$router->get('email-templates', function () {
    (new EmailTemplateController())->listPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm'), fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager'])]);

$router->get('email-templates/create', function () {
    (new EmailTemplateController())->createPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm'), fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager'])]);

$router->get('email-templates/edit', function () {
    (new EmailTemplateController())->editPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm'), fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager'])]);

// ============================================================================
// SPRINT 06, MODULE 1, PART 3 — EMAIL OPEN/CLICK TRACKING & FINAL INTEGRATION
// ============================================================================

// Public: the open-tracking pixel and click-redirect endpoints. Same
// "no session, identity comes from an opaque token" exception the
// inbound-email webhook (routes/tickets.php) and 'setup' route above
// already use — an email recipient's mail client requests these
// directly, so they cannot require a CRM login. Registered as plain
// GET page routes (not routes/email_tracking.php's JSON API) because
// they render an image/redirect, not JSON, matching how 'setup' sits
// here rather than in a routes/*.php action file.
$router->get('track-open', function () {
    (new EmailTrackingController())->pixel();
});

$router->get('track-click', function () {
    (new EmailTrackingController())->click();
});

// ============================================================================
// SPRINT 06, MODULE 2, PART 1 — FOLLOW-UP TASK MANAGEMENT: TASK FOUNDATION & CRUD
// ============================================================================

// Protected: Task list page
$router->get('tasks', function () {
    (new TaskController())->listPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Create new task
$router->get('tasks/create', function () {
    (new TaskController())->createPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// Protected: Edit task
$router->get('tasks/edit', function () {
    (new TaskController())->editPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm')]);

// ============================================================================
// SPRINT 06, MODULE 2, PART 3 — TEAM TASK VIEW & FINAL INTEGRATION
// ============================================================================

// Protected: Team Task view — Tenant Admin/Manager only, same
// RoleMiddleware convention the Email Templates module uses above.
$router->get('tasks/team', function () {
    (new TaskController())->teamPage();
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => PlanMiddleware::handle('crm'), fn() => RoleMiddleware::handle(['Tenant Admin', 'Manager'])]);

// Dev/test-only: verifies RoleMiddleware enforcement for Sprint 01 RBAC.
// May be removed or expanded into a real admin module in a future sprint.
$router->get('admin/rbac-test', function () {
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'message' => 'RBAC verified: Tenant Admin access granted.']);
}, [fn() => AuthMiddleware::handle(), fn() => TenantMiddleware::handle(), fn() => RoleMiddleware::handle(['Tenant Admin'])]);

$route = $_GET['route'] ?? '';

if ($route === '') {
    header('Location: index.php?route=' . (Session::isAuthenticated() ? 'dashboard' : 'login'));
    exit;
}

$router->dispatch($_SERVER['REQUEST_METHOD'], $route);