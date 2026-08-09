<?php
/**
 * tests/manual_activity_logging_test.php
 *
 * Sprint 06, Module 3, Part 2 verification tests: Activity Creation &
 * Contact Timeline Integration.
 *
 * Part 1's own creation/validation/actor-isolation tests already live
 * in tests/manual_activity_foundation_test.php and are not repeated
 * here (see FINAL VERIFICATION note there — Part 2 reuses
 * ActivityService::createActivity() unchanged). This file covers what
 * Part 2 actually adds:
 *   - a Call/Meeting activity appears in the Contact's existing
 *     Activity Timeline (ContactService::getActivityTimeline())
 *   - the timeline merges audit_log events and activities rows into
 *     one chronological read, newest first
 *   - cross-tenant contact / invalid activity type are still rejected
 *     at the point Part 2's flow would call into them
 *
 * No framework/Composer dependency, same pattern as
 * tests/manual_activity_foundation_test.php — run directly:
 * php tests/manual_activity_logging_test.php
 *
 * Uses an in-memory SQLite database with a minimal mirror of the
 * relevant tables so this runs standalone without a MySQL server.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Activity.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../services/ActivityService.php';
require_once __DIR__ . '/../services/ContactService.php';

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
$pdo->exec('CREATE TABLE accounts (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, company_name TEXT, industry TEXT,
    website TEXT, phone TEXT, email TEXT, billing_address TEXT, shipping_address TEXT,
    city TEXT, state TEXT, country TEXT, postal_code TEXT, notes TEXT,
    status TEXT DEFAULT "active", created_by INTEGER, updated_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE contacts (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, account_id INTEGER, first_name TEXT, last_name TEXT,
    email TEXT, phone TEXT, mobile TEXT, job_title TEXT, notes TEXT,
    status TEXT DEFAULT "active", created_by INTEGER, updated_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE audit_log (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, action TEXT,
    entity_type TEXT, entity_id INTEGER, description TEXT, ip_address TEXT, metadata TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE activities (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, contact_id INTEGER, user_id INTEGER,
    activity_type TEXT, notes TEXT, outcome TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');

// --- Fixtures: two tenants, each with a user and a contact --------------
$pdo->exec("INSERT INTO tenants (id, workspace_name) VALUES (1, 'Tenant One')");
$pdo->exec("INSERT INTO tenants (id, workspace_name) VALUES (2, 'Tenant Two')");
$pdo->exec("INSERT INTO users (id, tenant_id, name, email, password, status) VALUES (10, 1, 'Alice Agent', 'alice@t1.test', 'x', 'active')");
$pdo->exec("INSERT INTO users (id, tenant_id, name, email, password, status) VALUES (20, 2, 'Bob Agent', 'bob@t2.test', 'x', 'active')");
$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name) VALUES (100, 1, 'Carla', 'Contact')");
$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name) VALUES (200, 2, 'Derek', 'Contact')");

$activityService = new ActivityService($pdo);
$contactService  = new ContactService($pdo);

// --- Pre-existing audit event on the contact (Contact Created), so the
// merge has something from each source to combine ------------------------
$auditLog = new AuditLog($pdo);
$auditLog->record(1, 10, 'Contact Created', 'Carla Contact was created.', 'contact', 100, null, null);

// --- 1/2: Create Call / Meeting against a valid contact -------------------
$callResult = $activityService->createActivity(1, [
    'contact_id'    => 100,
    'activity_type' => 'call',
    'notes'         => 'Customer requested a follow-up.',
    'outcome'       => 'Interested',
], 10);
check('Create Call against valid contact succeeds', $callResult['success'] === true);

$meetingResult = $activityService->createActivity(1, [
    'contact_id'    => 100,
    'activity_type' => 'meeting',
    'notes'         => 'Product discussion completed.',
    'outcome'       => 'Follow-up required',
], 10);
check('Create Meeting against valid contact succeeds', $meetingResult['success'] === true);

// --- 3/4: Notes/outcome saved (already covered at the model level in
// Part 1's tests; re-confirmed here on the values used by the timeline) ---
check('Notes saved on the created call activity', $callResult['activity']['notes'] === 'Customer requested a follow-up.');
check('Outcome saved on the created call activity', $callResult['activity']['outcome'] === 'Interested');

// --- 5: Activity appears for the correct contact only ---------------------
$timeline = $contactService->getActivityTimeline(100, 1);
check('Timeline loads successfully for the contact both activities belong to', $timeline['success'] === true);
$actions = array_column($timeline['timeline'], 'action');
check('Call Logged entry appears in Contact 100\'s timeline', in_array('Call Logged', $actions, true));
check('Meeting Logged entry appears in Contact 100\'s timeline', in_array('Meeting Logged', $actions, true));

$otherContactTimeline = $contactService->getActivityTimeline(200, 2);
check('A different tenant/contact\'s timeline does not see Contact 100\'s activities', $otherContactTimeline['success'] === true && count($otherContactTimeline['timeline']) === 0);

// --- 6: Timeline shows activity type, notes, outcome, agent, date/time ----
$callEntry = null;
foreach ($timeline['timeline'] as $event) {
    if ($event['action'] === 'Call Logged') {
        $callEntry = $event;
        break;
    }
}
check('Call timeline entry is present', $callEntry !== null);
check('Call timeline entry description includes the outcome', $callEntry !== null && str_contains($callEntry['description'], 'Outcome: Interested'));
check('Call timeline entry description includes the notes', $callEntry !== null && str_contains($callEntry['description'], 'Notes: Customer requested a follow-up.'));
check('Call timeline entry shows the logging agent\'s name', $callEntry !== null && $callEntry['actor_name'] === 'Alice Agent');
check('Call timeline entry has a created_at timestamp', $callEntry !== null && !empty($callEntry['created_at']));

// --- 7: Chronological ordering (newest first, merged across both sources) -
$timestamps = array_column($timeline['timeline'], 'created_at');
$sorted = $timestamps;
rsort($sorted);
check('Merged timeline (audit_log + activities) is in chronological (newest-first) order', $timestamps === $sorted);
check('The merged timeline includes both the audit event and the two activities', count($timeline['timeline']) === 3);

// --- 8: Cross-tenant contact rejected --------------------------------------
$crossTenant = $activityService->createActivity(2, [
    'contact_id'    => 100, // belongs to tenant 1
    'activity_type' => 'call',
], 20);
check('Creating an activity against another tenant\'s contact is rejected', $crossTenant['success'] === false);

// --- 9: Unauthorized (no/invalid actor) request rejected -------------------
$noActor = $activityService->createActivity(1, ['contact_id' => 100, 'activity_type' => 'call'], null);
check('Creating an activity with no authenticated actor is rejected', $noActor['success'] === false);

$unknownActor = $activityService->createActivity(1, ['contact_id' => 100, 'activity_type' => 'call'], 999999);
check('Creating an activity with a nonexistent actor is rejected', $unknownActor['success'] === false);

// --- 10: Invalid activity type rejected -------------------------------------
$invalidType = $activityService->createActivity(1, ['contact_id' => 100, 'activity_type' => 'email'], 10);
check('Creating an activity with an invalid activity_type is rejected', $invalidType['success'] === false);

// --- Tenant isolation on the timeline read path itself ----------------------
$crossTimelineRead = $contactService->getActivityTimeline(100, 2);
check('A tenant 2 caller cannot read tenant 1\'s contact timeline', $crossTimelineRead['success'] === false);

// --- Sprint 06, Module 3, Part 3 — Tenant ID spoofing is structurally
// impossible: ActivityService::createActivity()'s $tenantId always comes
// from a separate, explicit parameter (which ActivityController sources
// from Session::tenantId(), never client input — see extractFields()),
// not from $data. Simulating a client that tries to smuggle a spoofed
// tenant_id inside the data payload proves it has no effect: the activity
// is still stamped with, and validated against, the real caller-supplied
// $tenantId only. -----------------------------------------------------------
$spoofAttempt = $activityService->createActivity(1, [
    'contact_id'    => 100,
    'activity_type' => 'call',
    'notes'         => 'Attempted tenant spoof.',
    'tenant_id'     => 2, // ignored — not a field ActivityService/Activity read from $data
], 10);
check('A spoofed tenant_id inside the data payload is ignored', $spoofAttempt['success'] === true);
check('The activity is stamped with the real caller-supplied tenant, not the spoofed one', ((int) $spoofAttempt['activity']['tenant_id']) === 1);

echo "\n";
if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All tests PASSED\n";
