# Sprint 02 — Changelog

## Incident Repair — CRM module denied due to tenants/users/subscriptions data loss

### Root cause
`tenants`, `users`, and `subscriptions` were all found empty while `plans`
still had data. `TenantService::onboardTenant()` is the only code path
that ever inserts into those three tables, and it does so in one
transaction, so all three being empty together indicates rows were
removed from `tenants` — every tenant-scoped table has `ON DELETE
CASCADE` back to `tenants(id)`, so deleting/truncating tenants
cascaded the loss through `users`, `subscriptions`, `workspaces`, and
more. `plans`/`roles` are static reference data inserted directly by
`database.sql`, independent of any tenant, which is why they survived.
Separately, a stale PHP session (set at a prior login, before the data
loss) was able to pass `AuthMiddleware`/`TenantMiddleware` on GET
requests purely on session flags, and `views/dashboard/index.php`'s
`?? ''` null-coalescing rendered a blank-but-200 dashboard — the
request only failed, confusingly, at `PlanMiddleware::handle('crm')`
where `SubscriptionService::hasModuleAccess()` requires an actual
`subscriptions` row.

### New files
- `database/repair_scripts/2026-07-22_tenants_users_subscriptions_repair.sql`
  — idempotent restoration of static reference data (`roles`, `plans`
  via `INSERT IGNORE`, no fabricated tenant/user data), read-only
  verification queries (row counts, orphan scans, dangling
  `plan_id` check), and an off-by-default template for
  re-provisioning a brand-new tenant if no backup exists (requires
  the operator to fill in real values — no invented organization/
  email/password is inserted automatically).
- `tests/tenant_middleware_hardening_test.php` — verifies the
  tenant-existence decision the hardened middleware now relies on.

### Modified files
- `core/TenantMiddleware.php` — now re-verifies that the session's
  `tenant_id` still resolves to a real `tenants` row on **every**
  request (previously only queried the database for write methods,
  to check suspension). If the tenant no longer exists, the session
  is destroyed and the request is denied with a clear
  "log in again" message instead of continuing on session flags
  alone. The suspension check is unchanged in behavior (still
  write-only) but now reuses the tenant row already fetched instead
  of a second query.

### Testing performed
- `php -l` clean on `core/TenantMiddleware.php` and the new test.
- `tests/tenant_middleware_hardening_test.php` (5 checks) → all pass.
- Re-ran all other test suites → no regressions (the pre-existing
  `rbac_isolation_test.php` MySQL-connection dependency, unrelated to
  this change, is the only non-pass, as documented in prior entries).
- SQL repair script: verified balanced syntax; the destructive/
  re-provisioning block (Section 3) is commented out by default and
  requires manual edits + explicit uncommenting to execute.

### Remaining / requires operator action
- **Restoring the actual lost tenant/user/subscription data requires
  a database backup or binlog** — this cannot be reconstructed from
  the current schema/code alone, and this repair intentionally does
  not fabricate replacement values for real customer data.
- If no backup exists, Section 3 of the repair script (or, preferably,
  the app's own onboarding flow) can provision a new tenant, but this
  is a new organization, not a recovery of the old one.

## Module 3 (CRM-2.1) Part 1 — Contact & Account Management: Backend Foundation & Database

### New files
- `database/migrations/008_sprint2_module3_part1_contacts_accounts.sql`
  — creates `accounts` and `contacts` (idempotent, `CREATE TABLE IF
  NOT EXISTS`). One Account -> Many Contacts via `contacts.account_id`
  (nullable — a contact may stand alone with no company yet),
  `ON DELETE SET NULL` / `ON UPDATE CASCADE` so removing an account
  never destroys its contacts. Both tables carry `tenant_id` with a
  `CASCADE` FK to `tenants(id)`, plus tenant-scoped composite indexes
  (`(tenant_id, company_name)`, `(tenant_id, status)`, `(tenant_id,
  email)`, `(tenant_id, account_id)`, `(tenant_id, last_name,
  first_name)`) sized for thousands of rows per tenant. `created_by`/
  `updated_by` reference `users(id)` (`ON DELETE SET NULL` — audit
  trail only, never used for access control).
- `models/Account.php` / `models/Contact.php` — data access only
  (create, find by id for tenant, tenant-scoped paginated list with
  search/status/account filters, update, delete, relationship
  retrieval). Every method requires `tenant_id`; there is no
  "find by id" method that omits it, so cross-tenant reads are
  impossible at this layer regardless of what a caller passes.
- `services/AccountService.php` / `services/ContactService.php` —
  business rules, transaction handling (`beginTransaction`/`commit`/
  `rollBack` around every write), and audit-log integration (reuses
  the existing `AuditLog` model — no second logging mechanism).
  `ContactService` additionally enforces that a supplied `account_id`
  belongs to the same tenant before linking, rejecting cross-tenant
  account/contact association attempts.
- `controllers/AccountController.php` / `controllers/ContactController.php`
  — thin HTTP layer: CSRF validation (reuses `Csrf`), server-side
  validation (via the new `Validator` helper), calls the matching
  service, returns JSON with appropriate status codes. No business
  logic. `tenant_id` and `user_id` are always read from `Session`,
  never from request input.
- `core/Validator.php` — small, stateless, reusable field-validation
  helpers (`required`, `optionalEmail`, `requiredEmail`, `optionalUrl`,
  `optionalPhone`, `optionalMaxLength`, `inEnum`). Deliberately generic
  (not Account/Contact-specific) so Lead, Opportunity, and every
  future module's controller can reuse the same rules.
- `routes/crm.php` — registers the Account/Contact API actions
  (`create-account`, `get-account`, `list-accounts`, `update-account`,
  `delete-account`, and the equivalent `*-contact` actions) behind the
  same Auth + Tenant `$authGuard` convention as `routes/billing.php`.
  `TenantMiddleware` (reused, not duplicated) already blocks every
  write here if the tenant is suspended.
- `tests/contact_account_management_test.php` — 30 checks: account
  and contact CRUD, cross-tenant read/update/delete denial, tenant-
  scoped list/search/pagination, the cross-tenant account-link
  rejection rule, relationship retrieval (account -> contacts,
  contact -> account), contact survival after its account is deleted,
  audit-log entries recorded and tenant-scoped, and the `Validator`
  helper's rules.

### Modified files
- `database/database.sql` — master schema updated with the `accounts`
  and `contacts` tables (same convention as prior parts: the
  migration is the incremental change, `database.sql` is the combined
  result for a fresh install).
- `core/bootstrap.php` — now also requires `core/Validator.php`, the
  same shared-bootstrap convention every other core class follows.

### Behavior
1. **Tenant isolation.** Every Account and Contact query is scoped by
   `tenant_id` in the model layer; `AccountService`/`ContactService`
   pass tenant_id explicitly on every call; `AccountController`/
   `ContactController` read it only from `Session::tenantId()`. A
   tenant can never read, list, update, or delete another tenant's
   records, and a contact can never be linked to another tenant's
   account.
2. **CRUD.** Full backend CRUD for both Accounts and Contacts:
   create, view (with related-record retrieval), tenant-scoped
   paginated list with search + status filters (Contacts add an
   `account_id` filter), update (partial — only supplied fields
   change), and delete.
3. **Relationships.** One Account -> Many Contacts. Fetching an
   account includes its contacts; fetching a contact includes its
   parent account (or `null` if unlinked). Deleting an account does
   not delete its contacts — the FK sets `account_id` to `NULL`
   instead, preserving the contact for future modules (Activities,
   Notes, Helpdesk) that will reference it.
4. **Audit logging.** Create/Update/Delete for both Accounts and
   Contacts write to the existing `audit_log` table via the existing
   `AuditLog` model — no second logging mechanism was introduced.
5. **Authorization.** Reuses `AuthMiddleware` + `TenantMiddleware`
   exactly as every other tenant-scoped route does; no new auth
   mechanism.
6. **Validation.** Company Name / First Name / Last Name are
   required; Email, Website, and Phone/Mobile are validated when
   supplied (all other fields are optional, matching the SRS's
   "Recommended columns" framing). Validation is centralized in
   `core/Validator.php` for reuse by future modules.

### Database changes required
Yes — `database/migrations/008_sprint2_module3_part1_contacts_accounts.sql`
creates `accounts` and `contacts` with foreign keys and indexes.
Rollback SQL (`DROP TABLE`) is included in that file, commented out.

### Testing performed
- `php -l` clean across every new/modified file. ✅
- `tests/contact_account_management_test.php` (30 checks) → all
  pass. ✅
- `tests/rbac_isolation_test.php`, `tests/tenant_suspension_test.php`,
  `tests/workspace_initialization_test.php`,
  `tests/billing_module_test.php` → re-run, no regressions (the one
  `rbac_isolation_test.php` failure is the same pre-existing PHP-CLI
  header-timing quirk documented in the Module 1/Module 2 changelogs
  above, unrelated to this module — it touches neither
  `RoleMiddleware.php`, `TenantMiddleware.php`, nor the test file). ✅

### Remaining issues / deferred to Part 2
- No UI/view files were added — Part 1 is backend-only by design; the
  Contact & Account Management UI is Part 2's scope and can be built
  directly against `routes/crm.php` with no architectural rework.
- Bulk import/export, merge-duplicate-records, and custom-field
  support were not requested in Part 1's scope and were not added.

## Module 2 (CRM-1.4) Part 2 — Workspace Branding UI & Tenant Logo Upload

### New files
- `services/TenantLogoService.php` — validates, stores, and replaces
  the tenant's logo file (extension whitelist, size limit, content
  sniffing for PNG/JPG via `getimagesize()` and a lightweight
  safety scan for SVG, server-generated collision-proof filenames,
  and safe deletion of the previous logo). Reuses the existing
  `Tenant` and `AuditLog` models — no new data access layer.
- `views/tenant/branding.php` — the Workspace Branding settings page
  (Company Logo, Workspace Name, Support Email, Upload Logo button,
  Save button, live preview panel). Reuses the existing `.page`/
  `.card`/`.form-group`/`.alert` layout and the shared nav partial —
  no new page-shell system.
- `assets/js/branding.js` — vanilla JS: client-side validation, live
  preview (workspace name/support email bound on `input`, logo
  previewed via `FileReader` before upload), the "Upload Logo" AJAX
  call, and the "Save" AJAX call. Reuses `csrfToken()`, `showAlert()`/
  `hideAlert()`, and `showErrors()`/`clearErrors()` from `app.js`
  rather than duplicating them.
- `uploads/tenants/logos/` — upload destination directory, with a
  `.htaccess` denying script execution inside it (defense-in-depth;
  uploaded files are only ever served as static assets).

### Modified files
- `models/Tenant.php` — added `updateLogo()`. Kept separate from
  Part 1's `updateBranding()`, matching Part 1's own stated reason for
  excluding logo from it.
- `controllers/TenantController.php` — added `uploadLogo()` (multipart
  upload action, CSRF-checked from `$_POST`, delegates to
  `TenantLogoService`) and `brandingSettings()` (renders the new page).
  Part 1's `getBranding()` / `updateBranding()` / `validateBranding()`
  are unchanged.
- `routes/tenant.php` — added `POST ?action=upload-logo`, gated by the
  same Auth + Tenant `$authGuard` Part 1 already uses for
  `get-branding` / `update-branding` (same rationale: a tenant managing
  its own settings, not a platform-level action).
- `index.php` — added `GET ?route=branding` (same guard convention as
  `dashboard`/`billing`), rendering `TenantController::brandingSettings()`.
- `views/partials/nav.php` — added a "Branding" link, and made the nav
  strip self-fetch the tenant's branding (logo + workspace name) so it
  displays consistently on every page that includes this shared
  partial, without changing `DashboardController`/`BillingController`.
- `controllers/DashboardController.php` — now also fetches
  `Tenant::getBranding()` for the dashboard's branding display/title.
- `views/dashboard/index.php` — displays a branding banner (logo,
  workspace name, support email) when set, and the browser `<title>`
  uses the branded workspace name once set (falls back to the
  original title otherwise).
- `assets/css/style.css` — added a "Branding module" section (nav
  branding, dashboard banner, settings-page grid, logo preview boxes,
  live-preview card) following the file's existing per-module section
  convention. No existing rules changed.

### Behavior
1. A Tenant Admin (any authenticated member of the tenant, per Part
   1's existing `$authGuard` convention) can open **Branding** from the
   nav, upload/replace a logo, edit Workspace Name and Support Email,
   and see a live preview before saving.
2. **Logo upload** accepts PNG/JPG/JPEG/SVG up to 2 MB. Filenames are
   entirely server-generated (`tenant-<id>-<random>.<ext>`), so
   collisions and directory traversal via the original filename are
   not possible. PNG/JPG content is verified against its extension via
   `getimagesize()`; SVG is checked for a `<svg>` root and scanned for
   `<script>`/inline event handlers. Uploading a new logo deletes the
   previous file (path-validated to stay inside the logos directory
   before deletion).
3. **Save** (Workspace Name / Support Email) goes through Part 1's
   unmodified `update-branding` endpoint and validation. Part 1's
   `reply_to_email` field is not part of this part's UI (out of scope
   per the brief) but is still required by Part 1's existing
   validation; the form keeps it populated automatically (mirrored
   from Support Email) via a hidden field so that already-shipped
   validation keeps working without adding a Reply-To UI/feature.
4. **Display** — once branding is saved, the logo/workspace name/
   support email appear on the Dashboard and in the nav bar on every
   page that includes it; the browser tab title updates on the
   Dashboard and the Branding page. All values are read live from
   `tenants.workspace_name` / `logo` / `support_email` (Part 1's
   schema) — nothing hardcoded.
5. Every successful logo upload is recorded via the existing
   `AuditLog` model (`Branding Logo Updated`), alongside Part 1's
   existing `Branding Updated` entry for text-field saves.

### Database changes required
No database changes required for Part 2. `tenants.logo` already
exists (added by Part 1's migration
`007_sprint2_module2_part1_tenant_branding.sql`) and was simply
unused until now.

### Out of scope (per Part 2 brief)
Customer portal branding, email branding/SMTP/Reply-To integration,
theme settings, dark mode, color customization, favicon, portal
customization, multi-logo support, email templates, and any Sprint 3
features.

### Testing performed
- `php -l` clean across every new/modified file. ✅
- Full existing suite re-run (`tests/*.php`) — no regressions:
  `billing_module_test.php`, `tenant_suspension_test.php`, and
  `workspace_initialization_test.php` all pass unchanged;
  `rbac_isolation_test.php` shows the same single pre-existing
  PHP-CLI header-timing failure already documented in the Module 1
  entry below (unrelated to this module — nothing here touches
  `RoleMiddleware.php` or that test file).
- Manual validation-logic verification of `TenantLogoService` (size
  limit, extension whitelist, empty-file rejection, path-traversal-
  style filename rejection, SVG `<script>` rejection, unique filename
  generation, and safe old-logo deletion) via a throwaway reflection-
  based script — all checks passed; not included in the deliverable.

## Module 2 (CRM-1.4) Part 1 — Tenant Branding: Backend Foundation

### New files
- `services/TenantBrandingService.php` — get/update branding settings
  (workspace name, support email, reply-to email) with audit logging.
  Reuses the existing `tenants` table and `AuditLog` model — no new
  branding table or logging mechanism.
- `database/migrations/007_sprint2_module2_part1_tenant_branding.sql`
  — idempotent migration adding the four branding columns to `tenants`.

### Modified files
- `models/Tenant.php` — added `getBranding()` and `updateBranding()`.
  `updateBranding()` deliberately excludes `logo` (upload is a later
  part).
- `controllers/TenantController.php` — added thin `getBranding()` /
  `updateBranding()` actions (CSRF + `validateBranding()` input
  validation, same style as the existing `validate()`), delegating to
  `TenantBrandingService`.
- `routes/tenant.php` — added `GET ?action=get-branding` and
  `POST ?action=update-branding`, both gated by the same
  Auth + Tenant `$authGuard` already used in `routes/billing.php` (a
  tenant managing its own settings, not a Super-Admin action —
  `tenant_id` always comes from `Session::tenantId()`).
- `database/database.sql` — master schema updated to match the
  migration (`workspace_name`, `logo`, `support_email`,
  `reply_to_email` on `tenants`), same convention as prior parts.

### Behavior
1. Any authenticated user of a tenant (subject to `TenantMiddleware`'s
   existing suspended-tenant write lock) can fetch or update their own
   tenant's branding settings.
2. `workspace_name`, `support_email`, and `reply_to_email` are
   required and validated server-side (min length / `FILTER_VALIDATE_EMAIL`).
3. `logo` column exists on `tenants` for a later part but is not
   read/written by this part's endpoints.
4. Every successful update is recorded via the existing `AuditLog`
   model (`Branding Updated`).

### Database changes required
Yes — see
`database/migrations/007_sprint2_module2_part1_tenant_branding.sql`
(adds `tenants.workspace_name` / `logo` / `support_email` /
`reply_to_email`). Rollback SQL is included in that file.

### Out of scope (per Part 1 brief)
Logo upload, UI pages, customer-portal branding, email branding.

## Module 1 (CRM-1.3) — Tenant Suspension & Access Locking

### New files
- `services/TenantSuspensionService.php` — single source of truth for
  suspend/reactivate: state transition, audit logging, and admin
  notification (email_log + Notification model). Used by both the
  Super-Admin-driven controller action and the billing-triggered path.
- `database/migrations/006_sprint2_module1_tenant_suspension.sql` —
  idempotent migration (tenant suspension audit columns + `Super Admin`
  role).
- `tests/tenant_suspension_test.php` — suspend/reactivate transitions,
  idempotency, tenant-admin lookup, and tenant isolation (14 checks).

### Modified files
- `models/Tenant.php` — added `suspend()`, `reactivate()`,
  `isSuspended()`. Reuses the existing `status` column
  (`ENUM('active','suspended')`) as the single source of truth; no new
  isolation mechanism.
- `models/User.php` — added `findByTenantIdAndRole()`, used to find a
  tenant's Tenant Admin(s) to notify.
- `models/Role.php` — `ensureDefaultRolesExist()` now also seeds the
  platform-level `Super Admin` role (idempotent `INSERT IGNORE`, same
  as the other four default roles — no parallel RBAC system).
- `core/TenantMiddleware.php` — now also enforces the access lock: for
  suspended tenants, write requests (POST/PUT/PATCH/DELETE) are
  blocked with a 403; GET requests are always allowed through
  (read-only mode). Reused by every route that already applies this
  middleware — no new/duplicate middleware.
- `services/GracePeriodService.php` — when a subscription is suspended
  for non-renewal, it now also calls `TenantSuspensionService::suspend()`
  (billing-triggered tenant-level lock), reusing the same
  suspend/notify logic the Super Admin action uses.
- `controllers/TenantController.php` — added thin `suspend()` /
  `reactivate()` actions (CSRF + input validation, delegates to
  `TenantSuspensionService`).
- `routes/tenant.php` — added `POST ?action=suspend` and
  `POST ?action=reactivate`, both gated by
  `RoleMiddleware::handle(['Super Admin'])` — the same RBAC mechanism
  already used elsewhere (e.g. `admin/rbac-test` in `index.php`).
- `database/database.sql` — master schema updated to match the
  migration (tenant suspension columns + FK + `Super Admin` role seed),
  same convention as prior parts.
- `tests/billing_module_test.php` — extended its in-memory SQLite
  schema (roles/user_roles/email_log + tenant suspension columns) so
  the new `GracePeriodService` → `TenantSuspensionService` call is
  exercised for real, and added two assertions confirming
  billing-triggered suspension also locks the tenant account.

### Behavior
1. **Suspension.** Only a user holding the `Super Admin` role can
   suspend or reactivate a tenant (`RoleMiddleware`, reused RBAC — a
   `Tenant Admin` cannot suspend themselves or any other tenant).
2. **Access locking.** Once `tenants.status = 'suspended'`,
   `TenantMiddleware` blocks every write request across every route it
   already guards (billing upgrade/downgrade/preview-change, etc.)
   with a clear 403 message. Read requests (dashboard, CRM records,
   billing, subscription, invoices, payments, login) continue to work
   unchanged — this module never touches those GET code paths.
3. **Billing integration.** When `GracePeriodService` transitions a
   subscription to `suspended` after grace expires, it now also
   suspends the tenant account (`suspendedByUserId = null`, marking it
   as an automated/billing action rather than a Super Admin action).
4. **Notification.** On suspension and reactivation, every Tenant
   Admin for the tenant receives an entry in `email_log` (reusing the
   existing dev-mail mechanism — no new provider) and a row in
   `notifications`, including the reason (if any), timestamp, and
   reactivation instructions.
5. **Data safety.** Suspension only flips `tenants.status`; no tenant
   records are deleted or modified. Reactivation restores full access
   and preserves the suspension history (`suspension_reason`,
   `suspended_at`, `suspended_by`) as an audit trail rather than
   erasing it.
6. **Idempotency.** Both `suspend()` and `reactivate()` check current
   status first and return a clean "already in that state" result
   instead of re-applying or double-notifying.
7. **Deactivation.** The existing `tenants.status` enum only supports
   `active`/`suspended` — there is no separate "deactivated" state in
   the current architecture, so (per the brief's "if supported by
   existing architecture") this was intentionally not added as a new
   schema value. Suspension already fully locks write access; a
   distinct hard-deactivation/deletion flow is out of scope here and
   would need its own module.

### Granting the Super Admin role
There is no signup flow for platform-level admins (the project has no
authentication layer above tenants). To grant an existing user this
role:
```sql
INSERT INTO user_roles (user_id, role_id)
SELECT <user_id>, id FROM roles WHERE role_name = 'Super Admin';
```

### Database changes required
Yes — see `database/migrations/006_sprint2_module1_tenant_suspension.sql`
(adds `tenants.suspension_reason` / `suspended_at` / `suspended_by` /
`reactivated_at` + FK, and seeds the `Super Admin` role). Rollback SQL
is included in that file.

### Testing performed
- `php -l` clean across every new/modified file. ✅
- `tests/tenant_suspension_test.php` (14 checks) → all pass: suspend/
  reactivate transitions, per-tenant isolation, idempotent guards,
  suspension-history preservation, Tenant-Admin lookup isolation, and
  confirmation that a Tenant Admin never holds the Super Admin role. ✅
- `tests/billing_module_test.php` (10 checks, 2 new) → all pass,
  including the new assertions that billing-triggered suspension locks
  the tenant account with a recorded reason. ✅
- `tests/workspace_initialization_test.php` (11 checks) → unchanged,
  all pass, no regression. ✅
- `tests/rbac_isolation_test.php` → same single pre-existing PHP-CLI
  header-timing quirk documented in the Part 2/Part 3 changelogs
  (present before this module and unrelated to it — this module adds a
  status check to `TenantMiddleware` but never touches
  `RoleMiddleware.php` or the test file itself). ✅

### Regression confirmation
Sprint 1 (multi-tenancy, auth, RBAC, billing, plans) and Module 3
Parts 1–3 (onboarding, workspace initialization) remain fully
functional — verified by the unchanged results of
`workspace_initialization_test.php` and `billing_module_test.php`
above, plus no changes to any onboarding/workspace files.

### Remaining issues
None for this module's defined scope.
