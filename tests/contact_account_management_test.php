<?php
/**
 * tests/contact_account_management_test.php
 *
 * Sprint 02, Module 3 (CRM-2.1) Part 1 verification tests: CRUD,
 * tenant isolation, cross-tenant access prevention, account/contact
 * relationship integrity, and audit logging. No framework/Composer
 * dependency (same pattern as tests/rbac_isolation_test.php) — run
 * directly: php tests/contact_account_management_test.php
 *
 * Uses an in-memory SQLite database with a minimal mirror of the
 * relevant tables so this runs standalone without a MySQL server.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../services/AccountService.php';
require_once __DIR__ . '/../services/ContactService.php';
require_once __DIR__ . '/../core/Validator.php';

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

$accountService = new AccountService($pdo);
$contactService = new ContactService($pdo);

// --- Account CRUD (tenant 1) ---
$create = $accountService->createAccount(1, ['company_name' => 'Acme Corp', 'email' => 'billing@acme.com'], 10);
check('Account creation succeeds', $create['success'] === true);
$accountId = $create['account']['id'] ?? null;
check('Created account is returned with an id', $accountId !== null);
check('Created account is tenant-scoped', ((int) $create['account']['tenant_id']) === 1);

$otherTenantAccount = $accountService->createAccount(2, ['company_name' => 'Globex Inc'], 20);
$otherAccountId = $otherTenantAccount['account']['id'];

// --- Tenant isolation: tenant 2 cannot read/update/delete tenant 1's account ---
$crossRead = $accountService->getAccount((int) $accountId, 2);
check('Cross-tenant account read is denied', $crossRead['success'] === false);

$crossUpdate = $accountService->updateAccount((int) $accountId, 2, ['company_name' => 'Hijacked'], 20);
check('Cross-tenant account update is denied', $crossUpdate['success'] === false);

$crossDelete = $accountService->deleteAccount((int) $accountId, 2, 20);
check('Cross-tenant account delete is denied', $crossDelete['success'] === false);

$sameTenantRead = $accountService->getAccount((int) $accountId, 1);
check('Same-tenant account read succeeds', $sameTenantRead['success'] === true);

// --- Account list is tenant-scoped ---
$list = $accountService->listAccounts(1, 1, 25, null, null);
check('Tenant 1 account list excludes tenant 2 rows', count($list['accounts']) === 1);
check('Tenant 1 account list total is correct', $list['total'] === 1);

$list2 = $accountService->listAccounts(2, 1, 25, null, null);
check('Tenant 2 account list only sees its own account', count($list2['accounts']) === 1 && $list2['accounts'][0]['id'] == $otherAccountId);

// --- Account update ---
$update = $accountService->updateAccount((int) $accountId, 1, ['industry' => 'Manufacturing'], 10);
check('Account update succeeds', $update['success'] === true && $update['account']['industry'] === 'Manufacturing');

// --- Contact CRUD + relationship validation ---
$contactCreate = $contactService->createContact(1, ['first_name' => 'Jane', 'last_name' => 'Doe', 'account_id' => $accountId], 10);
check('Contact creation succeeds', $contactCreate['success'] === true);
$contactId = $contactCreate['contact']['id'] ?? null;

$crossTenantLink = $contactService->createContact(2, ['first_name' => 'Bad', 'last_name' => 'Link', 'account_id' => $accountId], 20);
check('Contact cannot link to another tenant\'s account', $crossTenantLink['success'] === false);

$standalone = $contactService->createContact(1, ['first_name' => 'Solo', 'last_name' => 'Person'], 10);
check('Contact can be created without an account (standalone)', $standalone['success'] === true && $standalone['contact']['account_id'] === null);

// --- Relationship retrieval ---
$accountDetail = $accountService->getAccount((int) $accountId, 1);
check('Account detail includes its contacts', count($accountDetail['account']['contacts']) === 1 && $accountDetail['account']['contacts'][0]['id'] == $contactId);

$contactDetail = $contactService->getContact((int) $contactId, 1);
check('Contact detail includes its parent account', $contactDetail['contact']['account']['id'] == $accountId);

// --- Contact tenant isolation ---
$crossContactRead = $contactService->getContact((int) $contactId, 2);
check('Cross-tenant contact read is denied', $crossContactRead['success'] === false);

// --- Contact list filtered by account, tenant-scoped ---
$contactsForAccount = $contactService->listContacts(1, 1, 25, null, null, (int) $accountId);
check('Contact list filters by account_id', count($contactsForAccount['contacts']) === 1);

// --- Business rule (Sprint 02, Module 3 / CRM-2.1 Part 3): an account
// with linked contacts cannot be deleted outright ---
$blockedDelete = $accountService->deleteAccount((int) $accountId, 1, 10);
check('Account delete is blocked while contacts are linked', $blockedDelete['success'] === false);

$contactStillLinked = $contactService->getContact((int) $contactId, 1);
check('Contact survives the blocked account deletion', $contactStillLinked['success'] === true);

// Unlink the contact, then deletion succeeds and is audit-logged.
$contactService->updateContact((int) $contactId, 1, ['account_id' => null], 10);
$finalDelete = $accountService->deleteAccount((int) $accountId, 1, 10);
check('Account delete succeeds once contacts are unlinked', $finalDelete['success'] === true);

// --- Audit logging integration (reuses existing AuditLog model, no second mechanism) ---
$auditModel = new AuditLog($pdo);
$logs = $auditModel->findByTenantId(1);
$actions = array_column($logs, 'action');
check('Audit log recorded Account Created', in_array('Account Created', $actions, true));
check('Audit log recorded Contact Created', in_array('Contact Created', $actions, true));
check('Audit log recorded Account Deleted', in_array('Account Deleted', $actions, true));
check('Audit log recorded Relationship Removed', in_array('Relationship Removed', $actions, true));
check('Audit log entries are tenant-scoped (no tenant 2 leakage)', count(array_filter($logs, fn($l) => (int) $l['tenant_id'] !== 1)) === 0);

// --- Duplicate detection (Sprint 02, Module 3 / CRM-2.1 Part 3) ---
$dupAccount1 = $accountService->createAccount(1, ['company_name' => 'Initech LLC', 'website' => 'https://initech.example.com'], 10);
check('First Initech account creation succeeds', $dupAccount1['success'] === true);

$dupAccount2 = $accountService->createAccount(1, ['company_name' => 'Initech LLC', 'website' => 'https://other.example.com'], 10);
check('Duplicate company name is detected before saving', $dupAccount2['success'] === false && ($dupAccount2['duplicate'] ?? false) === true);

$dupAccount2Override = $accountService->createAccount(1, ['company_name' => 'Initech LLC', 'website' => 'https://other.example.com'], 10, true);
check('Duplicate override creates the account anyway', $dupAccount2Override['success'] === true);

// Tenant 2 has never had an "Initech LLC" account, so this must succeed —
// proof duplicate detection never crosses the tenant boundary (unlike the
// pre-existing tenant-2 "Globex Inc" fixture created near the top of this
// file, which would be a legitimate intra-tenant match for tenant 2 only).
$dupAccountOtherTenant = $accountService->createAccount(2, ['company_name' => 'Initech LLC'], 20);
check('Duplicate detection never crosses tenants', $dupAccountOtherTenant['success'] === true);

$dupContact1 = $contactService->createContact(1, ['first_name' => 'Dup', 'last_name' => 'Tester', 'email' => 'dup@example.com'], 10);
check('First duplicate-test contact creation succeeds', $dupContact1['success'] === true);

$dupContact2 = $contactService->createContact(1, ['first_name' => 'Someone', 'last_name' => 'Else', 'email' => 'dup@example.com'], 10);
check('Duplicate contact email is detected before saving', $dupContact2['success'] === false && ($dupContact2['duplicate'] ?? false) === true);

$logsAfterDup = $auditModel->findByTenantId(1);
$actionsAfterDup = array_column($logsAfterDup, 'action');
check('Audit log recorded Duplicate Detected', in_array('Duplicate Detected', $actionsAfterDup, true));
check('Audit log recorded Duplicate Override', in_array('Duplicate Override', $actionsAfterDup, true));

// --- Validator helper (reusable across future modules) ---
check('Validator::required rejects empty value', Validator::required('', 'Company name', 2) !== null);
check('Validator::required accepts valid value', Validator::required('Acme', 'Company name', 2) === null);
check('Validator::optionalEmail rejects invalid email', Validator::optionalEmail('not-an-email', 'Email') !== null);
check('Validator::optionalEmail accepts empty (optional)', Validator::optionalEmail('', 'Email') === null);
check('Validator::optionalEmail accepts valid email', Validator::optionalEmail('a@b.com', 'Email') === null);
check('Validator::optionalPhone rejects too-short value', Validator::optionalPhone('123', 'Phone') !== null);
check('Validator::optionalPhone accepts valid value', Validator::optionalPhone('+1 (555) 123-4567', 'Phone') === null);
check('Validator::inEnum rejects invalid status', Validator::inEnum('bogus', 'Status', ['active', 'inactive']) !== null);

echo "\n" . ($failures === 0 ? "ALL TESTS PASSED" : "{$failures} TEST(S) FAILED") . "\n";
exit($failures === 0 ? 0 : 1);
