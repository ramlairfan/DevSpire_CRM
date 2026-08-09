<?php
/**
 * services/BillingService.php
 *
 * Orchestrates everything under the Billing Dashboard: current-plan
 * summary + usage stats, the upgrade/downgrade workflow (proration,
 * invoice, payment, audit log — one DB transaction, same pattern as
 * TenantService::onboardTenant), and plan comparison data. Never
 * trusts a client-supplied tenant_id — every public method takes it
 * as an explicit parameter sourced from Session::tenantId() by the
 * controller, exactly like SubscriptionService.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Plan.php';
require_once __DIR__ . '/../models/Subscription.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../models/ProrationLog.php';
require_once __DIR__ . '/ProrationService.php';
require_once __DIR__ . '/InvoiceService.php';
require_once __DIR__ . '/PaymentService.php';

class BillingService
{
    private PDO $db;
    private Plan $planModel;
    private Subscription $subscriptionModel;
    private User $userModel;
    private AuditLog $auditLog;
    private ProrationLog $prorationLogModel;
    private ProrationService $prorationService;
    private InvoiceService $invoiceService;
    private PaymentService $paymentService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->planModel = new Plan($db);
        $this->subscriptionModel = new Subscription($db);
        $this->userModel = new User($db);
        $this->auditLog = new AuditLog($db);
        $this->prorationLogModel = new ProrationLog($db);
        $this->prorationService = new ProrationService();
        $this->invoiceService = new InvoiceService($db);
        $this->paymentService = new PaymentService($db);
    }

    /** Everything the billing dashboard page needs, in one call. */
    public function getDashboardData(int $tenantId): ?array
    {
        $subscription = $this->subscriptionModel->findByTenantId($tenantId);
        if ($subscription === null) {
            return null;
        }

        $plan = $this->planModel->findById((int) $subscription['plan_id']);
        $currentAgents = $this->userModel->countByTenantId($tenantId);
        $maxAgents = (int) $plan['max_agents'];
        $enabledModules = json_decode((string) $plan['enabled_modules'], true);
        $enabledModules = is_array($enabledModules) ? $enabledModules : [];

        return [
            'subscription'    => $subscription,
            'plan'            => $plan,
            'current_agents'  => $currentAgents,
            'max_agents'      => $maxAgents,
            'remaining_agents' => max(0, $maxAgents - $currentAgents),
            'usage_percent'   => $maxAgents > 0 ? min(100, (int) round(($currentAgents / $maxAgents) * 100)) : 0,
            'enabled_modules' => $enabledModules,
        ];
    }

    /** Full plan catalog with a flag for which one the tenant currently holds. */
    public function getPlanComparison(int $tenantId): array
    {
        $subscription = $this->subscriptionModel->findByTenantId($tenantId);
        $currentPlanId = $subscription !== null ? (int) $subscription['plan_id'] : null;

        $plans = $this->planModel->all();
        foreach ($plans as &$plan) {
            $plan['is_current'] = $currentPlanId !== null && (int) $plan['id'] === $currentPlanId;
        }

        return $plans;
    }

    /** Read-only preview of what an upgrade/downgrade would cost, shown before the user confirms. */
    public function previewChange(int $tenantId, int $newPlanId): array
    {
        $subscription = $this->subscriptionModel->findByTenantId($tenantId);
        if ($subscription === null) {
            throw new RuntimeException('No active subscription found for this tenant.');
        }

        $currentPlan = $this->planModel->findById((int) $subscription['plan_id']);
        $newPlan = $this->planModel->findById($newPlanId);
        if ($currentPlan === null || $newPlan === null) {
            throw new RuntimeException('Selected plan could not be found.');
        }

        if ((int) $newPlan['id'] === (int) $currentPlan['id']) {
            throw new RuntimeException('You are already on this plan.');
        }

        $changeType = ((float) $newPlan['price'] >= (float) $currentPlan['price']) ? 'upgrade' : 'downgrade';
        $proration = $this->prorationService->calculate($subscription, $currentPlan, $newPlan);

        $currentAgents = $this->userModel->countByTenantId($tenantId);
        $downgradeBlocked = $changeType === 'downgrade' && $currentAgents > (int) $newPlan['max_agents'];

        return [
            'change_type'        => $changeType,
            'current_plan'       => $currentPlan,
            'new_plan'           => $newPlan,
            'proration'          => $proration,
            'current_agents'     => $currentAgents,
            'downgrade_blocked'  => $downgradeBlocked,
        ];
    }

    /**
     * Applies an upgrade: proration is calculated, the subscription is
     * switched to the new plan immediately with a fresh 30-day cycle,
     * an invoice is generated for the net proration amount, and it is
     * paid immediately (no external gateway exists in this project).
     *
     * @return array{success: bool, message: string, invoice?: array}
     */
    public function upgradePlan(int $tenantId, int $userId, int $newPlanId): array
    {
        return $this->changePlan($tenantId, $userId, $newPlanId, 'upgrade');
    }

    /**
     * Applies a downgrade after confirming current usage fits within the
     * new plan's limits. No invoice is generated for downgrades (no
     * additional amount is owed) — only the subscription and audit log
     * are updated, plus a proration_logs row for the record.
     *
     * @return array{success: bool, message: string}
     */
    public function downgradePlan(int $tenantId, int $userId, int $newPlanId): array
    {
        return $this->changePlan($tenantId, $userId, $newPlanId, 'downgrade');
    }

    private function changePlan(int $tenantId, int $userId, int $newPlanId, string $expectedType): array
    {
        $subscription = $this->subscriptionModel->findByTenantId($tenantId);
        if ($subscription === null) {
            return ['success' => false, 'message' => 'No active subscription found for this tenant.'];
        }

        $currentPlan = $this->planModel->findById((int) $subscription['plan_id']);
        $newPlan = $this->planModel->findById($newPlanId);
        if ($currentPlan === null || $newPlan === null) {
            return ['success' => false, 'message' => 'Selected plan could not be found.'];
        }

        if ((int) $newPlan['id'] === (int) $currentPlan['id']) {
            return ['success' => false, 'message' => 'You are already on this plan.'];
        }

        $changeType = ((float) $newPlan['price'] >= (float) $currentPlan['price']) ? 'upgrade' : 'downgrade';
        if ($changeType !== $expectedType) {
            $expectedLabel = $expectedType === 'upgrade' ? 'a higher-priced' : 'a lower-priced';
            return ['success' => false, 'message' => "That plan is not {$expectedLabel} plan — use the correct action."];
        }

        if ($changeType === 'downgrade') {
            $currentAgents = $this->userModel->countByTenantId($tenantId);
            if ($currentAgents > (int) $newPlan['max_agents']) {
                return [
                    'success' => false,
                    'message' => "Cannot downgrade: you currently have {$currentAgents} agents, which exceeds the "
                        . "\"{$newPlan['plan_name']}\" plan's limit of {$newPlan['max_agents']}. Remove agents first or choose a higher plan.",
                ];
            }
        }

        $proration = $this->prorationService->calculate($subscription, $currentPlan, $newPlan);

        $this->db->beginTransaction();
        try {
            $newRenewalDate = date('Y-m-d', strtotime('+30 days'));
            $this->subscriptionModel->changePlan((int) $subscription['id'], (int) $newPlan['id'], $newRenewalDate);

            $invoice = null;
            $invoiceId = null;

            if ($changeType === 'upgrade' && $proration['net_amount'] > 0) {
                $invoice = $this->invoiceService->generateInvoice(
                    $tenantId,
                    (int) $subscription['id'],
                    $userId,
                    $proration['net_amount']
                );
                $invoiceId = (int) $invoice['id'];

                $this->paymentService->recordPayment($tenantId, $invoiceId, $userId, (float) $invoice['total_amount']);
                $this->invoiceService->markPaid($invoiceId);
                $invoice = $this->invoiceService->findByIdForTenant($invoiceId, $tenantId);
            }

            $this->prorationLogModel->create([
                'tenant_id'       => $tenantId,
                'subscription_id' => $subscription['id'],
                'old_plan_id'     => $currentPlan['id'],
                'new_plan_id'     => $newPlan['id'],
                'change_type'     => $changeType,
                'cycle_days'      => $proration['cycle_days'],
                'remaining_days'  => $proration['remaining_days'],
                'unused_credit'   => $proration['unused_credit'],
                'new_plan_charge' => $proration['new_plan_charge'],
                'net_amount'      => $proration['net_amount'],
                'invoice_id'      => $invoiceId,
            ]);

            $this->auditLog->record(
                $tenantId,
                $userId,
                $changeType === 'upgrade' ? 'Plan Upgraded' : 'Plan Downgraded',
                "{$currentPlan['plan_name']} -> {$newPlan['plan_name']}"
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => ucfirst($changeType) . " to \"{$newPlan['plan_name']}\" completed successfully.",
                'invoice' => $invoice,
            ];
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Plan change failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Plan change failed due to a server error. Please try again.'];
        }
    }
}
