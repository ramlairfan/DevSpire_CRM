# Sprint 02 — Module 3 (CRM-2.1), Part 3 — Change Log

## CRM Integration & Data Quality

Builds on Parts 1 (backend) and 2 (UI) without rewriting either. No
architecture, routing, or folder-structure changes.

---

### Database changes

**One migration, additive only — no tables dropped, no data lost.**
See `database/migrations/009_sprint2_module3_part3_crm_integration.sql`
(idempotent, `IF NOT EXISTS` guards, MySQL 8.0.29+, matching the
convention already used in migration 007). Full SQL reproduced below.

1. `audit_log` gets four new nullable columns (`entity_type`,
   `entity_id`, `ip_address`, `metadata`) plus a
   `(tenant_id, entity_type, entity_id)` index, so the expanded CRM
   audit trail can record which record an event is about. All four
   are nullable — every Sprint 01 call site (`TenantService`, etc.)
   that only ever passed 4 arguments keeps working unchanged.
2. `accounts.website` and `contacts.phone` each get a tenant-scoped
   index, matching the pattern already used for
   `accounts.company_name`/`email` and `contacts.email` in migration
   008, so the new duplicate-detection lookups run efficiently.

No `UNIQUE` constraint was added anywhere — duplicate detection here
is advisory (the user can explicitly "Continue Anyway"), not a
hard database-level rule.

```sql
-- See database/migrations/009_sprint2_module3_part3_crm_integration.sql
-- for the full, commented file. Summary of statements:

ALTER TABLE audit_log
    ADD COLUMN IF NOT EXISTS entity_type VARCHAR(50) DEFAULT NULL AFTER action,
    ADD COLUMN IF NOT EXISTS entity_id INT UNSIGNED DEFAULT NULL AFTER entity_type,
    ADD COLUMN IF NOT EXISTS ip_address VARCHAR(45) DEFAULT NULL AFTER description,
    ADD COLUMN IF NOT EXISTS metadata TEXT DEFAULT NULL AFTER ip_address;

ALTER TABLE audit_log
    ADD INDEX IF NOT EXISTS idx_auditlog_entity (tenant_id, entity_type, entity_id);

ALTER TABLE accounts
    ADD INDEX IF NOT EXISTS idx_accounts_tenant_website (tenant_id, website);

ALTER TABLE contacts
    ADD INDEX IF NOT EXISTS idx_contacts_tenant_phone (tenant_id, phone);
```

`database/database.sql` (the consolidated schema) was updated to
match, so a fresh install and an upgraded install end up identical.

---

### Modified files

- **`models/AuditLog.php`** — `record()` extended with four optional
  trailing parameters (`entityType`, `entityId`, `ipAddress`,
  `metadata`); every existing 4-argument call site is unaffected.
  Added `findByEntity()` — tenant-scoped full history for one record,
  reusable by future modules' "activity history" panels.

- **`models/Account.php`** — added `findByCompanyName()` and
  `findByWebsite()` (tenant-scoped, case-insensitive, optional
  exclude-id for edits, capped at 5 results). `findByWebsite()`
  matches both the normalized value and its trailing-slash variant
  in plain SQL (deliberately avoids MySQL-only `TRIM(...FROM...)` so
  it also runs against the SQLite test suite).

- **`models/Contact.php`** — added `findByEmail()` and `findByPhone()`
  (same shape as above). `findByPhone()` fetches the tenant-scoped,
  non-null-phone candidate set (using the new index) and compares
  digits-only in PHP, rather than relying on MySQL-only
  `REGEXP_REPLACE` — same reasoning: correctness on both MySQL
  (production) and SQLite (the test suite).

- **`services/AccountService.php`** — rewritten with:
  - `findDuplicates()` / `normalizeWebsite()` — the duplicate-check
    step of the required workflow.
  - `createAccount()` / `updateAccount()` — now accept
    `$overrideDuplicate` and `$ipAddress`. Duplicate found + no
    override → returns `{success:false, duplicate:true, duplicates:[...]}`
    and logs **Duplicate Detected**, save is not performed. Override
    → save proceeds and **Duplicate Override** is logged. No
    duplicate → unchanged behavior, now also logs **Account
    Created**/**Account Updated** with `entity_type`/`entity_id`.
  - `deleteAccount()` — **new business rule**: blocks deletion while
    contacts are still linked to the account, returning a clear
    message with the contact count, instead of letting the FK's
    `ON DELETE SET NULL` silently unlink them. **Account Deleted** is
    only logged once deletion actually succeeds.
  - `getAccountStatistics()` — new, small and honest (currently:
    `contacts_count`); an extension point for future modules rather
    than invented placeholder numbers.
  - `getAccount()` unchanged in shape; comment clarifies the Account
    Profile's paginated/searchable Related Contacts table uses
    `ContactService::listContacts()` directly instead.

- **`services/ContactService.php`** — rewritten with the same
  duplicate-detection shape as `AccountService` (`findDuplicates()`,
  override flag, **Duplicate Detected**/**Duplicate Override**
  logging) plus:
  - Relationship validation (already present in Part 1) kept as-is,
    now clearly commented as its own section — still rejects any
    `account_id` that isn't tenant-owned, so cross-tenant linking and
    invalid account references are impossible regardless of what a
    controller passes in.
  - `updateContact()` now logs **Relationship Created** / **Updated**
    / **Removed** whenever `account_id` is part of the update and its
    value actually changes (null → id, id → different id, id → null).
    `createContact()` logs **Relationship Created** when created with
    an `account_id`.
  - `getContactStatistics()` — new, small and honest (`has_account`);
    same extension-point philosophy as the account version.

- **`controllers/AccountController.php`** / **`ContactController.php`**
  — `create()`/`update()` now read an `override_duplicate` flag and
  the client IP (`$_SERVER['REMOTE_ADDR']`, best-effort, never used
  for a security decision) and pass them through; responses use 409
  for duplicate-found and for the "contacts still linked" delete
  block. Added maximum-length validation for every text field,
  matching the exact column widths from migration 008
  (`company_name` 150, `website` 255, `first_name`/`last_name` 100,
  etc.). `viewPage()` on both now also computes and passes
  statistics to the view.

- **`views/accounts/view.php`** — added a contact-count stat pill
  next to the account name; replaced the old unpaginated "Linked
  Contacts" table with a searchable + paginated one
  (`#accountRelatedContacts`, reusing the existing `list-contacts`
  endpoint scoped by `account_id` — no new backend endpoint); added
  the 6 required placeholder cards (Leads, Opportunities, Activities,
  Tasks, Notes, Tickets).

- **`views/contacts/view.php`** — added the 2 placeholder cards Part 3
  requires that Part 2 didn't yet have (Opportunities, Tickets),
  bringing the total to the required 6 (Activities, Notes, Emails,
  Tasks, Opportunities, Tickets).

- **`views/accounts/create.php`** / **`edit.php`**, **`views/contacts/create.php`**
  / **`edit.php`** — each now includes the new
  `views/partials/duplicate_modal.php`.

- **`assets/js/crm.js`** — added `submitEntityForm()` (shared
  create/update submit flow for both forms: normal success/error path
  plus the HTTP 409 duplicate path, which opens the warning dialog
  and, on "Continue Anyway", resubmits with `override_duplicate:
  true`); `initDuplicateModal()` / `openDuplicateModal()`; and
  `initAccountRelatedContacts()` (the searchable/paginated table on
  the Account Profile page). The Account/Contact form submit handlers
  were switched to call `submitEntityForm()` instead of their own
  inline `fetch()`.

- **`tests/contact_account_management_test.php`** — inline SQLite
  schema updated to match migration 009's new `audit_log` columns;
  the account-delete test updated to reflect the new "blocked while
  contacts are linked" business rule (previously asserted the old
  FK-`SET NULL` behavior); added duplicate-detection test coverage
  (company-name match, override, cross-tenant isolation, contact
  email match) and relationship-audit coverage (**Relationship
  Removed**).

### New files

- `database/migrations/009_sprint2_module3_part3_crm_integration.sql`
- `views/partials/duplicate_modal.php`
- `SPRINT02_MODULE3_PART3_CHANGELOG.md` (this file)
- `SPRINT02_MODULE3_PART3_VERIFICATION.md`

### Deleted files

None.

### Routes modified

None — Part 3 adds no new pages or endpoints; every duplicate-check,
statistics, and relationship-audit feature runs through the existing
`create-account`/`update-account`/`delete-account`/`create-contact`/
`update-contact` actions in `routes/crm.php` (unchanged) and the
existing page routes from Part 2.

### Services modified

`AccountService.php`, `ContactService.php` — see above.

### Models modified

`Account.php`, `Contact.php`, `AuditLog.php` — see above.

### Configuration changes

None.

---

### Security review (verified, not re-implemented)

Every Account/Contact controller action already resolved
`tenant_id` exclusively from `Session::tenantId()` (never from
client input) since Part 1, and every service/model call is
tenant-scoped — confirmed this still holds after Part 3's changes
(duplicate lookups, relationship checks, and the new delete rule all
take `tenantId` as an explicit parameter). CSRF validation,
prepared-statement usage, and output escaping in the views were
likewise reviewed and are unchanged. No IDOR was found: requesting
another tenant's `id` on `show`/`update`/`delete` returns "not found",
never another tenant's data.

### Testing performed

- `php -l` clean on every new/modified PHP file; `node -c` clean on
  `assets/js/crm.js`.
- `tests/contact_account_management_test.php` — **39/39 checks
  pass**, including new coverage for duplicate detection (match,
  override, cross-tenant isolation) and the account-delete business
  rule.
- `tests/tenant_middleware_hardening_test.php`,
  `tests/tenant_suspension_test.php`,
  `tests/workspace_initialization_test.php` — all pass, unaffected.
- `tests/billing_module_test.php` and `tests/rbac_isolation_test.php`
  — pre-existing environment dependencies unrelated to this part
  (billing test fails on an environment-specific issue in code this
  part never touches; RBAC test requires a live MySQL connection).
  Confirmed via `grep` that no Part 3 file references any billing/
  invoice/payment class.
