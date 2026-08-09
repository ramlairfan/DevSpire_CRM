<?php
/**
 * tests/outbound_email_logging_test.php
 *
 * Sprint 06, Module 1, Part 1 verification tests: email_log
 * create/read, contact/deal relationship validation, tenant
 * isolation, and Activity Timeline integration (an "Email Sent"
 * audit_log row is written for the linked contact/deal). No
 * framework/Composer dependency (same pattern as
 * tests/contact_account_management_test.php) — run directly:
 * php tests/outbound_email_logging_test.php
 *
 * Uses an in-memory SQLite database with a minimal mirror of the
 * relevant tables so this runs standalone without a MySQL server.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/EmailLog.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/Deal.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../services/TenantBrandingService.php';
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
$pdo->exec('CREATE TABLE audit_log (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, action TEXT,
    entity_type TEXT, entity_id INTEGER, description TEXT, ip_address TEXT, metadata TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');

$pdo->exec("INSERT INTO tenants (id, workspace_name, support_email, reply_to_email) VALUES (1, 'Tenant One', 'support@tenant1.test', 'reply@tenant1.test')");
$pdo->exec("INSERT INTO tenants (id, workspace_name, support_email, reply_to_email) VALUES (2, 'Tenant Two', 'support@tenant2.test', 'reply@tenant2.test')");

$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name, email) VALUES (1, 1, 'Ada', 'Lovelace', 'ada@example.com')");
$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name, email) VALUES (2, 2, 'Grace', 'Hopper', 'grace@example.com')");

$pdo->exec("INSERT INTO pipeline_stages (id, tenant_id, stage_name) VALUES (1, 1, 'Negotiation')");
$pdo->exec("INSERT INTO deals (id, tenant_id, title, stage_id) VALUES (1, 1, 'Acme Renewal', 1)");

$emailLogService = new EmailLogService($pdo);

// --- Send + log an email against a contact (tenant 1) -----------------
$result = $emailLogService->sendEmail(1, 10, [
    'contact_id' => 1,
    'receiver'   => 'ada@example.com',
    'subject'    => 'Following up',
    'body'       => 'Just checking in on the proposal.',
], '127.0.0.1');

check('sendEmail succeeds for a contact in the same tenant', $result['success'] === true);
check('email_log row is returned with status sent', ($result['email_log']['status'] ?? null) === 'sent');
check('email_log row records the acting user as sent_by', (int) ($result['email_log']['sent_by'] ?? 0) === 10);
check('email_log row is tenant-scoped', (int) ($result['email_log']['tenant_id'] ?? 0) === 1);

// --- Timeline integration: an "Email Sent" audit event is written -----
$auditLog = new AuditLog($pdo);
$contactEvents = $auditLog->findByEntity(1, 'contact', 1);
$emailEvent = null;
foreach ($contactEvents as $event) {
    if ($event['action'] === 'Email Sent') {
        $emailEvent = $event;
    }
}
check('an "Email Sent" audit_log event is written for the contact timeline', $emailEvent !== null);
check('the audit event metadata references the logged email', $emailEvent !== null && json_decode($emailEvent['metadata'], true)['receiver'] === 'ada@example.com');

// --- Send + log an email against a deal (tenant 1) ---------------------
$dealResult = $emailLogService->sendEmail(1, 10, [
    'deal_id'  => 1,
    'receiver' => 'buyer@example.com',
    'subject'  => 'Contract attached',
    'body'     => 'Please review the attached contract.',
], '127.0.0.1');

check('sendEmail succeeds for a deal in the same tenant', $dealResult['success'] === true);
$dealEvents = $auditLog->findByEntity(1, 'deal', 1);
$dealEmailEvent = null;
foreach ($dealEvents as $event) {
    if ($event['action'] === 'Email Sent') {
        $dealEmailEvent = $event;
    }
}
check('an "Email Sent" audit_log event is written for the deal timeline', $dealEmailEvent !== null);

// --- Tenant isolation: cannot log email against another tenant's contact
$crossTenant = $emailLogService->sendEmail(1, 10, [
    'contact_id' => 2, // belongs to tenant 2
    'receiver'   => 'grace@example.com',
    'subject'    => 'Hi',
    'body'       => 'Hello',
], '127.0.0.1');
check('sendEmail rejects a contact belonging to a different tenant', $crossTenant['success'] === false);

// --- Validation: at least one of contact_id/deal_id is required --------
$noTarget = $emailLogService->sendEmail(1, 10, [
    'receiver' => 'someone@example.com',
    'subject'  => 'Hi',
    'body'     => 'Hello',
], null);
check('sendEmail rejects a request with neither contact_id nor deal_id', $noTarget['success'] === false);

// --- Validation: invalid receiver email is rejected ---------------------
$badEmail = $emailLogService->sendEmail(1, 10, [
    'contact_id' => 1,
    'receiver'   => 'not-an-email',
    'subject'    => 'Hi',
    'body'       => 'Hello',
], null);
check('sendEmail rejects an invalid receiver address', $badEmail['success'] === false);

// --- Tenant-scoped read: findByContact never crosses tenants -----------
$emailLogModel = new EmailLog($pdo);
$tenant1Emails = $emailLogModel->findByContact(1, 1);
$tenant2Emails = $emailLogModel->findByContact(2, 1); // wrong tenant for contact 1
check('findByContact returns the logged email for the owning tenant', count($tenant1Emails) === 1);
check('findByContact returns nothing when tenant does not match', count($tenant2Emails) === 0);

// --- getContactEmails / getDealEmails wrappers --------------------------
$contactEmailsResult = $emailLogService->getContactEmails(1, 1);
check('getContactEmails returns the logged email', $contactEmailsResult['success'] === true && count($contactEmailsResult['emails']) === 1);

$dealEmailsResult = $emailLogService->getDealEmails(1, 1);
check('getDealEmails returns the logged email', $dealEmailsResult['success'] === true && count($dealEmailsResult['emails']) === 1);

$notFound = $emailLogService->getContactEmails(999, 1);
check('getContactEmails returns not-found for a missing contact', $notFound['success'] === false);

echo "\n";
if ($failures > 0) {
    echo "{$failures} test(s) FAILED\n";
    exit(1);
}
echo "All tests PASSED\n";
