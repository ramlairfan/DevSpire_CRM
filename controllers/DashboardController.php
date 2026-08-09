<?php
/**
 * controllers/DashboardController.php
 *
 * The logged-in tenant's home page. Every lookup here uses
 * Session::tenantId() (set at login) — never a value read from the
 * query string or POST body — so one tenant can never load another
 * tenant's data.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/Workspace.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../services/TaskService.php';

class DashboardController
{
    public function show(): void
    {
        $db = getDbConnection();
        $tenantId = Session::tenantId();

        $tenant    = (new Tenant($db))->findById($tenantId);
        $workspace = (new Workspace($db))->findByTenantId($tenantId);
        $auditLog  = (new AuditLog($db))->findByTenantId($tenantId);

        // Sprint 06, Module 2, Part 2 — Reminders & Overdue Task System.
        // Lazy evaluation on dashboard load, same pattern as
        // TicketController::index()/TaskController::index() and
        // BillingController::dashboard()'s GracePeriodService/
        // ReminderService calls — also independently runnable from
        // scripts/run_task_reminders.php.
        $taskService    = new TaskService($db);
        $taskService->processDueReminders($tenantId);
        $overdueSummary = $taskService->getOverdueSummary($tenantId);

        // Sprint 02, Module 2 (CRM-1.4) Part 2 — workspace branding
        // (logo, workspace name, support email) for the dashboard's
        // branding display and browser title. Read straight from the
        // Tenant model's Part 1 getBranding(), the single source of
        // truth for these fields.
        $branding = (new Tenant($db))->getBranding($tenantId);

        $userName = $_SESSION['name'] ?? '';
        $roles    = Session::roles();

        require __DIR__ . '/../views/dashboard/index.php';
    }
}
