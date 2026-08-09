<?php
/**
 * tests/billing_module_test.php
 *
 * CRM-11.2 / 11.3 / 11.4 verification: proration math, upgrade/downgrade
 * workflow, invoice + payment generation, agent-limit downgrade
 * blocking, and grace-period/suspension transitions. No framework/
 * Composer dependency (matches tests/rbac_isolation_test.php) — run
 * directly: php tests/billing_module_test.php
 *
 * Runs against an in-memory SQLite database standing in for MySQL
 * (this sandbox has no MySQL server available), using a schema
 * subset that mirrors database/database.sql exactly for every column
 * the billing code touches. This exercises the real Model/Service
 * classes end-to-end, not a mock of them.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Plan.php';
require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/Subscription.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../models/Invoice.php';
require_once __DIR__ . '/../models/Payment.php';
require_once __DIR__ . '/../models/ProrationLog.php';
require_once __DIR__ . '/../models/Notification.php';
require_once __DIR__ . '/../models/SubscriptionReminder.php';
require_once __DIR__ . '/../services/ProrationService.php';
require_once __DIR__ . '/../services/InvoiceService.php';
require_once __DIR__ . '/../services/PaymentService.php';
require_once __DIR__ . '/../services/BillingService.php';
require_once __DIR__ . '/../services/GracePeriodService.php';
require_once __DIR__ . '/../services/SubscriptionService.php';

$failures = 0;
function check(string $desc, bool $condition): void
{
    global $failures;
    echo ($condition ? 'PASS' : 'FAIL') . " - {$desc}\n";
    if (!$condition) {
        $failures++;
    }
}

// --- In-memory SQLite schema mirroring the billing-relevant subset of database.sql ---
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY AUTOINCREMENT, organization_name TEXT, industry TEXT, status TEXT DEFAULT "active", suspension_reason TEXT, suspended_at TEXT, suspended_by INTEGER, reactivated_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, name TEXT, email TEXT, password TEXT, status TEXT DEFAULT "active", created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
// Sprint 02, Module 1 (CRM-1.3) — minimal tables so GracePeriodService's
// billing-triggered TenantSuspensionService::suspend() call (which looks
// up Tenant Admins to notify and logs an email) runs cleanly here too.
$db->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY AUTOINCREMENT, role_name TEXT)');
$db->exec('CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER)');
$db->exec('CREATE TABLE email_log (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, recipient_email TEXT, subject TEXT, body TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE plans (id INTEGER PRIMARY KEY AUTOINCREMENT, plan_name TEXT, price REAL, max_agents INTEGER, feature_limits TEXT, enabled_modules TEXT)');
$db->exec('CREATE TABLE subscriptions (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, plan_id INTEGER, status TEXT DEFAULT "active", renewal_date TEXT, grace_until TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, user_id INTEGER, action TEXT, description TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE invoices (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, subscription_id INTEGER, user_id INTEGER, invoice_number TEXT, amount REAL, tax REAL, total_amount REAL, status TEXT, invoice_date TEXT, due_date TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE payments (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, invoice_id INTEGER, user_id INTEGER, payment_method TEXT, transaction_id TEXT, amount REAL, payment_status TEXT, payment_date TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE proration_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, subscription_id INTEGER, old_plan_id INTEGER, new_plan_id INTEGER, change_type TEXT, cycle_days INTEGER, remaining_days INTEGER, unused_credit REAL, new_plan_charge REAL, net_amount REAL, invoice_id INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, user_id INTEGER, type TEXT, title TEXT, message TEXT, is_read INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE subscription_reminders (id INTEGER PRIMARY KEY AUTOINCREMENT, subscription_id INTEGER, reminder_type TEXT, renewal_date TEXT, sent_at TEXT DEFAULT CURRENT_TIMESTAMP)');

// --- Seed: two tenants, three plans, one subscription each ---
$db->exec("INSERT INTO tenants (id, organization_name, industry) VALUES (1, 'Acme Inc', 'Retail')");
$db->exec("INSERT INTO tenants (id, organization_name, industry) VALUES (2, 'Globex', 'Manufacturing')");
$db->exec("INSERT INTO users (id, tenant_id, name, email, password) VALUES (1, 1, 'Admin One', 'admin@acme.test', 'x')");
for ($i = 2; $i <= 4; $i++) {
    $db->exec("INSERT INTO users (id, tenant_id, name, email, password) VALUES ({$i}, 1, 'Agent {$i}', 'agent{$i}@acme.test', 'x')");
}
$db->exec("INSERT INTO users (id, tenant_id, name, email, password) VALUES (5, 2, 'Admin Two', 'admin@globex.test', 'x')");

$db->exec("INSERT INTO plans (id, plan_name, price, max_agents, feature_limits, enabled_modules) VALUES (1, 'Basic', 10.00, 5, 'Core CRM features', '[\"crm\"]')");
$db->exec("INSERT INTO plans (id, plan_name, price, max_agents, feature_limits, enabled_modules) VALUES (2, 'Pro', 25.00, 20, 'Core CRM + automation', '[\"crm\",\"helpdesk\",\"reports\"]')");
$db->exec("INSERT INTO plans (id, plan_name, price, max_agents, feature_limits, enabled_modules) VALUES (3, 'Enterprise', 60.00, 100, 'All features', '[\"crm\",\"helpdesk\",\"reports\",\"analytics\"]')");

// Tenant 1: Basic plan, 15 days into a 30-day cycle (renewal in 15 days).
$renewalIn15 = date('Y-m-d', strtotime('+15 days'));
$db->exec("INSERT INTO subscriptions (id, tenant_id, plan_id, status, renewal_date) VALUES (1, 1, 1, 'active', '{$renewalIn15}')");

// Tenant 2: Enterprise plan, already past renewal (expired 3 days ago) -> should move to grace.
$renewalPast = date('Y-m-d', strtotime('-3 days'));
$db->exec("INSERT INTO subscriptions (id, tenant_id, plan_id, status, renewal_date) VALUES (2, 2, 3, 'active', '{$renewalPast}')");

// --- 1. New user registration: Basic plan assigned (schema-level check already covered
//     by TenantService::onboardTenant in Sprint 01; here we confirm the seeded state). ---
$subscriptionModel = new Subscription($db);
$sub1 = $subscriptionModel->findByTenantId(1);
check('New tenant starts on the Basic plan', (int) $sub1['plan_id'] === 1);

// --- 2. Proration math (spec example: Basic $10/mo, upgrade after 15 days) ---
$prorationService = new ProrationService();
$planModel = new Plan($db);
$basic = $planModel->findById(1);
$pro = $planModel->findById(2);
$proration = $prorationService->calculate($sub1, $basic, $pro, new DateTimeImmutable('today'));
check('Proration: remaining days is ~15', $proration['remaining_days'] >= 14 && $proration['remaining_days'] <= 15);
check('Proration: unused Basic credit is ~$5.00', abs($proration['unused_credit'] - 5.00) < 0.5);
check('Proration: prorated Pro charge is ~$12.50', abs($proration['new_plan_charge'] - 12.50) < 0.5);
check('Proration: net amount due is charge minus credit', abs($proration['net_amount'] - ($proration['new_plan_charge'] - $proration['unused_credit'])) < 0.001);

// --- 3. Upgrade: Basic -> Pro ---
$billingService = new BillingService($db);
$upgradeResult = $billingService->upgradePlan(1, 1, 2);
check('Upgrade Basic -> Pro succeeds', $upgradeResult['success'] === true);
check('Upgrade generates a paid invoice for the net amount', isset($upgradeResult['invoice']) && $upgradeResult['invoice']['status'] === 'paid');

$sub1AfterUpgrade = $subscriptionModel->findByTenantId(1);
check('Subscription now points at the Pro plan', (int) $sub1AfterUpgrade['plan_id'] === 2);
check('Subscription renewal date reset to a fresh 30-day cycle', $sub1AfterUpgrade['renewal_date'] === date('Y-m-d', strtotime('+30 days')));

$invoiceService = new InvoiceService($db);
$invoices = $invoiceService->listByTenant(1);
check('Exactly one invoice exists for tenant 1', count($invoices) === 1);
check('Invoice number follows the INV-<year>-##### format', preg_match('/^INV-\d{4}-\d{5}$/', $invoices[0]['invoice_number']) === 1);

$paymentService = new PaymentService($db);
$payments = $paymentService->listByTenant(1);
check('Exactly one successful payment recorded', count($payments) === 1 && $payments[0]['payment_status'] === 'success');

// --- 4. Cross-tenant isolation: tenant 2 cannot see tenant 1's invoice ---
check('Invoice lookup is tenant-scoped (cross-tenant access denied)', $invoiceService->findByIdForTenant((int) $invoices[0]['id'], 2) === null);

// --- 5. Downgrade blocked when usage exceeds the target plan's limit ---
// Tenant 1 now has 4 users (1 admin + 3 agents) against Pro's 20-agent cap - fine.
// Bump usage past Basic's 5-agent cap, then attempt Pro -> Basic downgrade.
for ($i = 6; $i <= 8; $i++) {
    $db->exec("INSERT INTO users (id, tenant_id, name, email, password) VALUES ({$i}, 1, 'Agent {$i}', 'agent{$i}@acme.test', 'x')");
}
$userModel = new User($db);
check('Tenant 1 now has 7 agents (over Basic\'s 5 limit)', $userModel->countByTenantId(1) === 7);

$downgradeResult = $billingService->downgradePlan(1, 1, 1); // Pro -> Basic
check('Downgrade is blocked when current usage exceeds the new plan limit', $downgradeResult['success'] === false);

$sub1AfterBlockedDowngrade = $subscriptionModel->findByTenantId(1);
check('Subscription plan unchanged after a blocked downgrade', (int) $sub1AfterBlockedDowngrade['plan_id'] === 2);

// --- 6. Downgrade succeeds once usage fits, no invoice generated ---
$db->exec('DELETE FROM users WHERE id IN (6, 7, 8)');
check('Tenant 1 back down to 4 agents', $userModel->countByTenantId(1) === 4);

$downgradeOk = $billingService->downgradePlan(1, 1, 1); // Pro -> Basic
check('Downgrade succeeds once usage fits the target plan', $downgradeOk['success'] === true);
check('Downgrade does not generate a new invoice', count($invoiceService->listByTenant(1)) === 1);

// --- 7. Module access / grace period rules ---
$subscriptionService = new SubscriptionService($db);
check('Basic plan tenant has crm access', $subscriptionService->hasModuleAccess(1, 'crm') === true);
check('Basic plan tenant has no helpdesk access', $subscriptionService->hasModuleAccess(1, 'helpdesk') === false);

// --- 8. Grace period: tenant 2's subscription is past renewal_date -> should move to grace ---
$gracePeriodService = new GracePeriodService($db);
$gracePeriodService->checkAndApply(2);
$sub2 = $subscriptionModel->findByTenantId(2);
check('Expired subscription automatically enters grace status', $sub2['status'] === 'grace');
check('Grace period end date is renewal_date + 7 days', $sub2['grace_until'] === date('Y-m-d', strtotime($sub2['renewal_date'] . ' +7 days')));
check('During grace, crm module still accessible', $subscriptionService->hasModuleAccess(2, 'crm') === true);
check('During grace, paid modules (analytics) are blocked', $subscriptionService->hasModuleAccess(2, 'analytics') === false);

// --- 9. Suspension: once past grace_until, tenant is fully suspended ---
$db->exec("UPDATE subscriptions SET grace_until = '" . date('Y-m-d', strtotime('-1 day')) . "' WHERE tenant_id = 2");
$gracePeriodService->checkAndApply(2);
$sub2AfterGrace = $subscriptionModel->findByTenantId(2);
check('Subscription past grace_until becomes suspended', $sub2AfterGrace['status'] === 'suspended');
check('Suspended tenant loses all module access, including crm', $subscriptionService->hasModuleAccess(2, 'crm') === false);

// Sprint 02, Module 1 (CRM-1.3) — billing integration: the subscription
// suspension above must also have locked the tenant account itself
// (via GracePeriodService -> TenantSuspensionService), not just the
// paid-module access checked above.
$tenantModel = new Tenant($db);
check('Billing-triggered subscription suspension also suspends the tenant account', $tenantModel->isSuspended(2) === true);
check('Billing-triggered suspension is recorded with a reason', str_contains((string) ($tenantModel->findById(2)['suspension_reason'] ?? ''), 'grace period'));

echo "\n" . ($failures === 0 ? 'All billing module tests passed.' : "{$failures} test(s) failed.") . "\n";
exit($failures === 0 ? 0 : 1);
