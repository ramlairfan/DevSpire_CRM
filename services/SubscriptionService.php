<?php
/**
 * services/SubscriptionService.php
 *
 * Reusable billing/plan logic, callable from any service or
 * controller — enforcement must never be duplicated inline.
 *
 * Sprint 01 - Module 2, Remaining Implementation (Feature 1):
 * agent-limit enforcement only. Never trusts a client-supplied
 * plan/limit — always re-derives it from the tenant's own
 * subscription + plan row.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Plan.php';
require_once __DIR__ . '/../models/Subscription.php';
require_once __DIR__ . '/../models/User.php';

class SubscriptionService
{
    private Plan $planModel;
    private Subscription $subscriptionModel;
    private User $userModel;

    public function __construct(PDO $db)
    {
        $this->planModel         = new Plan($db);
        $this->subscriptionModel = new Subscription($db);
        $this->userModel         = new User($db);
    }

    /**
     * Throws RuntimeException if the tenant is already at (or over) its
     * plan's max_agents limit. Callers must check this BEFORE creating
     * a user — never rely on frontend validation.
     */
    public function enforceAgentLimit(int $tenantId): void
    {
        $subscription = $this->subscriptionModel->findByTenantId($tenantId);
        if ($subscription === null) {
            // No subscription yet — nothing to enforce against.
            return;
        }

        $plan = $this->planModel->findById((int) $subscription['plan_id']);
        if ($plan === null) {
            return;
        }

        $currentCount = $this->userModel->countByTenantId($tenantId);
        $maxAgents    = (int) $plan['max_agents'];

        if ($currentCount >= $maxAgents) {
            throw new RuntimeException(
                "Agent limit reached for the \"{$plan['plan_name']}\" plan (max {$maxAgents} agents). Upgrade your plan to add more agents."
            );
        }
    }

    /**
     * Returns true if the tenant's current plan includes the given module
     * (e.g. 'crm', 'helpdesk', 'reports', 'analytics'). Always re-derives
     * the plan from the tenant's own subscription — never trusts client input.
     *
     * Also enforces the grace-period/suspension rules from the Grace
     * Period System: a suspended subscription loses all module access,
     * and a subscription in grace only keeps the base "crm" module
     * ("limited features") until it renews or is suspended.
     */
    public function hasModuleAccess(int $tenantId, string $module): bool
    {
        $subscription = $this->subscriptionModel->findByTenantId($tenantId);
        if ($subscription === null) {
            return false;
        }

        if ($subscription['status'] === 'suspended' || $subscription['status'] === 'cancelled') {
            return false;
        }

        if ($subscription['status'] === 'grace' && $module !== 'crm') {
            return false;
        }

        $plan = $this->planModel->findById((int) $subscription['plan_id']);
        if ($plan === null) {
            return false;
        }

        $enabledModules = json_decode((string) $plan['enabled_modules'], true);
        return is_array($enabledModules) && in_array($module, $enabledModules, true);
    }
}
