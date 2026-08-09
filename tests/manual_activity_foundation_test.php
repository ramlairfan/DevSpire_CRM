<?php
/**
 * tests/manual_activity_foundation_test.php
 *
 * Sprint 06, Module 3, Part 1 verification tests: Call/Meeting
 * activity creation, activity-type validation, Contact linking
 * (required, must exist, must belong to the current tenant),
 * authenticated-user recording, notes/outcome persistence, created
 * timestamp, and tenant isolation — including actor/user tenant
 * isolation (Final Fix pass: an activity can only be created by a
 * user/agent who belongs to the same tenant as the activity itself,
 * verified via the existing User::findById($tenantId, $userId)).
 *
 * No framework/Composer dependency (same pattern as
 * tests/task_management_test.php) — run directly:
 * php tests/manual_activity_foundation_test.php
 *
 * Uses an in-memory SQLite database with a minimal mirror of the
 * relevant tables so this runs standalone without a MySQL server.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Activity.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../services/ActivityService.php';

$failures = 0;
function check(string $desc, bool $condition): void
{
    global $failures;
    echo ($condition ? "PASS" : "FAIL") . " - {$desc}\n";
    if (!$condition) {
        $failures++;
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, workspace_name TEXT)');
$pdo->exec('CREATE TABLE users (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, email TEXT, password TEXT, status TEXT DEFAULT "active",
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE contacts (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, account_id INTEGER, first_name TEXT, last_name TEXT,
    email TEXT, phone TEXT, mobile TEXT, job_title TEXT, notes TEXT,
    status TEXT DEFAULT "active", created_by INTEGER, updated_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE activities (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, contact_id INTEGER, user_id INTEGER,
    activity_type TEXT, notes TEXT, outcome TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');

// --- Fixtures: two tenants, each with a user and a contact ------------
$pdo->exec("INSERT INTO tenants (id, workspace_name) VALUES (1, 'Tenant One')");
$pdo->exec("INSERT INTO tenants (id, workspace_name) VALUES (2, 'Tenant Two')");
$pdo->exec("INSERT INTO users (id, tenant_id, name, email, password, status) VALUES (10, 1, 'Alice Agent', 'alice@t1.test', 'x', 'active')");
$pdo->exec("INSERT INTO users (id, tenant_id, name, email, password, status) VALUES (20, 2, 'Bob Agent', 'bob@t2.test', 'x', 'active')");
$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name) VALUES (100, 1, 'Carla', 'Contact')");
$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name) VALUES (200, 2, 'Derek', 'Contact')");

$activityService = new ActivityService($pdo);

// --- Call activity can be created --------------------------------------
$callResult = $activityService->createActivity(1, [
    'contact_id'    => 100,
    'activity_type' => 'call',
    'notes'         => 'Discussed renewal timeline.',
    'outcome'       => 'follow-up required',
], 10);
check('a call activity can be created successfully', $callResult['success'] === true);
check('the created call activity has activity_type "call"', ($callResult['activity']['activity_type'] ?? null) === 'call');

// --- Meeting activity can be created ------------------------------------
$meetingResult = $activityService->createActivity(1, [
    'contact_id'    => 100,
    'activity_type' => 'meeting',
    'notes'         => 'Onsite demo.',
    'outcome'       => 'interested',
], 10);
check('a meeting activity can be created successfully', $meetingResult['success'] === true);
check('the created meeting activity has activity_type "meeting"', ($meetingResult['activity']['activity_type'] ?? null) === 'meeting');

// --- Activity type validation --------------------------------------------
$invalidType = $activityService->createActivity(1, ['contact_id' => 100, 'activity_type' => 'email'], 10);
check('activity type validation rejects an invalid value', $invalidType['success'] === false);

$emptyType = $activityService->createActivity(1, ['contact_id' => 100, 'activity_type' => ''], 10);
check('activity type validation rejects an empty value', $emptyType['success'] === false);

$missingType = $activityService->createActivity(1, ['contact_id' => 100], 10);
check('activity type validation rejects a missing value', $missingType['success'] === false);

// --- Contact ID required / valid / invalid / cross-tenant ----------------
$missingContact = $activityService->createActivity(1, ['activity_type' => 'call'], 10);
check('contact ID is required', $missingContact['success'] === false);

$validContact = $activityService->createActivity(1, ['contact_id' => 100, 'activity_type' => 'call'], 10);
check('a valid, same-tenant contact can be linked', $validContact['success'] === true);

$nonexistentContact = $activityService->createActivity(1, ['contact_id' => 9999, 'activity_type' => 'call'], 10);
check('a nonexistent contact is rejected', $nonexistentContact['success'] === false);

$crossTenantContact = $activityService->createActivity(1, ['contact_id' => 200, 'activity_type' => 'call'], 10);
check('a cross-tenant contact is rejected', $crossTenantContact['success'] === false);

// --- Tenant ID comes from the caller-supplied (session-derived) value ----
check('the created activity is stamped with the tenant it was created under', ($callResult['activity']['tenant_id'] ?? null) === 1);

// --- User/agent correctly recorded ----------------------------------------
check('the authenticated user/agent is correctly recorded on the activity', ($callResult['activity']['user_id'] ?? null) === 10);
check('the logged-by user\'s name is joined in for display', ($callResult['activity']['logged_by_name'] ?? null) === 'Alice Agent');

// --- Notes / outcome / timestamp persisted --------------------------------
check('notes are saved', ($callResult['activity']['notes'] ?? null) === 'Discussed renewal timeline.');
check('outcome is saved', ($callResult['activity']['outcome'] ?? null) === 'follow-up required');
check('created timestamp is saved', !empty($callResult['activity']['created_at']));

// An activity may still be created with no notes/outcome — neither is mandatory.
$minimalActivity = $activityService->createActivity(1, ['contact_id' => 100, 'activity_type' => 'call'], 10);
check('an activity can be created without notes/outcome (neither is mandatory)', $minimalActivity['success'] === true);

// --- Final Fix: actor/user tenant isolation on the write path --------------
// Tenant 1 (contact 100 belongs to tenant 1) attempts to log an activity
// using tenant 2's user (id 20) as the actor.
$countBeforeCrossTenantActor = (int) $pdo->query('SELECT COUNT(*) AS c FROM activities')->fetch()['c'];
$crossTenantActor = $activityService->createActivity(1, [
    'contact_id'    => 100,
    'activity_type' => 'call',
], 20);
check('activity creation is rejected when the actor/user belongs to a different tenant', $crossTenantActor['success'] === false);
$countAfterCrossTenantActor = (int) $pdo->query('SELECT COUNT(*) AS c FROM activities')->fetch()['c'];
check('no activity row is inserted for the rejected cross-tenant-actor attempt', $countAfterCrossTenantActor === $countBeforeCrossTenantActor);

$nonexistentActor = $activityService->createActivity(1, ['contact_id' => 100, 'activity_type' => 'call'], 999999);
check('activity creation is rejected when the actor/user does not exist', $nonexistentActor['success'] === false);

// Same-tenant case must still work: Tenant 1 user + Tenant 1 contact.
$sameTenantActor = $activityService->createActivity(1, [
    'contact_id'    => 100,
    'activity_type' => 'call',
    'notes'         => 'Confirmed same-tenant actor still works.',
], 10);
check('activity creation still succeeds for Tenant A user + Tenant A contact', $sameTenantActor['success'] === true);
check('the activity created by the valid same-tenant actor records that user', ($sameTenantActor['activity']['user_id'] ?? null) === 10);

// --- Tenant isolation on read paths ----------------------------------------
$tenant2Activity = $activityService->createActivity(2, ['contact_id' => 200, 'activity_type' => 'meeting'], 20);
check('cross-tenant fixture setup succeeded for the isolation check below', $tenant2Activity['success'] === true);

$tenant2ActivityId = (int) $tenant2Activity['activity']['id'];
$crossTenantRead = $activityService->getActivity($tenant2ActivityId, 1);
check('a tenant 2 activity cannot be read via tenant 1\'s service call', $crossTenantRead['success'] === false);

$ownTenantRead = $activityService->getActivity($tenant2ActivityId, 2);
check('a tenant 2 activity can be read via tenant 2\'s own service call', $ownTenantRead['success'] === true);

// --- Contact-scoped activity history is tenant-safe ------------------------
$contactHistory = $activityService->getActivitiesForContact(100, 1);
check('getActivitiesForContact returns only activities for that contact/tenant', $contactHistory['success'] === true && count($contactHistory['activities']) > 0);
check('getActivitiesForContact activities are all tenant 1', count(array_filter($contactHistory['activities'], fn($a) => (int) $a['tenant_id'] !== 1)) === 0);

$crossTenantContactHistory = $activityService->getActivitiesForContact(200, 1);
check('a tenant 2 contact\'s activity history cannot be read via tenant 1', $crossTenantContactHistory['success'] === false);

echo "\n";
if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All tests PASSED\n";
