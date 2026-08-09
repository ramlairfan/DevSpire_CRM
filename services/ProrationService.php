<?php
/**
 * services/ProrationService.php
 *
 * Pure calculation logic for subscription plan changes. Assumes a
 * fixed 30-day billing cycle (matches Subscription::create(), which
 * always sets renewal_date to +30 days). No database access here —
 * callers persist the result via ProrationLog.
 */

declare(strict_types=1);

class ProrationService
{
    private const CYCLE_DAYS = 30;

    /**
     * @param array $subscription Row from subscriptions (needs renewal_date)
     * @param array $currentPlan  Row from plans (needs price)
     * @param array $newPlan      Row from plans (needs price)
     * @return array{cycle_days:int, remaining_days:int, unused_credit:float, new_plan_charge:float, net_amount:float}
     */
    public function calculate(array $subscription, array $currentPlan, array $newPlan, ?DateTimeImmutable $today = null): array
    {
        $today = $today ?? new DateTimeImmutable('today');
        $renewalDate = new DateTimeImmutable($subscription['renewal_date']);

        $diffDays = (int) $today->diff($renewalDate)->format('%r%a');
        $remainingDays = max(0, min(self::CYCLE_DAYS, $diffDays));

        $currentPrice = (float) $currentPlan['price'];
        $newPrice     = (float) $newPlan['price'];

        $unusedCredit  = round(($currentPrice / self::CYCLE_DAYS) * $remainingDays, 2);
        $newPlanCharge = round(($newPrice / self::CYCLE_DAYS) * $remainingDays, 2);
        $netAmount     = round($newPlanCharge - $unusedCredit, 2);

        return [
            'cycle_days'       => self::CYCLE_DAYS,
            'remaining_days'   => $remainingDays,
            'unused_credit'    => $unusedCredit,
            'new_plan_charge'  => $newPlanCharge,
            'net_amount'       => $netAmount,
        ];
    }
}
