<?php
/**
 * services/GracePeriodService.php
 *
 * Subscription expiration handling. There is no cron/queue in this
 * project, so state transitions are evaluated lazily — called once
 * per request from BillingController::dashboard() (and can equally be
 * invoked from a scheduled script; see scripts/run_subscription_checks.php)
 * so a tenant's status is always correct the moment they load billing.
 *
 * active  --(renewal_date passed)-->  grace  --(grace_until passed)-->  suspended
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Subscription.php';
require_once __DIR__ . '/../models/Notification.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/TenantSuspensionService.php';

class GracePeriodService
{
    public const GRACE_DAYS = 7;

    private Subscription $subscriptionModel;
    private Notification $notificationModel;
    private AuditLog $auditLog;
    private TenantSuspensionService $tenantSuspensionService;

    public function __construct(PDO $db)
    {
        $this->subscriptionModel = new Subscription($db);
        $this->notificationModel = new Notification($db);
        $this->auditLog = new AuditLog($db);
        // Sprint 02, Module 1 (CRM-1.3) — billing integration: once a
        // subscription is suspended for non-renewal, the tenant account
        // itself is also locked to read-only. Reuses TenantSuspensionService
        // (same logic the Super Admin action uses) instead of duplicating
        // suspend/notify code here.
        $this->tenantSuspensionService = new TenantSuspensionService($db);
    }

    /**
     * Evaluates and applies the correct status for a tenant's subscription.
     * Safe to call on every billing page load — it's a no-op once the
     * subscription is already in the right state.
     */
    public function checkAndApply(int $tenantId): void
    {
        $subscription = $this->subscriptionModel->findByTenantId($tenantId);
        if ($subscription === null) {
            return;
        }

        $today = new DateTimeImmutable('today');
        $renewalDate = new DateTimeImmutable($subscription['renewal_date']);

        if ($subscription['status'] === 'active' && $today > $renewalDate) {
            $graceUntil = $renewalDate->modify('+' . self::GRACE_DAYS . ' days');
            $this->subscriptionModel->updateStatus((int) $subscription['id'], 'grace', $graceUntil->format('Y-m-d'));
            $this->notificationModel->create(
                $tenantId,
                null,
                'grace_period',
                'Subscription expired — grace period active',
                "Your subscription expired on {$subscription['renewal_date']}. You have until {$graceUntil->format('d F Y')} "
                    . 'to renew before paid modules are disabled.'
            );
            $this->auditLog->record($tenantId, null, 'Subscription Grace Period Started', $subscription['renewal_date']);
            return;
        }

        if ($subscription['status'] === 'grace' && $subscription['grace_until'] !== null) {
            $graceUntil = new DateTimeImmutable($subscription['grace_until']);
            if ($today > $graceUntil) {
                $this->subscriptionModel->updateStatus((int) $subscription['id'], 'suspended', $subscription['grace_until']);
                $this->notificationModel->create(
                    $tenantId,
                    null,
                    'suspended',
                    'Subscription suspended',
                    'Your grace period has ended and paid modules have been disabled. Renew your plan to restore access.'
                );
                $this->auditLog->record($tenantId, null, 'Subscription Suspended', 'Grace period expired');

                // Sprint 02, Module 1 (CRM-1.3) — billing-triggered tenant
                // suspension. $suspendedByUserId is null: this is an
                // automated billing action, not a Super Admin action.
                // Idempotent/no-op if the tenant is already suspended.
                $this->tenantSuspensionService->suspend(
                    $tenantId,
                    null,
                    'Subscription grace period expired without renewal.'
                );
            }
        }
    }
}
