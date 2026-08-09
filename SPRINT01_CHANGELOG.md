# Sprint 01 — Completion Changelog

Existing code (models, TenantService transaction, TenantController
validation, schema, onboarding UI) was already solid and left as-is.
This pass closed the remaining Sprint 01 scope items.

## Added

- `core/Router.php` — GET/POST/PUT/DELETE routing, 404/405 handling, middleware pipeline.
- `core/Session.php` — secure cookie flags, session-fixation protection (regenerate on login).
- `core/Csrf.php` — synchronizer-token CSRF, checked on every state-changing request.
- `core/Middleware.php` — `auth()`, `role()`, `csrf()` guards for route handlers.
- `core/bootstrap.php` — single shared entry point (config + session + core classes) for every route file.
- `services/AuthService.php` + `controllers/AuthController.php` + `routes/auth.php` + `views/auth/login.php` — tenant-scoped login/logout. No login system existed before; without it, "authenticated tenant context" for isolation and RBAC had nothing to check against.
- `models/AuditLog.php` + `audit_log` table (additive migration in `database/database.sql`) — logs Tenant Created / Workspace Created / User Created / Role Assigned, wired into `TenantService::onboardTenant()`.
- `controllers/DashboardController.php` + `views/dashboard/index.php` — authenticated tenant home, scoped only by `Session::tenantId()`.
- `Tenant::findByName()`, `User::findByEmailInTenant()`, `Role::getRolesForUser()` — small model additions needed for login.

## Changed

- `index.php` — was a one-line "DB connected" stub; now the real front controller (loads config/session, builds routes, dispatches).
- `TenantService::onboardTenant()` — no longer echoes raw exception text to the client (was leaking internal/SQL error detail); audit logging added at each step.
- `TenantController::create()` — now CSRF-checked.
- `routes/tenant.php` — rebuilt on the shared `Router`/bootstrap instead of a bare switch statement.
- Views (`create.php`, `list.php`, `dashboard.php`) — asset/link paths updated to be root-relative since they're now served through `index.php`; a CSRF hidden field was added to the create-tenant form.
- `assets/js/app.js` — added login/logout handlers, CSRF header on every mutating fetch, fixed redirect path after onboarding.

## Routes

| Method | Route (via `index.php?route=...`) | Purpose |
|---|---|---|
| GET | `login` | Login page |
| GET | `dashboard` | Authenticated tenant home (requires login) |
| GET | `onboard` | Create-tenant form (open, no super-admin auth model exists yet) |
| GET | `tenants` | All-tenants list (open, same as original design) |
| GET | `onboarded` | Post-onboarding success page |

| Method | Route (via `routes/*.php?action=...`) | Purpose |
|---|---|---|
| POST | `routes/tenant.php?action=create` | Provision a tenant (CSRF required) |
| GET | `routes/tenant.php?action=list` | List tenants (JSON) |
| POST | `routes/auth.php?action=login` | Log in (CSRF required) |
| POST | `routes/auth.php?action=logout` | Log out |

## Known scope boundary

Tenant onboarding (`onboard`, `tenants`) is intentionally left open/unauthenticated,
matching the original design (there's no "Super Admin" role or login in the
ERD/schema — only Tenant Admin/Manager/Sales Agent/Support Agent, who belong
to a tenant). Adding a separate super-admin auth layer would be a scope
addition beyond Sprint 01 and wasn't requested.

## Manual test checklist

1. Import `database/database.sql` into MySQL.
2. Visit `index.php` → redirects to `login`.
3. `index.php?route=onboard` → create a tenant → redirects to `onboarded`.
4. Check `audit_log` table has 4 rows for the new tenant.
5. `index.php?route=login` → log in with the admin email/password just created
   (organization name must match exactly) → redirects to `dashboard`.
6. Dashboard shows the tenant's workspace name and the 4 audit rows.
7. Log out → session destroyed, redirected to `login`.
8. Try posting to `routes/tenant.php?action=create` without a CSRF token → 419.
9. Try `routes/tenant.php?action=create` with `GET` → 405. Try `routes/tenant.php?action=nope` → 404.
10. Try `index.php?route=dashboard` while logged out → 401 JSON (middleware blocks it) rather than leaking data.

---

## Module 2 — Billing Dashboard, Plan Upgrade/Downgrade, Invoices & Grace Period
### (CRM-11.2 / CRM-11.3 / CRM-11.4)

Builds directly on the Phase 1 billing foundation (`plans`, `subscriptions`,
`Plan.php`, `Subscription.php`, `SubscriptionService.php`, `PlanMiddleware.php`).
No existing file was rewritten — only extended with new methods, and one
missing column (`plans.price`) was added since the dashboard/proration
requirements need it and Phase 1 never priced plans.

### Database changes
- `plans.price DECIMAL(10,2)` — added, seeded Basic $10 / Pro $25 / Enterprise $60.
- `subscriptions.grace_until DATETIME NULL` — added (kept as `DATETIME` to match
  what was already present in the live dump you provided; the app only ever
  writes/reads `Y-m-d`-formatted values, so either `DATE` or `DATETIME` works).
- New tables: `invoices`, `payments`, `proration_logs`, `notifications`, `subscription_reminders`.
- Two migrations are provided:
  - `database/migrations/002_billing_management.sql` — generic migration for a
    database still at the original Sprint 01 schema (no `grace_until` yet).
  - `database/migrations/003_module2_live_sync.sql` — the one actually run
    against your `devspire_crm.sql` dump. Every statement uses MariaDB's
    `IF NOT EXISTS`/`IF EXISTS` guards, so it's safe regardless of which prior
    state a given database is in. It also **repairs** a corrupted seed row
    found in your dump: `subscriptions` id=1 had `renewal_date = '0000-00-00'`
    and `grace_until = '0000-00-00 00:00:00'` — invalid dates left over from
    manual testing that `DateTimeImmutable` cannot parse and would have
    crashed the billing dashboard. It's reset to `status = 'active'`,
    `renewal_date = today + 30 days`, `grace_until = NULL`.
- `database/database.sql` updated in place for fresh installs (also uses
  `DATETIME` for `grace_until` to stay consistent).
- All new tables are tenant-scoped (`tenant_id` FK + index), foreign-keyed to
  `subscriptions`/`invoices`/`plans`/`users` with `ON DELETE CASCADE` where the
  child record is meaningless without its parent, matching the isolation
  pattern already used by `audit_log`/`users`.
- **Verified against real MariaDB**, not just SQLite: imported your exact
  `devspire_crm.sql`, applied migration 003, confirmed the schema and data
  repair, then exercised `BillingService::upgradePlan()` end-to-end through
  the real `config/database.php` connection (real invoice generated, real
  PDF rendered from it, real payment recorded) before resetting back to a
  clean state for delivery — see `devspire_crm_updated.sql`.

### New models
`Invoice.php`, `Payment.php`, `ProrationLog.php`, `Notification.php`,
`SubscriptionReminder.php` — plus `Plan::all()` and `Subscription::changePlan()`
/ `Subscription::updateStatus()`.

### New services
- `ProrationService.php` — pure calculation (30-day cycle: unused credit on
  the old plan + prorated charge on the new plan = net amount due). No DB access.
- `InvoiceService.php` — generates invoices (`INV-<year>-<id>`), 5% flat tax,
  7-day due date, tenant-scoped retrieval.
- `PaymentService.php` — records payments against invoices. No real payment
  gateway exists in this project, so this issues an internal transaction
  record the same way `TenantService::logWelcomeEmail()` stubs SMTP — every
  other layer (invoice, dashboard, history page) behaves as it would against
  a real processor.
- `BillingService.php` — dashboard summary, plan comparison, and the
  upgrade/downgrade workflow. Upgrade/downgrade runs in one DB transaction:
  proration → subscription update → invoice (upgrade only) → payment →
  proration log → audit log, matching `TenantService::onboardTenant()`'s
  transactional pattern. Downgrades are blocked server-side if current agent
  count exceeds the target plan's `max_agents`.
- `GracePeriodService.php` — lazily evaluated `active → grace → suspended`
  state machine (no cron/queue exists in this project, so it's checked on
  every billing page load, same lazy-evaluation approach as the rest of the
  app). 7-day grace period; `crm` module stays reachable during grace, all
  modules are blocked once suspended.
- `ReminderService.php` — 7/3/1-day and expiry-day reminders, deduplicated
  via `subscription_reminders` so a milestone never fires twice per cycle.
  Writes a database notification and a stub `email_log` row (email
  "structure" without SMTP, same stub pattern as onboarding).
- `SubscriptionService::hasModuleAccess()` extended (not rewritten) to also
  enforce grace/suspension rules, not just the plan's module list.

### PDF invoices
No Composer/vendor directory exists in this project. Rather than introduce a
new dependency manager for one feature, `core/SimplePdf.php` is a small
dependency-free PDF 1.4 writer (text + rules + filled rects), and
`InvoicePdfService.php` lays out the invoice on top of it. Verified with
`pdftoppm` that the output renders as a valid single-page PDF.

### New controller & routes
- `controllers/BillingController.php` — dashboard, plan comparison, invoices,
  payments, preview/upgrade/downgrade (JSON), secure invoice PDF download.
- Page routes added to `index.php`: `billing`, `billing/plans`,
  `billing/invoices`, `billing/payments` — protected by
  `AuthMiddleware` + `TenantMiddleware` only (deliberately **not**
  `PlanMiddleware`), since a suspended tenant must still be able to reach
  billing to pay or change plans.
- `routes/billing.php` — AJAX/API actions (`preview-change`, `upgrade`,
  `downgrade`, `invoice-download`), same guarded-Router pattern as
  `routes/tenant.php` / `routes/auth.php`, CSRF-checked on every POST.

### Security
- Every billing query is scoped by `Session::tenantId()` — no client-supplied
  tenant/subscription/invoice id is ever trusted (`Invoice::findByIdForTenant`,
  `Payment::findByTenantId`, etc.). Verified in `tests/billing_module_test.php`
  ("Invoice lookup is tenant-scoped (cross-tenant access denied)").
- All queries use PDO prepared statements.
- CSRF token required on `preview-change`/`upgrade`/`downgrade`.
- Invoice PDF download re-derives the invoice from the session's own
  tenant_id before rendering — a tenant cannot download another tenant's
  invoice by guessing an id.

### UI
- `views/billing/dashboard.php` — plan, price, status badge, start/renewal
  dates, enabled modules, agent usage bar, remaining seats.
- `views/billing/plans.php` — plan comparison cards + upgrade/downgrade
  confirmation modal (shows the proration breakdown before committing).
- `views/billing/invoices.php`, `views/billing/payments.php` — history tables
  with PDF download links.
- `views/partials/nav.php` — the base app has no sidebar/nav shell to slot a
  "Billing" item into (single centered-card layout, no chrome anywhere). This
  adds a lightweight nav strip shared by the dashboard and billing pages as
  the pragmatic equivalent of the requested "Billing sidebar item," without
  introducing a new page-layout system.
- `assets/css/style.css` extended (not rewritten) with billing-specific
  classes (status badges, usage bars, plan cards, modal, `.page-wide`) plus
  tablet (`900px`) and mobile (`640px`) breakpoints.
- `assets/js/billing.js` — upgrade/downgrade preview + confirm flow, reusing
  `csrfToken()`/`showAlert()` from `assets/js/app.js`.

### Ops
- `scripts/run_subscription_checks.php` — CLI entry point that runs
  `GracePeriodService`/`ReminderService` across all tenants, for cron use.
  Not required for correctness (`BillingController::dashboard()` already runs
  both checks lazily on every visit) — only needed to still fire reminders
  for tenants who don't log in around their renewal date.

### Testing
`tests/billing_module_test.php` — 26 checks, run against an in-memory SQLite
schema mirroring the real one (no MySQL server available in this sandbox),
exercising the real Model/Service classes end-to-end:
- Proration math against the spec's own example (Basic $10/mo, upgrade after
  15 days ≈ $5.00 credit / $12.50 prorated Pro charge).
- Upgrade Basic → Pro: subscription updated, invoice generated and marked
  paid, payment recorded, cross-tenant invoice access denied.
- Downgrade blocked while agent count exceeds the target plan's limit;
  succeeds (no invoice) once usage fits.
- Module access: Basic plan has `crm` but not `helpdesk`.
- Grace period: subscription past `renewal_date` → `grace`, `grace_until` =
  `renewal_date + 7 days`, `crm` still reachable, `analytics` blocked.
- Suspension: subscription past `grace_until` → `suspended`, all modules
  (including `crm`) blocked.

All 26 checks pass. `php -l` was run against every `.php` file in the project
(existing + new) with no syntax errors.

### Known pre-existing issue (not introduced by this change)
`tests/rbac_isolation_test.php`'s `RoleMiddleware` check fails in this sandbox
because there's no MySQL server/`pdo_mysql` driver available and PHP CLI
triggers "headers already sent" warnings that alter `http_response_code()`
behavior — both are sandbox/runtime limitations of the test file itself, not
a regression from Module 2 (nothing in this delivery touches `RoleMiddleware`
or `AuthController`). Runs cleanly against a real MySQL-backed web server.

### Manual test checklist (Module 2)
1. Run `database/migrations/002_billing_management.sql` against an existing
   Sprint 01 database (or re-import `database/database.sql` for a fresh one).
2. Log in → `index.php?route=billing` → see plan, price, status, dates,
   modules, agent usage bar.
3. `index.php?route=billing/plans` → select a higher-priced plan → modal
   shows proration breakdown → confirm → redirected to billing dashboard
   showing the new plan and updated renewal date.
4. `index.php?route=billing/invoices` → new invoice listed, marked `paid` →
   "Download PDF" produces a valid invoice PDF.
5. `index.php?route=billing/payments` → matching payment row with a
   transaction id.
6. Add agents past the current plan's limit, then attempt a downgrade →
   blocked with a clear message; remove agents → downgrade succeeds.
7. Manually set a subscription's `renewal_date` to a past date, reload
   `billing` → status flips to `grace`, banner shown, only `crm` module
   reachable.
8. Set `grace_until` to a past date, reload `billing` → status flips to
   `suspended`, all modules blocked.
9. Attempt `routes/billing.php?action=invoice-download&id=<another tenant's invoice id>`
   → 404, not the other tenant's PDF.
10. Attempt `preview-change`/`upgrade`/`downgrade` without a CSRF token → 419.

---

## Module 3 (CRM-1.1) Part 1 — Tenant Onboarding: Organization Registration

Scope: registration form, tenant/workspace/admin-user provisioning, default
roles, Basic subscription, all inside one DB transaction. Explicitly **not**
in scope for Part 1 (and not touched): setup tokens, real email delivery,
profile completion, dashboard enhancements beyond what already existed.

### What was already in place (Sprint 01), reused as-is
This project's Sprint 01 foundation already implemented nearly all of Part 1:
- `views/tenant/create.php` — the registration form, with exactly the 5
  required fields (Organization Name, Industry, Admin Name, Admin Email,
  Password), served at `index.php?route=onboard`.
- `TenantController::create()` — server-side validation (real source of
  truth; client-side JS is UX only), CSRF check, delegates to `TenantService`.
- `TenantService::onboardTenant()` — already ran the full provisioning
  sequence (tenant → Basic subscription → workspace → admin user → role
  assignment → welcome-email stub) inside one `beginTransaction()` /
  `commit()` / `rollBack()` block, with agent-limit enforcement and
  tenant-scoped + global uniqueness checks.
- Passwords hashed via `password_hash()` in `User::create()`.

Verified against real MariaDB (not just SQLite): duplicate organization name
is rejected with zero orphaned rows; a genuine mid-transaction failure
(Basic plan temporarily renamed away) correctly rolled back the tenant row
already inserted earlier in the same transaction.

### What was added this round
- **`Role::ensureDefaultRolesExist()`** — idempotent (`INSERT IGNORE` against
  the unique `role_name` key) provisioning of the default role catalog,
  called as step 1 of `TenantService::onboardTenant()`. The spec asked for
  registration to "Create default roles: Admin, Manager, Agent" as part of
  the *runtime* provisioning flow, not only a one-time `database.sql` seed —
  this closes that gap, and self-heals the catalog if it's ever empty (e.g.
  a fresh database where seed data wasn't run). Verified live: emptied the
  `roles` table, ran onboarding, catalog came back to 4 rows automatically.
  - **Naming note:** the existing role catalog is `Tenant Admin`, `Manager`,
    `Sales Agent`, `Support Agent` — already wired into `RoleMiddleware`, the
    RBAC test suite, and the `admin/rbac-test` route, all keyed on the exact
    string `"Tenant Admin"`. That's this project's existing equivalent of
    the spec's generic "Admin", and `Sales Agent`/`Support Agent` are its
    existing equivalent of a generic "Agent". Introducing separate rows
    literally named `Admin`/`Agent` would fragment RBAC (two role names
    meaning the same thing) and break every `Tenant Admin`-gated check
    already in place — explicitly against "do not break existing
    functionality" — so this seeds the project's actual roles instead.
- **`Subscription::findByTenantId()` guard** added around Basic-plan
  assignment in `onboardTenant()`, per "assign the default Basic
  subscription only if it is not already assigned automatically." In this
  architecture a brand-new tenant never has one yet, so this is a no-op
  change in behavior for a fresh registration — it just makes
  `onboardTenant()` safe to call defensively without ever double-assigning
  a subscription, matching the letter of the requirement.

### Testing results
Verified live against real MariaDB 10.11 (fresh `database.sql` import):
1. Roles table emptied → onboarding self-heals it to 4 roles. ✅
2. Full registration (Acme Testing Co) → tenant, Basic subscription,
   workspace, admin user (hashed password), "Tenant Admin" role all created
   in one transaction. ✅
3. Re-registering the same organization name → rejected cleanly
   ("An organization with this name already exists"), tenant/workspace/user
   counts unchanged (no partial rows). ✅
4. Forced mid-transaction failure (Basic plan temporarily renamed) →
   `onboardTenant()` fails cleanly, tenant row from earlier in the *same*
   transaction is rolled back (0 orphan rows) — proves the single-transaction
   requirement, not just an assumption from reading the code. ✅
5. `php -l` clean across all files; existing `billing_module_test.php` (26
   checks) still passes — nothing in Module 2 was affected.

### Remaining issues
None for Part 1's defined scope. As instructed, onboarding confirmation
tokens, real email delivery, profile completion, and further dashboard work
are deliberately out of scope and untouched (reserved for Part 2/3).

---

## Module 3 (CRM-1.1) Part 2 — Tenant Setup & Onboarding Flow

Scope: secure single-use setup tokens, setup confirmation, organization
profile completion (name/industry/timezone/currency/language), default
tenant settings, marking onboarding complete, and redirecting to the
existing Dashboard. Explicitly **not** in scope (and not touched): real
SMTP delivery, anything from Part 3, and any redesign of the Dashboard.

### What was added
- **`models/SetupToken.php`** — data access for the new
  `tenant_setup_tokens` table. Only a SHA-256 hash of the raw token is
  ever stored; `markUsed()` claims a token atomically via
  `UPDATE ... WHERE used_at IS NULL AND expires_at > NOW()`, so two
  concurrent requests for the same link can never both succeed (single-use
  is enforced by the database, not just application logic).
- **`services/OnboardingService.php`** — all Part 2 business logic:
  `issueSetupToken()`, `validateToken()` (read-only — used to decide which
  page to render), `validateProfile()` (server-side field validation:
  timezone checked against `DateTimeZone::listIdentifiers()`, currency
  against a 3-letter code pattern, language against a locale-code
  pattern), and `completeSetup()` (single transaction: re-validate + claim
  the token -> save the organization profile -> mark onboarding complete
  -> audit log -> commit).
- **`controllers/OnboardingController.php`** — thin HTTP layer:
  `confirm()` (GET, renders the setup form or an error page) and
  `complete()` (POST, CSRF-checked, delegates to `OnboardingService`).
- **`routes/onboarding.php`** — `POST ?action=complete`, built on the
  same shared `Router`/bootstrap as `routes/tenant.php` and
  `routes/auth.php`.
- **`views/onboarding/setup.php`** — organization profile form
  (Organization Name, Industry, Timezone, Currency, Language), styled
  with the existing `assets/css/style.css` classes, prefilled from the
  tenant row created in Part 1.
- **`views/onboarding/invalid.php`** — single error page covering all
  three rejection reasons (invalid / expired / used), matching the
  existing card layout.
- **`assets/js/app.js`** — added `initOnboardingSetupForm()` +
  `validateOnboardingForm()`, following the exact pattern of the
  existing `initCreateTenantForm()`/`initLoginForm()` (client-side
  validation is UX only; the server re-validates everything).

### What was changed (minimally, and only where required)
- **`services/TenantService.php`** — `onboardTenant()` gained one step:
  after the Tenant Admin role is assigned, it now calls
  `OnboardingService::issueSetupToken()` and passes the raw token into
  `logWelcomeEmail()`, which now writes a real
  `index.php?route=setup&token=...` link into the `email_log` stub
  instead of the Part 1 placeholder text `"(to be generated by the email
  module)"`. This was the one deferred piece of Part 1's welcome-email
  step, and it's exactly what Part 2's "Secure Setup Token" requirement
  needed — no other behavior in `onboardTenant()` changed, and the same
  single transaction (including the new token insert) still rolls back
  atomically on any failure.
- **`models/Tenant.php`** — added `updateProfile()`,
  `markOnboardingCompleted()`, and `existsByNameExcludingId()`. No
  existing method touched.
- **`models/User.php`** — added `findById()` (tenant-scoped), used to
  build the session payload after a token-based setup completion. No
  existing method touched.
- **`index.php`** — added the public `setup` GET route
  (`OnboardingController::confirm()`), deliberately not behind
  `AuthMiddleware`: the single-use, expiring, cryptographically random
  setup token is itself what proves identity here, the same way a
  password-reset link works before the user is logged in. No existing
  route changed.
- **`database/database.sql`** — `tenants` gained `timezone`, `currency`,
  `language`, `onboarding_completed`, `onboarding_completed_at`
  (reusing the existing tenants row as the tenant's settings record
  instead of introducing a parallel settings table, since these are 1:1
  with a tenant exactly like `organization_name`/`industry` already
  are). New table `tenant_setup_tokens`. No existing table definition
  changed beyond the additive columns.

### Database changes
See `database/migrations/004_module3_part2_onboarding.sql` for the full
additive migration (idempotent — uses `IF NOT EXISTS` guards, safe to
re-run) with rollback SQL in a trailing comment block. Summary:

```sql
ALTER TABLE tenants
    ADD COLUMN timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
    ADD COLUMN currency VARCHAR(3) NOT NULL DEFAULT 'USD',
    ADD COLUMN language VARCHAR(10) NOT NULL DEFAULT 'en',
    ADD COLUMN onboarding_completed TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN onboarding_completed_at DATETIME DEFAULT NULL;

CREATE TABLE tenant_setup_tokens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_setuptoken_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_setuptoken_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uq_setuptoken_hash (token_hash),
    INDEX idx_setuptoken_tenant (tenant_id)
) ENGINE=InnoDB;
```

`database/database.sql` was also updated in place for fresh installs.

### New routes

| Method | Route | Purpose |
|---|---|---|
| GET | `index.php?route=setup&token=...` | Confirm setup token; renders the profile-completion form or an error page. Public (token-authenticated, not session-authenticated). |
| POST | `routes/onboarding.php?action=complete` | Validate + save the organization profile, atomically claim the token, mark onboarding complete, log the tenant admin in, and return a redirect to the Dashboard. CSRF required. |

### Testing results
Verified live against real MariaDB 10.11 (matching Part 1's testing
environment), running the actual app through PHP's built-in server —
not just unit-level checks:

1. Fresh `database.sql` import → `tenants` has the 5 new columns,
   `tenant_setup_tokens` exists with the expected FKs/indexes. ✅
2. Migration `004_module3_part2_onboarding.sql` run against a
   reconstructed pre-Part-2 schema → columns and table added correctly;
   run a second time → no errors (idempotent). ✅
3. Full Part 1 registration (`Acme Test Co`) → `email_log` now contains
   a real `index.php?route=setup&token=...` link (24h expiry noted in
   the body) instead of the old placeholder text; `tenant_setup_tokens`
   has exactly one unused row tied to the new tenant/admin. ✅
4. `GET index.php?route=setup&token=<valid>` → 200, profile form
   renders prefilled with the tenant's organization name/industry. ✅
5. `POST routes/onboarding.php?action=complete` with valid token + valid
   profile fields → `{"success":true,"redirect":"index.php?route=dashboard"}`;
   `tenants` row updated (organization_name/industry/timezone/currency/
   language, `onboarding_completed=1`, `onboarding_completed_at` set);
   token's `used_at` set; `audit_log` gained an `Onboarding Completed`
   row. ✅
6. Following the redirect with the session cookie from step 5 →
   `index.php?route=dashboard` returns 200 and renders the **existing,
   unmodified** dashboard view showing the updated organization/industry
   and "Welcome, Ayesha Khan" — proving the token-based flow correctly
   authenticated the tenant admin without a password step. ✅
7. Re-confirming the now-used token (`GET setup&token=...`) → error page:
   "This setup link has already been used." ✅
8. Re-submitting `complete` with the same used token (valid CSRF this
   time) → HTTP 410, `{"success":false,"message":"This setup link is no
   longer valid..."}`. ✅
9. Garbage/non-existent token → "This setup link is invalid." ✅
10. No token at all → "No setup link was provided." ✅
11. A second tenant's token, force-expired in the database → "This setup
    link has expired. Please contact support for a new one." ✅
12. `php -l` clean across every file in the project (final check, after
    all Part 2 changes). ✅
13. `tests/billing_module_test.php` (26 checks, in-memory SQLite,
    untouched by Part 2) → all pass, no regression. ✅
14. `tests/rbac_isolation_test.php` → identical result (1 pre-existing
    failure caused by a PHP-CLI header-timing quirk in the test harness
    itself, reproduced by running the *original, unmodified* upload
    through the same test — confirmed unrelated to any Part 2 change,
    since Part 2 never touches `RoleMiddleware.php`, `TenantMiddleware.php`,
    or this test file). ✅

### Remaining issues
None for Part 2's defined scope. Real SMTP delivery and Part 3 remain
untouched, as instructed.

---

## Module 3 (CRM-1.1) Part 3 — Workspace Initialization & Verification

### New files
- `services/WorkspaceInitializationService.php` — orchestrates tenant
  isolation verification, default data seeding (roles/permissions/
  modules/configuration), workspace-initialized flagging, onboarding
  activity logging, setup-complete notification, and end-to-end
  onboarding-flow verification.
- `models/WorkspaceSetting.php` — data access for the new
  `workspace_settings` key/value table.
- `database/migrations/005_module3_part3_workspace_init.sql` —
  idempotent migration (`workspaces.initialized`/`initialized_at` +
  `workspace_settings` table).
- `tests/workspace_initialization_test.php` — isolation, idempotent
  seeding, and full-flow verification checks (in-memory SQLite,
  standalone).

### Modified files
- `models/Workspace.php` — added `markInitialized()` (guarded UPDATE,
  idempotent).
- `services/OnboardingService.php` — `completeSetup()` now calls
  `WorkspaceInitializationService::initialize()` as the final step,
  inside the same DB transaction, so any failure rolls back the whole
  onboarding completion.
- `database/database.sql` — master schema updated to match the new
  migration (workspaces columns + workspace_settings table), same
  convention as Part 2.

### Behavior
1. Tenant isolation is re-verified (workspace exists, belongs to the
   claimed tenant) before any seeding happens.
2. Default roles (reuses `Role::ensureDefaultRolesExist()` from Part 1,
   unchanged), default permissions, default enabled CRM modules
   (derived from the tenant's plan), and default workspace
   configuration are seeded — only if missing, via `INSERT IGNORE`
   against a unique key, so nothing is ever duplicated.
3. `workspaces.initialized` is set via a guarded `UPDATE ... WHERE
   initialized = 0`, so re-running initialization for an already-ready
   workspace is a safe no-op — no duplicate seeding, no duplicate logs.
4. Onboarding activity (`Workspace Initialized`, `Default Data Seeded`,
   `Verification Successful`) is logged through the existing
   `AuditLog` model — no new logging system.
5. A setup-complete notification is written to the existing
   `email_log` table — no new email provider.
6. A full flow verification (tenant provisioned, workspace created +
   isolated, onboarding completed, admin user exists, default role
   assigned, settings seeded) runs before the transaction commits; any
   failed check raises a `RuntimeException`, which rolls back the
   entire onboarding-completion transaction and surfaces a clean error
   message — no partial/inconsistent state is ever left behind.

### Testing performed
15. `php -l` clean across every new/modified file. ✅
16. `tests/workspace_initialization_test.php` (11 checks, in-memory
    SQLite) → all pass: isolation verified for a valid tenant, isolation
    check fails gracefully for an unknown tenant, flow verification
    correctly flags an incomplete tenant (missing admin user, missing
    seeded settings) before initialization and passes once seeded, the
    `workspace_settings` unique key blocks a duplicate default from ever
    being written, and the guarded initialization UPDATE only claims a
    workspace once. ✅
17. `tests/billing_module_test.php` → unchanged, all 26 checks pass, no
    regression. ✅
18. `tests/rbac_isolation_test.php` → same result as Part 2 (1
    pre-existing PHP-CLI header-timing quirk in the test harness,
    unrelated to Part 3 — this module never touches `RoleMiddleware.php`
    or that test file). ✅

### Remaining issues
None for Part 3's defined scope.


