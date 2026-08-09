<?php
/**
 * tests/contact_filtering_segmentation_test.php
 *
 * Sprint 03, Module 1 (CRM-2.4) Part 3 verification tests: tag
 * filtering (single + multi, AND semantics), industry segmentation,
 * region segmentation, combined filters, interaction with existing
 * search/pagination/status behavior, tenant isolation, and a
 * Contact/Tag CRUD regression smoke check.
 *
 * No framework/Composer dependency (same pattern as
 * tests/contact_tagging_foundation_test.php) — run directly:
 * php tests/contact_filtering_segmentation_test.php
 *
 * Uses an in-memory SQLite database with a minimal mirror of the
 * relevant tables so this runs standalone without a MySQL server.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/Tag.php';
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../services/ContactService.php';
require_once __DIR__ . '/../services/TagService.php';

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
$pdo->exec('CREATE TABLE tags (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, name)
)');
$pdo->exec('CREATE TABLE contact_tags (
    contact_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (contact_id, tag_id)
)');
$pdo->exec('CREATE TABLE audit_log (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, action TEXT,
    entity_type TEXT, entity_id INTEGER, description TEXT, ip_address TEXT, metadata TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');

$contactService = new ContactService($pdo);
$tagService     = new TagService($pdo);

// --- Fixtures: two tenants ------------------------------------------------

// Tenant 1: two accounts (Technology/North, Healthcare/South)
$pdo->exec("INSERT INTO accounts (id, tenant_id, company_name, industry, state) VALUES
    (1, 1, 'Acme Tech', 'Technology', 'North'),
    (2, 1, 'Wellness Co', 'Healthcare', 'South')");

// Tenant 1 contacts
$pdo->exec("INSERT INTO contacts (id, tenant_id, account_id, first_name, last_name, email, status) VALUES
    (1, 1, 1, 'Alice',   'Tech',    'alice@acme.test',   'active'),
    (2, 1, 1, 'Bob',     'Tech',    'bob@acme.test',      'active'),
    (3, 1, 2, 'Carol',   'Health',  'carol@wellness.test','inactive'),
    (4, 1, NULL, 'Dave', 'NoAccount','dave@nowhere.test', 'active')");

// Tenant 1 tags
$pdo->exec("INSERT INTO tags (id, tenant_id, name) VALUES (1, 1, 'VIP'), (2, 1, 'Newsletter')");
// Alice: VIP + Newsletter. Bob: VIP only. Carol: Newsletter only. Dave: none.
$pdo->exec("INSERT INTO contact_tags (contact_id, tag_id) VALUES (1, 1), (1, 2), (2, 1), (3, 2)");

// Tenant 2: separate account/contact/tag, used only for isolation checks
$pdo->exec("INSERT INTO accounts (id, tenant_id, company_name, industry, state) VALUES
    (3, 2, 'Other Corp', 'Technology', 'North')");
$pdo->exec("INSERT INTO contacts (id, tenant_id, account_id, first_name, last_name, email, status) VALUES
    (5, 2, 3, 'Eve', 'Other', 'eve@other.test', 'active')");
$pdo->exec("INSERT INTO tags (id, tenant_id, name) VALUES (3, 2, 'VIP')");
$pdo->exec("INSERT INTO contact_tags (contact_id, tag_id) VALUES (5, 3)");

// --- TAG FILTER ------------------------------------------------------------

$r = $contactService->listContacts(1, 1, 25, null, null, null, [1]);
check('Filter by one tag (VIP) returns Alice + Bob only', $r['success']
    && count($r['contacts']) === 2
    && array_diff(array_column($r['contacts'], 'id'), [1, 2]) === []);

$r = $contactService->listContacts(1, 1, 25, null, null, null, [1, 2]);
check('Filter by multiple tags (VIP + Newsletter) uses AND — only Alice matches', $r['success']
    && count($r['contacts']) === 1 && (int) $r['contacts'][0]['id'] === 1);

$r = $contactService->listContacts(1, 1, 25, null, null, null, null);
check('Clearing tag filter (null) returns all 4 tenant-1 contacts', $r['success'] && $r['total'] === 4);

$r = $contactService->listContacts(1, 1, 25, null, null, null, [999999]);
check('Filter by a non-existent tag id returns no matching contacts', $r['success'] && $r['total'] === 0);

// --- INDUSTRY ---------------------------------------------------------------

$r = $contactService->listContacts(1, 1, 25, null, null, null, null, 'Technology');
check('Filter by industry (Technology) returns Alice + Bob', $r['success']
    && count($r['contacts']) === 2
    && array_diff(array_column($r['contacts'], 'id'), [1, 2]) === []);

$r = $contactService->listContacts(1, 1, 25, null, null, null, null, '');
check('Clearing industry filter (empty string) returns all 4 tenant-1 contacts', $r['success'] && $r['total'] === 4);

// --- REGION (accounts.state — see Contact::findByTenantId() docblock) ------

$r = $contactService->listContacts(1, 1, 25, null, null, null, null, null, 'South');
check('Filter by region (South) returns Carol only', $r['success']
    && count($r['contacts']) === 1 && (int) $r['contacts'][0]['id'] === 3);

$r = $contactService->listContacts(1, 1, 25, null, null, null, null, null, '');
check('Clearing region filter (empty string) returns all 4 tenant-1 contacts', $r['success'] && $r['total'] === 4);

$r = $contactService->listContacts(1, 1, 25, null, null, null, null, null, 'Nowhere');
check('Filter by a region no account has returns no contacts (Dave has no account)', $r['success'] && $r['total'] === 0);

// --- STATUS (pre-existing filter — still works alongside the new ones) -----

$r = $contactService->listContacts(1, 1, 25, null, 'inactive', null);
check('Status filter alone still returns only Carol (inactive)', $r['success']
    && count($r['contacts']) === 1 && (int) $r['contacts'][0]['id'] === 3);

// --- COMBINED FILTERS --------------------------------------------------------

$r = $contactService->listContacts(1, 1, 25, null, null, null, [1], 'Technology');
check('Tag + Industry combined: VIP AND Technology returns Alice + Bob', $r['success']
    && count($r['contacts']) === 2);

$r = $contactService->listContacts(1, 1, 25, null, null, null, [2], null, 'South');
check('Tag + Region combined: Newsletter AND South returns Carol only', $r['success']
    && count($r['contacts']) === 1 && (int) $r['contacts'][0]['id'] === 3);

$r = $contactService->listContacts(1, 1, 25, null, 'inactive', null, [2]);
check('Tag + Status combined: Newsletter AND inactive returns Carol only', $r['success']
    && count($r['contacts']) === 1 && (int) $r['contacts'][0]['id'] === 3);

$r = $contactService->listContacts(1, 1, 25, null, 'active', null, null, 'Healthcare', 'South');
check('Industry + Region + Status combined returns no one (Carol is inactive)', $r['success'] && $r['total'] === 0);

$r = $contactService->listContacts(1, 1, 25, null, 'active', null, [2], 'Healthcare', 'South');
check('All filters together (tag+industry+region+status) return empty (Carol is inactive)', $r['success'] && $r['total'] === 0);

$r = $contactService->listContacts(1, 1, 25, null, 'inactive', null, [2], 'Healthcare', 'South');
check('All filters together, consistent values, return exactly Carol', $r['success']
    && count($r['contacts']) === 1 && (int) $r['contacts'][0]['id'] === 3);

// --- FILTERS + EXISTING SEARCH ----------------------------------------------

$r = $contactService->listContacts(1, 1, 25, 'Tech', null, null, [1]);
check('Search + tag filter combine correctly (name search "Tech" + VIP tag)', $r['success']
    && count($r['contacts']) === 2);

$r = $contactService->listContacts(1, 1, 25, 'Carol', null, null, [1]);
check('Search + tag filter correctly exclude non-matches (Carol has no VIP tag)', $r['success'] && $r['total'] === 0);

// --- FILTERS + EXISTING PAGINATION ------------------------------------------

$r = $contactService->listContacts(1, 1, 1, null, null, null); // page 1, per_page 1, no filters
check('Pagination still works with no filters (per_page=1 returns 1 row, total=4)', $r['success']
    && count($r['contacts']) === 1 && $r['total'] === 4);

$r = $contactService->listContacts(1, 1, 1, null, null, null, [1]); // tag filter narrows total too
check('Pagination total reflects the filtered set, not the unfiltered set', $r['success']
    && $r['total'] === 2 && count($r['contacts']) === 1);

// --- FILTER OPTIONS (industry/region dropdown source) -----------------------

$opts = $contactService->getFilterOptions(1);
sort($opts['industries']);
sort($opts['regions']);
check('getFilterOptions returns tenant-1 industries only', $opts['success']
    && $opts['industries'] === ['Healthcare', 'Technology']);
check('getFilterOptions returns tenant-1 regions only', $opts['regions'] === ['North', 'South']);

// --- TENANT ISOLATION ---------------------------------------------------------

$r = $contactService->listContacts(2, 1, 25, null, null, null, [1]); // tenant 2, tenant-1's VIP tag id
check('Tenant A cannot filter using Tenant B\'s tag id (cross-tenant tag id yields no rows)', $r['success'] && $r['total'] === 0);

$r = $contactService->listContacts(1, 1, 25, null, null, null, [3]); // tenant 1, tenant-2's VIP tag id
check('Tenant B cannot filter Tenant A\'s contacts using Tenant B\'s own tag id', $r['success'] && $r['total'] === 0);

$r = $contactService->listContacts(1, 1, 25, null, null, null, null, 'Technology');
check('Tenant A industry filter never returns Tenant B\'s "Other Corp" contact (Eve)', $r['success']
    && array_search(5, array_column($r['contacts'], 'id')) === false);

$r2 = $contactService->listContacts(2, 1, 25, null, null, null);
check('Tenant B contact list never includes Tenant A contacts', $r2['success']
    && count($r2['contacts']) === 1 && (int) $r2['contacts'][0]['id'] === 5);

// --- REGRESSION: Contact CRUD + tagging still work --------------------------

$create = $contactService->createContact(1, [
    'first_name' => 'Frank', 'last_name' => 'New', 'email' => 'frank@new.test', 'status' => 'active',
], null);
check('Regression: Contact creation still works', $create['success']);

$tagResult = $tagService->assignTag($create['contact']['id'], 1, 1, null);
check('Regression: Tag assignment still works', $tagResult['success']);

$r = $contactService->listContacts(1, 1, 25, null, null, null, [1]);
check('Regression: newly tagged contact appears in tag filter results', $r['success']
    && in_array((int) $create['contact']['id'], array_column($r['contacts'], 'id'), true));

$update = $contactService->updateContact($create['contact']['id'], 1, ['status' => 'inactive'], null);
check('Regression: Contact update still works', $update['success']);

$delete = $contactService->deleteContact($create['contact']['id'], 1, null);
check('Regression: Contact delete still works', $delete['success']);

echo "\n";
if ($failures === 0) {
    echo "ALL TESTS PASSED\n";
    exit(0);
}
echo "{$failures} TEST(S) FAILED\n";
exit(1);
