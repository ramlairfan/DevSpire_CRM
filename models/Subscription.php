<?php
/**
 * models/Subscription.php
 *
 * Data access for the subscriptions table. Each tenant holds exactly
 * one subscription (Sprint 01 - Module 2, Phase 1: foundation only —
 * no billing, invoices, upgrades, or grace period yet).
 */

declare(strict_types=1);

class Subscription
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function create(int $tenantId, int $planId): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO subscriptions (tenant_id, plan_id, status, renewal_date) VALUES (:tenant_id, :plan_id, :status, :renewal_date)'
        );
        $stmt->execute([
            'tenant_id'    => $tenantId,
            'plan_id'      => $planId,
            'status'       => 'active',
            'renewal_date' => date('Y-m-d', strtotime('+30 days')),
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function findByTenantId(int $tenantId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM subscriptions WHERE tenant_id = :tenant_id');
        $stmt->execute(['tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findById(int $subscriptionId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM subscriptions WHERE id = :id');
        $stmt->execute(['id' => $subscriptionId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Switches the subscription to a new plan, resets it to active/current billing cycle. */
    public function changePlan(int $subscriptionId, int $planId, string $renewalDate): void
    {
        $stmt = $this->db->prepare(
            'UPDATE subscriptions
             SET plan_id = :plan_id, renewal_date = :renewal_date, status = :status, grace_until = NULL
             WHERE id = :id'
        );
        $stmt->execute([
            'plan_id'      => $planId,
            'renewal_date' => $renewalDate,
            'status'       => 'active',
            'id'           => $subscriptionId,
        ]);
    }

    /** Used by GracePeriodService to move a subscription between active/grace/suspended. */
    public function updateStatus(int $subscriptionId, string $status, ?string $graceUntil = null): void
    {
        $stmt = $this->db->prepare(
            'UPDATE subscriptions SET status = :status, grace_until = :grace_until WHERE id = :id'
        );
        $stmt->execute([
            'status'      => $status,
            'grace_until' => $graceUntil,
            'id'          => $subscriptionId,
        ]);
    }
}
