<?php
/**
 * models/ProrationLog.php
 *
 * Data access for proration_logs — stores the calculation details
 * behind every upgrade/downgrade, per the proration system spec.
 */

declare(strict_types=1);

class ProrationLog
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function create(array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO proration_logs
                (tenant_id, subscription_id, old_plan_id, new_plan_id, change_type,
                 cycle_days, remaining_days, unused_credit, new_plan_charge, net_amount, invoice_id)
             VALUES
                (:tenant_id, :subscription_id, :old_plan_id, :new_plan_id, :change_type,
                 :cycle_days, :remaining_days, :unused_credit, :new_plan_charge, :net_amount, :invoice_id)'
        );
        $stmt->execute([
            'tenant_id'       => $data['tenant_id'],
            'subscription_id' => $data['subscription_id'],
            'old_plan_id'     => $data['old_plan_id'],
            'new_plan_id'     => $data['new_plan_id'],
            'change_type'     => $data['change_type'],
            'cycle_days'      => $data['cycle_days'],
            'remaining_days'  => $data['remaining_days'],
            'unused_credit'   => $data['unused_credit'],
            'new_plan_charge' => $data['new_plan_charge'],
            'net_amount'      => $data['net_amount'],
            'invoice_id'      => $data['invoice_id'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM proration_logs WHERE tenant_id = :tenant_id ORDER BY created_at DESC');
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }
}
