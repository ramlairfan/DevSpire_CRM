<?php
/**
 * views/partials/nav.php
 *
 * Shared top navigation, included by dashboard + billing + CRM pages.
 * The base app has no sidebar layout to slot into (single centered
 * card design, no chrome) -- this is a lightweight nav strip serving
 * the same "Billing sidebar item" requirement without introducing a
 * new page-shell layout system.
 *
 * Expects $activeNav to be set by the including view ('dashboard',
 * 'accounts', 'contacts', 'deals', 'pipeline', 'leads', 'tickets',
 * 'tasks', 'email-templates', 'billing', 'plans', 'invoices',
 * 'payments', or 'branding').
 *
 * Sprint 06, Module 1, Part 2 — the "Email Templates" link only
 * renders for Tenant Admin/Manager (Session::hasRole(), same RBAC
 * mechanism as everywhere else — no new check introduced), since the
 * page itself is guarded the same way in index.php. Everyone else
 * simply doesn't see a link to a page they can't open.
 *
 * Sprint 03, Modules 3 & 4 — adds Deals and Leads nav items. Pipeline
 * settings is reachable from the Deals page toolbar rather than the
 * top nav (it's a config sub-page, same pattern as how Branding sits
 * apart from the main module links).
 *
 * Sprint 02, Module 2 (CRM-1.4) Part 2 — also renders the tenant's
 * workspace logo/name so branding is visible everywhere this shared
 * nav appears, without needing every including controller (Dashboard,
 * Billing, ...) to fetch and pass branding data themselves. Self-
 * contained: reuses Session/getDbConnection()/Tenant, none of which
 * are new, and is a no-op read for tenants that haven't set branding.
 */
require_once __DIR__ . '/../../core/Session.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../models/Tenant.php';

$activeNav = $activeNav ?? '';

$navBranding = null;
$navTenantId = Session::tenantId();
if ($navTenantId !== null) {
    $navBranding = (new Tenant(getDbConnection()))->getBranding($navTenantId);
}
$navWorkspaceName = trim((string) ($navBranding['workspace_name'] ?? ''));
$navLogo          = $navBranding['logo'] ?? null;
?>
<div class="nav-branding">
    <?php if ($navLogo): ?>
        <img src="<?= htmlspecialchars($navLogo, ENT_QUOTES, 'UTF-8') ?>" alt="Workspace logo" class="nav-branding-logo">
    <?php endif; ?>
    <?php if ($navWorkspaceName !== ''): ?>
        <span class="nav-branding-name"><?= htmlspecialchars($navWorkspaceName, ENT_QUOTES, 'UTF-8') ?></span>
    <?php endif; ?>
</div>
<nav class="page-nav">
    <a href="index.php?route=dashboard" class="<?= $activeNav === 'dashboard' ? 'active' : '' ?>">Dashboard</a>
    <a href="index.php?route=accounts" class="<?= $activeNav === 'accounts' ? 'active' : '' ?>">Accounts</a>
    <a href="index.php?route=contacts" class="<?= $activeNav === 'contacts' ? 'active' : '' ?>">Contacts</a>
    <a href="index.php?route=deals" class="<?= ($activeNav === 'deals' || $activeNav === 'pipeline') ? 'active' : '' ?>">Deals</a>
    <a href="index.php?route=leads" class="<?= $activeNav === 'leads' ? 'active' : '' ?>">Leads</a>
    <a href="index.php?route=tickets" class="<?= $activeNav === 'tickets' ? 'active' : '' ?>">Tickets</a>
    <a href="index.php?route=tasks" class="<?= $activeNav === 'tasks' ? 'active' : '' ?>">Tasks</a>
    <?php if (Session::hasRole('Tenant Admin') || Session::hasRole('Manager')): ?>
    <a href="index.php?route=tasks/team" class="<?= $activeNav === 'tasks-team' ? 'active' : '' ?>">Team Tasks</a>
    <a href="index.php?route=email-templates" class="<?= $activeNav === 'email-templates' ? 'active' : '' ?>">Email Templates</a>
    <?php endif; ?>
    <a href="index.php?route=billing" class="<?= $activeNav === 'billing' ? 'active' : '' ?>">Billing</a>
    <a href="index.php?route=billing/plans" class="<?= $activeNav === 'plans' ? 'active' : '' ?>">Plans</a>
    <a href="index.php?route=billing/invoices" class="<?= $activeNav === 'invoices' ? 'active' : '' ?>">Invoices</a>
    <a href="index.php?route=billing/payments" class="<?= $activeNav === 'payments' ? 'active' : '' ?>">Payments</a>
    <a href="index.php?route=branding" class="<?= $activeNav === 'branding' ? 'active' : '' ?>">Branding</a>
</nav>
