<?php
/**
 * controllers/TeamController.php
 *
 * Sprint 03, Modules 3 & 4 — small shared read-only endpoint used by
 * both the Deals module (Owner dropdown) and the Leads module
 * (Assigned To dropdown, routing rule "assign to" dropdown). Kept as
 * its own tiny controller rather than duplicating a "list users for
 * this tenant" JSON action inside DealController and LeadController
 * separately.
 *
 * Reuses models/User.php — no new data access, no business logic.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../models/User.php';

class TeamController
{
    private User $userModel;

    public function __construct()
    {
        $this->userModel = new User(getDbConnection());
    }

    /** GET ?action=list-users — every active user in the tenant, for owner/assignee dropdowns. */
    public function index(): void
    {
        header('Content-Type: application/json');

        $users = array_values(array_filter(
            $this->userModel->findByTenantId((int) Session::tenantId()),
            fn(array $u) => $u['status'] === 'active'
        ));

        echo json_encode(['success' => true, 'users' => $users]);
    }
}
