# Sprint 02 — Module 3 (CRM-2.1), Part 2 — Change Log

## Contact & Account Management UI

This part adds the presentation layer on top of the Part 1 backend
(Accounts/Contacts models, services, validation, tenant isolation,
search, pagination). **No architecture changes, no rewrite of Part 1,
no schema redesign.**

---

### Database changes

**No database changes required.**

The two data-access additions below (a batched count query and a
LEFT JOIN) both run against the existing `accounts` / `contacts`
tables and the index already created in migration 008
(`idx_contacts_tenant_account` on `contacts(tenant_id, account_id)`),
so no `ALTER TABLE` / `CREATE INDEX` was needed.

---

### New files

**Views — Accounts**
- `views/accounts/list.php` — Account List (search, status filter,
  backend-paginated table: Company Name, Industry, Phone, Email,
  Website, Status, Contacts, Created, Actions)
- `views/accounts/create.php` — Create Account form
- `views/accounts/edit.php` — Edit Account form (pre-filled, preserves
  entered values on validation failure)
- `views/accounts/view.php` — Account Details (company info, linked
  contacts, created/updated by + date, quick actions, delete)
- `views/accounts/not_found.php` — 404 view for an invalid/foreign id

**Views — Contacts**
- `views/contacts/list.php` — Contact List (search, status filter,
  backend-paginated table: Full Name, Company, Email, Phone, Mobile,
  Job Title, Status, Actions)
- `views/contacts/create.php` — Create Contact form, with a
  tenant-scoped searchable "Linked Account" field
- `views/contacts/edit.php` — Edit Contact form (pre-filled)
- `views/contacts/view.php` — Contact Details (personal info, linked
  company, created/updated by + date, delete, and four **inert
  placeholder** cards — Activity Timeline / Tasks / Notes / Email
  History — for future modules, as specified)
- `views/contacts/not_found.php` — 404 view for an invalid/foreign id

**Shared views**
- `views/partials/delete_modal.php` — one shared delete-confirmation
  dialog (reuses the existing `.modal-overlay`/`.modal-box` pattern
  already used by `views/billing/plans.php`; no new modal framework)

**Frontend**
- `assets/js/crm.js` — all list loading/search/pagination, form
  submission + server-error display, delete-modal wiring, and the
  Linked Account autocomplete. Same fetch()/CSRF pattern as
  `assets/js/app.js` / `assets/js/billing.js`; reuses their
  `csrfToken()`, `showAlert()`, `hideAlert()`, `showErrors()`,
  `clearErrors()`, `escapeHtml()` helpers rather than redefining them.

**Documentation**
- `SPRINT02_MODULE3_PART2_CHANGELOG.md` (this file)
- `SPRINT02_MODULE3_PART2_VERIFICATION.md`

### Deleted files

None.

---

### Modified files

- **`models/Account.php`** — added `countContactsForAccounts(array
  $accountIds, int $tenantId): array`. One batched, tenant-scoped,
  `GROUP BY` query used by the Account List's required "Number of
  Contacts" column, instead of an N+1 loop calling the existing
  `countContacts()` per row. Nothing else in this file changed.

- **`models/Contact.php`** — `findByTenantId()` now LEFT JOINs
  `accounts` (tenant-scoped on both sides of the join condition) and
  selects `accounts.company_name AS account_name`. This was needed
  for two required Part 2 UI features that Part 1's API didn't cover:
  the Contact List's **Company** column, and **Company** as one of
  the required search fields. Because both `contacts` and `accounts`
  have `tenant_id`/`email`/`phone`/`status` columns, every column in
  the existing `WHERE` clause was qualified with `contacts.` to avoid
  an ambiguous-column SQL error once the join was introduced; the
  count query was updated to use the same join (so a company-name
  search returns a correct `total`). The search fields, status
  filter, `account_id` filter, sort order, and pagination
  (`LIMIT`/`OFFSET`) logic are otherwise unchanged.

- **`services/AccountService.php`** — `listAccounts()` now attaches
  `contacts_count` to each row via one call to the new batched model
  method above. This is an additive field on the existing response
  shape; nothing consuming the prior shape breaks. No other method in
  this file changed.

- **`controllers/AccountController.php`** — added four page-rendering
  methods: `listPage()`, `createPage()`, `viewPage()`, `editPage()`.
  Each resolves `tenant_id` via `Session::tenantId()` and calls
  `AccountService` exactly the way the existing JSON action methods
  do (`index()`, `create()`, `show()`, `update()`, `delete()` — all
  five untouched). `viewPage()`/`editPage()` reuse the existing
  private `requireIntParam()` helper for the `id` query parameter and
  render `views/accounts/not_found.php` on an invalid/foreign id.
  `viewPage()` additionally resolves the `created_by`/`updated_by`
  user ids to display names via the existing `User::findById()`.

- **`controllers/ContactController.php`** — same shape of addition:
  `listPage()`, `createPage()`, `viewPage()`, `editPage()`, reusing
  `ContactService` and the existing `requireIntParam()` helper. The
  existing JSON action methods are untouched.

- **`index.php`** — added `require_once` for `AccountController.php`
  and `ContactController.php`, and eight new GET page routes:
  `accounts`, `accounts/create`, `accounts/view`, `accounts/edit`,
  `contacts`, `contacts/create`, `contacts/view`, `contacts/edit`.
  Every one of them uses the exact same middleware chain as the
  existing `dashboard` route — `AuthMiddleware` → `TenantMiddleware`
  → `PlanMiddleware('crm')` — so access control, tenant isolation,
  and the `crm` module gate are inherited unchanged. Nothing else in
  this file changed.

- **`views/partials/nav.php`** — added "Accounts" and "Contacts" links
  using the exact same markup/active-state pattern as the existing
  Dashboard/Billing links, and updated the docblock's list of valid
  `$activeNav` values. No structural change to the nav.

- **`assets/css/style.css`** — appended one new section at the end of
  the file (list toolbar, search bar, pagination controls, detail
  grid/cards, quick actions, placeholder cards, autocomplete dropdown,
  form grid, a `.status-inactive` badge variant, and a `.btn-danger`
  variant for the delete-confirmation button) plus matching tablet/
  mobile breakpoints. All values reuse the existing CSS custom
  properties (`--color-primary`, `--color-border`, `--radius`, etc.)
  already defined at the top of the file. Every existing rule is
  unchanged.

### Routes modified

`index.php` — see above; 8 routes added, 0 removed, 0 changed.

### Services modified

`AccountService.php` — see above (one additive change to
`listAccounts()`). `ContactService.php` was **not** modified.

### Models modified

`Account.php`, `Contact.php` — see above.

### Configuration changes

None.

### Database changes

**No database changes required** (repeated per the deliverable
checklist — see the top of this document for the full reasoning).

---

### Testing performed

- `php -l` clean on every new/modified PHP file.
- `node -c assets/js/crm.js` — syntax OK.
- Re-ran the full existing test suite:
  - `tests/contact_account_management_test.php` — **all 29 checks
    pass** (confirms the `Contact`/`Account` model changes above did
    not regress tenant isolation, search, pagination, validation, or
    the audit log).
  - `tests/billing_module_test.php` — pass.
  - `tests/tenant_middleware_hardening_test.php` — pass.
  - `tests/tenant_suspension_test.php` — pass.
  - `tests/workspace_initialization_test.php` — pass.
  - `tests/rbac_isolation_test.php` — pre-existing environment
    dependency on a live MySQL connection (`config/database.php`),
    unrelated to this part's changes; not run in this sandbox for the
    same reason it would already fail before Part 2.
- Manually traced every new controller/view against the exact
  response shapes returned by `AccountService`/`ContactService`
  (field names, nullability of `account`/`contacts`/`created_by`/
  `updated_by`) to avoid silently-wrong output.
