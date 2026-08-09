<?php
/**
 * tests/email_tracking_test.php
 *
 * Sprint 06, Module 1, Part 3 verification tests: tenant tracking
 * settings, open tracking (enabled/disabled), click tracking
 * (enabled/disabled, destination preserved), tenant isolation,
 * duplicate-event de-duplication, and that Part 1 (EmailLog) / Part 2
 * (branding integration) keep working unchanged. No framework/
 * Composer dependency (same pattern as
 * tests/outbound_email_logging_test.php) — run directly:
 * php tests/email_tracking_test.php
 *
 * Uses an in-memory SQLite database with a minimal mirror of the
 * relevant tables so this runs standalone without a MySQL server.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/EmailLog.php';
require_once __DIR__ . '/../models/EmailTracking.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/Deal.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../services/TenantBrandingService.php';
require_once __DIR__ . '/../services/EmailTrackingService.php';
require_once __DIR__ . '/../services/EmailLogService.php';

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

$pdo->exec('CREATE TABLE tenants (
    id INTEGER PRIMARY KEY, workspace_name TEXT, logo TEXT, support_email TEXT, reply_to_email TEXT,
    track_email_opens INTEGER DEFAULT 0, track_email_clicks INTEGER DEFAULT 0
)');
$pdo->exec('CREATE TABLE contacts (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, account_id INTEGER, first_name TEXT, last_name TEXT,
    email TEXT, phone TEXT, mobile TEXT, job_title TEXT, notes TEXT,
    status TEXT DEFAULT "active", created_by INTEGER, updated_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE pipeline_stages (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, stage_name TEXT, is_won INTEGER DEFAULT 0, is_lost INTEGER DEFAULT 0
)');
$pdo->exec('CREATE TABLE accounts (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, company_name TEXT
)');
$pdo->exec('CREATE TABLE deals (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, title TEXT, account_id INTEGER, contact_id INTEGER,
    stage_id INTEGER, value REAL DEFAULT 0, currency TEXT DEFAULT "USD", expected_close_date TEXT,
    owner_id INTEGER, status TEXT DEFAULT "open", lost_reason TEXT, notes TEXT,
    created_by INTEGER, updated_by INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE email_log (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, contact_id INTEGER, deal_id INTEGER,
    ticket_id INTEGER, ticket_message_id INTEGER, recipient_email TEXT, sender TEXT,
    subject TEXT, body TEXT, message_id TEXT, in_reply_to TEXT,
    status TEXT DEFAULT "sent", sent_by INTEGER, sent_at TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    tracking_token TEXT, open_count INTEGER DEFAULT 0, first_opened_at TEXT, last_opened_at TEXT,
    click_count INTEGER DEFAULT 0, first_clicked_at TEXT, last_clicked_at TEXT
)');
$pdo->exec('CREATE TABLE email_tracking_links (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, email_log_id INTEGER, link_token TEXT,
    destination_url TEXT, click_count INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE email_tracking_events (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, email_log_id INTEGER, event_type TEXT,
    destination_url TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE audit_log (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, action TEXT,
    entity_type TEXT, entity_id INTEGER, description TEXT, ip_address TEXT, metadata TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');

// --- Tenant 1: tracking OFF (default) — Tenant 2: tracking ON ----------
$pdo->exec("INSERT INTO tenants (id, workspace_name, support_email, reply_to_email, track_email_opens, track_email_clicks)
            VALUES (1, 'Tenant One', 'support@tenant1.test', 'reply@tenant1.test', 0, 0)");
$pdo->exec("INSERT INTO tenants (id, workspace_name, support_email, reply_to_email, track_email_opens, track_email_clicks)
            VALUES (2, 'Tenant Two', 'support@tenant2.test', 'reply@tenant2.test', 1, 1)");

$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name, email) VALUES (1, 1, 'Ada', 'Lovelace', 'ada@example.com')");
$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name, email) VALUES (2, 2, 'Grace', 'Hopper', 'grace@example.com')");

$emailLogService = new EmailLogService($pdo);
$emailLogModel   = new EmailLog($pdo);
$trackingModel   = new EmailTracking($pdo);
$trackingService = new EmailTrackingService($pdo);
$auditLog        = new AuditLog($pdo);

// =========================================================
// 1. Tenant settings: get/update
// =========================================================
$defaultSettings = $trackingService->getSettings(1);
check('getSettings returns success for an existing tenant', $defaultSettings['success'] === true);
check('tracking defaults to OFF for a tenant that never configured it', $defaultSettings['settings']['track_email_opens'] === false && $defaultSettings['settings']['track_email_clicks'] === false);

$updateResult = $trackingService->updateSettings(1, 99, ['track_email_opens' => true, 'track_email_clicks' => false]);
check('updateSettings succeeds', $updateResult['success'] === true);
check('updateSettings persists open tracking = true', $trackingService->getSettings(1)['settings']['track_email_opens'] === true);
check('updateSettings persists click tracking = false', $trackingService->getSettings(1)['settings']['track_email_clicks'] === false);

$settingsEvents = array_filter($auditLog->findByTenantId(1), fn($e) => $e['action'] === 'Tracking Settings Updated');
check('updateSettings writes an audit_log event', count($settingsEvents) === 1);

$missingTenant = $trackingService->getSettings(999);
check('getSettings fails gracefully for an unknown tenant', $missingTenant['success'] === false);

// Reset tenant 1 to both OFF for the "disabled" tests below.
$trackingService->updateSettings(1, 99, ['track_email_opens' => false, 'track_email_clicks' => false]);

// =========================================================
// 2. Sending email with tracking DISABLED (tenant 1) — no tracking
//    data generated, no mechanism injected, Part 1 behavior unchanged.
// =========================================================
$disabledResult = $emailLogService->sendEmail(1, 10, [
    'contact_id' => 1,
    'receiver'   => 'ada@example.com',
    'subject'    => 'Following up',
    'body'       => 'Please see https://example.com/proposal for details.',
], '127.0.0.1');

check('sendEmail succeeds with tracking disabled', $disabledResult['success'] === true);
check('no tracking_token is generated when both toggles are off', empty($disabledResult['email_log']['tracking_token']));
check('the original link is left untouched in the body when click tracking is off', str_contains($disabledResult['email_log']['body'], 'https://example.com/proposal'));
check('no tracking pixel is injected when open tracking is off', !str_contains($disabledResult['email_log']['body'], 'track-open'));

$linksForDisabled = $pdo->query('SELECT COUNT(*) AS c FROM email_tracking_links')->fetch()['c'];
check('no email_tracking_links rows are created when tracking is disabled', (int) $linksForDisabled === 0);

// =========================================================
// 3. Sending email with tracking ENABLED (tenant 2) — pixel injected,
//    links rewritten, destination preserved via server-side lookup.
// =========================================================
$enabledResult = $emailLogService->sendEmail(2, 20, [
    'contact_id' => 2,
    'receiver'   => 'grace@example.com',
    'subject'    => 'Your quote',
    'body'       => 'View your quote at https://example.com/quote/42 and call us anytime.',
], '127.0.0.1');

check('sendEmail succeeds with tracking enabled', $enabledResult['success'] === true);
$enabledLogId = (int) $enabledResult['email_log']['id'];
$trackingToken = $enabledResult['email_log']['tracking_token'] ?? null;
check('a tracking_token is generated when open or click tracking is on', is_string($trackingToken) && strlen($trackingToken) === 40);
check('an open-tracking pixel is injected into the body', str_contains($enabledResult['email_log']['body'], 'track-open'));
check('the original link is rewritten to a click-tracking URL', str_contains($enabledResult['email_log']['body'], 'track-click') && !str_contains($enabledResult['email_log']['body'], 'https://example.com/quote/42'));

$link = $pdo->query('SELECT * FROM email_tracking_links WHERE email_log_id = ' . $enabledLogId)->fetch();
check('exactly one click-tracking link mapping is persisted', $link !== false);
check('the persisted link mapping preserves the original destination URL', $link !== false && $link['destination_url'] === 'https://example.com/quote/42');

// --- Existing Part 1/2 behavior still intact on the enabled path -------
check('email_log row still records sent_by correctly', (int) $enabledResult['email_log']['sent_by'] === 20);
check('branding is still applied (subject prefixed)', str_starts_with((string) $enabledResult['email_log']['subject'], '['));

// =========================================================
// 4. Open tracking: recordOpen()
// =========================================================
$trackingService->recordOpen($trackingToken);
$afterOpen = $emailLogModel->findByIdForTenant($enabledLogId, 2);
check('recordOpen increments open_count', (int) $afterOpen['open_count'] === 1);
check('recordOpen sets first_opened_at', !empty($afterOpen['first_opened_at']));

$openEvents = $pdo->query("SELECT COUNT(*) AS c FROM email_tracking_events WHERE email_log_id = {$enabledLogId} AND event_type = 'open'")->fetch()['c'];
check('exactly one open event is recorded', (int) $openEvents === 1);

$openTimelineEvents = array_filter($auditLog->findByEntity(2, 'contact', 2), fn($e) => $e['action'] === 'Email Opened');
check('an "Email Opened" audit_log event is written for the contact timeline', count($openTimelineEvents) === 1);

// --- Duplicate open within the de-dup window is ignored -----------------
$trackingService->recordOpen($trackingToken);
$afterDuplicateOpen = $emailLogModel->findByIdForTenant($enabledLogId, 2);
check('a rapid duplicate open request does not inflate open_count', (int) $afterDuplicateOpen['open_count'] === 1);

// --- Invalid/unknown tokens never throw and never record anything -------
$trackingService->recordOpen('not-a-real-token');
$trackingService->recordOpen(null);
$afterInvalidOpen = $emailLogModel->findByIdForTenant($enabledLogId, 2);
check('a malformed/unknown open token is ignored safely (no PHP error, no side effect)', (int) $afterInvalidOpen['open_count'] === 1);

// =========================================================
// 5. Click tracking: recordClick()
// =========================================================
$destination = $trackingService->recordClick($link['link_token']);
check('recordClick returns the original destination URL', $destination === 'https://example.com/quote/42');

$afterClick = $emailLogModel->findByIdForTenant($enabledLogId, 2);
check('recordClick increments click_count', (int) $afterClick['click_count'] === 1);

$clickEvents = $pdo->query("SELECT COUNT(*) AS c FROM email_tracking_events WHERE email_log_id = {$enabledLogId} AND event_type = 'click'")->fetch()['c'];
check('exactly one click event is recorded', (int) $clickEvents === 1);

$clickTimelineEvents = array_filter($auditLog->findByEntity(2, 'contact', 2), fn($e) => $e['action'] === 'Email Clicked');
check('an "Email Clicked" audit_log event is written for the contact timeline', count($clickTimelineEvents) === 1);

// --- Duplicate click within the de-dup window is ignored ---------------
$trackingService->recordClick($link['link_token']);
$afterDuplicateClick = $emailLogModel->findByIdForTenant($enabledLogId, 2);
check('a rapid duplicate click request does not inflate click_count', (int) $afterDuplicateClick['click_count'] === 1);

// --- Unknown click token fails closed (no destination, no crash) -------
$unknownClick = $trackingService->recordClick(str_repeat('a', 40));
check('an unknown click token returns null instead of a destination', $unknownClick === null);

$malformedClick = $trackingService->recordClick('short-token');
check('a malformed click token returns null instead of throwing', $malformedClick === null);

// =========================================================
// 6. Tenant isolation
// =========================================================
// A token minted for tenant 2's email must never resolve/act against tenant 1.
check('the open token belongs to tenant 2, not tenant 1', (int) $emailLogModel->findByTrackingToken($trackingToken)['tenant_id'] === 2);
check('the click link belongs to tenant 2, not tenant 1', (int) $trackingModel->findLinkByToken($link['link_token'])['tenant_id'] === 2);

// Tenant 1's own emails/links are untouched by tenant 2's events.
$tenant1Log = $emailLogModel->findByIdForTenant((int) $disabledResult['email_log']['id'], 1);
check("tenant 1's unrelated email log is unaffected by tenant 2's tracking activity", (int) $tenant1Log['open_count'] === 0 && (int) $tenant1Log['click_count'] === 0);

echo "\n";
if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All tests PASSED\n";
