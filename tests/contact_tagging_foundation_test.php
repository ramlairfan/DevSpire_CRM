<?php
/**
 * tests/contact_tagging_foundation_test.php
 *
 * Sprint 03, Module 1 (CRM-2.4) Part 1 verification tests: tag
 * create/list/delete, contact<->tag assign/remove, multi-tag
 * support, duplicate-name and duplicate-relationship prevention,
 * validation, cross-tenant protection, and a Contact CRUD regression
 * smoke check.
 *
 * No framework/Composer dependency (same pattern as
 * tests/task_management_test.php) — run directly:
 * php tests/contact_tagging_foundation_test.php
 *
 * Uses an in-memory SQLite database with a minimal mirror of the
 * relevant tables so this runs standalone without a MySQL server.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tag.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../services/TagService.php';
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
$pdo->exec('PRAGMA foreign_keys = ON');

$pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, workspace_name TEXT)');
$pdo->exec('CREATE TABLE users (
    id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, email TEXT, password TEXT, status TEXT DEFAULT "active",
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$pdo->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY, tenant_id INTEGER, company_name TEXT)');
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

// --- Fixtures: two tenants, each with a contact ------------------------
$pdo->exec("INSERT INTO tenants (id, workspace_name) VALUES (1, 'Tenant One'), (2, 'Tenant Two')");
$pdo->exec("INSERT INTO users (id, tenant_id, name, email, password) VALUES (1, 1, 'Alice', 'alice@one.test', 'x'), (2, 2, 'Bob', 'bob@two.test', 'x')");
$pdo->exec("INSERT INTO contacts (id, tenant_id, first_name, last_name) VALUES (1, 1, 'Jane', 'Doe'), (2, 2, 'John', 'Roe')");

$tagService     = new TagService($pdo);
$contactService = new ContactService($pdo);

// --- POSITIVE ------------------------------------------------------------

// Create tag
$result = $tagService->createTag(1, 'VIP', 1);
check('Create tag succeeds', $result['success'] === true);
check('Created tag has an id', isset($result['tag']['id']));
$vipTagId = (int) $result['tag']['id'];

// List tenant tags
$result = $tagService->createTag(1, 'Newsletter', 1);
$newsletterTagId = (int) $result['tag']['id'];
$list = $tagService->listTags(1);
check('List tenant tags returns both tags', count($list['tags']) === 2);

// Assign tag to contact
$result = $tagService->assignTag(1, $vipTagId, 1, 1);
check('Assign tag to contact succeeds', $result['success'] === true);

// Assign multiple tags to one contact
$result = $tagService->assignTag(1, $newsletterTagId, 1, 1);
check('Assign second tag to same contact succeeds', $result['success'] === true);

// Retrieve contact tags
$result = $tagService->getContactTags(1, 1);
check('Contact has both tags assigned', count($result['tags']) === 2);

// Remove tag
$result = $tagService->removeTag(1, $newsletterTagId, 1, 1);
check('Remove tag from contact succeeds', $result['success'] === true);
$result = $tagService->getContactTags(1, 1);
check('Contact now has one tag after removal', count($result['tags']) === 1);

// Delete tag
$result = $tagService->deleteTag($newsletterTagId, 1, 1);
check('Delete tag succeeds', $result['success'] === true);
$list = $tagService->listTags(1);
check('Deleted tag no longer listed', count($list['tags']) === 1);

// --- NEGATIVE --------------------------------------------------------------

// Empty tag rejected
$result = $tagService->createTag(1, '   ', 1);
check('Empty/whitespace-only tag name rejected', $result['success'] === false);

// Duplicate tag rejected
$result = $tagService->createTag(1, 'VIP', 1);
check('Duplicate tag name within tenant rejected', $result['success'] === false);

// Duplicate tag rejected case-insensitively
$result = $tagService->createTag(1, 'vip', 1);
check('Duplicate tag name (case-insensitive) rejected', $result['success'] === false);

// Invalid contact rejected
$result = $tagService->assignTag(9999, $vipTagId, 1, 1);
check('Assign to invalid contact rejected', $result['success'] === false && $result['message'] === 'Contact not found.');

// Invalid tag rejected
$result = $tagService->assignTag(1, 9999, 1, 1);
check('Assign invalid tag rejected', $result['success'] === false && $result['message'] === 'Tag not found.');

// Cross-tenant tag rejected (tenant 2 tries to use tenant 1's tag)
$result = $tagService->assignTag(2, $vipTagId, 2, 2);
check('Cross-tenant tag assignment rejected', $result['success'] === false && $result['message'] === 'Tag not found.');

// Cross-tenant contact rejected (tenant 2 tries to tag tenant 1's contact)
$resultTag2 = $tagService->createTag(2, 'Priority', 2);
$priorityTagId = (int) $resultTag2['tag']['id'];
$result = $tagService->assignTag(1, $priorityTagId, 2, 2);
check('Cross-tenant contact assignment rejected', $result['success'] === false && $result['message'] === 'Contact not found.');

// Cross-tenant assignment: tenant 1 cannot see/delete tenant 2's tag
$result = $tagService->deleteTag($priorityTagId, 1, 1);
check('Cross-tenant tag deletion rejected', $result['success'] === false && $result['message'] === 'Tag not found.');

// Duplicate contact/tag relationship prevented
$result = $tagService->assignTag(1, $vipTagId, 1, 1);
check('Re-assigning the same tag to the same contact is rejected', $result['success'] === false);

// Tenant isolation on listing
$list1 = $tagService->listTags(1);
$list2 = $tagService->listTags(2);
$names1 = array_column($list1['tags'], 'name');
$names2 = array_column($list2['tags'], 'name');
check('Tenant 1 tag list does not include tenant 2 tags', !in_array('Priority', $names1, true));
check('Tenant 2 tag list does not include tenant 1 tags', !in_array('VIP', $names2, true));

// --- REGRESSION --------------------------------------------------------

// Existing Contact CRUD still works
$result = $contactService->createContact(1, ['first_name' => 'New', 'last_name' => 'Person', 'email' => 'new@one.test'], 1);
check('Regression: Contact creation still works', $result['success'] === true);

$result = $contactService->getContact(1, 1);
check('Regression: Contact retrieval still works', $result['success'] === true && $result['contact']['first_name'] === 'Jane');

$result = $contactService->updateContact(1, 1, ['job_title' => 'Manager'], 1);
check('Regression: Contact update still works', $result['success'] === true);

// Tenant isolation on contacts unaffected
$result = $contactService->getContact(1, 2);
check('Regression: Tenant isolation on contacts still enforced', $result['success'] === false);

echo "\n";
if ($failures === 0) {
    echo "ALL TESTS PASSED\n";
    exit(0);
}

echo "{$failures} TEST(S) FAILED\n";
exit(1);
