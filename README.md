# DevSpire CRM — Sprint 01: Multi-Tenant Architecture & Tenant Onboarding

Core PHP + MySQL + Vanilla JS. No frameworks, no Composer packages, no ORM.

## 1. ERD (Entity Relationship Diagram)

```
tenants (1) ───< (1) workspaces
   │
   └───< (M) users ───< (M) user_roles >─── (M) roles
```

- **tenants** — one row per subscribing organization. The root of all isolation.
- **workspaces** — 1:1 with tenants. The container every future module (contacts,
  leads, tickets) will be scoped to.
- **users** — every user belongs to exactly one tenant (`tenant_id` foreign key on
  every row). This is what enforces data isolation at the query level.
- **roles** — a small global catalog (Tenant Admin, Manager, Sales Agent, Support
  Agent), shared across tenants so it doesn't need to be re-seeded per tenant.
- **user_roles** — many-to-many pivot implementing RBAC; a user can hold more than
  one role in the future without a schema change.
- **email_log** — Sprint 01 stub for the welcome-email step; swap for real SMTP
  later without touching the onboarding transaction logic.

## 2. Setup

1. Create the database and seed roles:
   ```bash
   mysql -u root -p < database/database.sql
   ```
2. Edit `config/database.php` with your MySQL credentials.
3. Serve the project root with PHP's built-in server:
   ```bash
   php -S localhost:8000
   ```
4. Open `http://localhost:8000/views/tenant/create.php`.

## 3. Onboarding Workflow

```
Fill Create Tenant Form
        │
        ▼
JS client-side validation (UX only)
        │
        ▼
POST routes/tenant.php?action=create
        │
        ▼
TenantController::create() — server-side validation (source of truth)
        │
        ▼
TenantService::onboardTenant()  [single DB transaction]
        │
        ├─ Create Tenant
        ├─ Create Workspace
        ├─ Create Tenant Admin user (password_hash)
        ├─ Assign "Tenant Admin" role
        ├─ Log welcome email (placeholder — no SMTP yet)
        └─ Commit  (or rollback everything on any failure)
        │
        ▼
JSON response → redirect to dashboard.php
```

## 4. Security Notes

- All queries use PDO prepared statements — no string-concatenated SQL.
- Passwords hashed with `password_hash()` (bcrypt).
- Every `users` row carries `tenant_id`; every user-facing model query filters by it.
- Server-side validation in `TenantController::validate()` is authoritative; the JS
  validation in `app.js` is a UX convenience only and must never be trusted alone.
- Output is escaped client-side via `escapeHtml()` before being written into the DOM.

## 5. Testing Checklist

**Positive**
- [ ] Valid form submission creates tenant, workspace, admin user, role assignment,
      and an email_log row, then redirects to the dashboard.
- [ ] Tenant appears in `list.php` after creation.

**Negative**
- [ ] Duplicate organization name is rejected before any DB write.
- [ ] Duplicate admin email within the same tenant is rejected.
- [ ] Missing/short organization name, admin name, or password is rejected both
      client-side and server-side.
- [ ] Invalid email format is rejected.
- [ ] Simulated DB failure (e.g. wrong `config/database.php` credentials) returns a
      500 JSON error, no partial rows are left behind.

**Security**
- [ ] SQL injection attempt in any field is neutralized (prepared statements).
- [ ] Script tags in organization name are escaped when rendered in `list.php`.
- [ ] Password is never returned in any JSON response.
- [ ] A transaction that fails at the role-assignment step leaves zero rows in
      `tenants`, `workspaces`, and `users` (rollback verified).

## 6. Folder Structure

```
project/
├── config/database.php
├── controllers/TenantController.php
├── models/{Tenant,Workspace,User,Role}.php
├── services/TenantService.php
├── routes/tenant.php
├── views/tenant/{create,list,dashboard}.php
├── assets/{css/style.css, js/app.js}
├── uploads/
└── database/database.sql
```

## 7. Git

First commit suggestion:
```
git add .
git commit -m "feat(sprint01): tenant provisioning module (multi-tenant onboarding, RBAC roles, workspace creation)"
```
