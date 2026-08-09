<?php
/**
 * models/LeadRoutingRule.php
 *
 * Data access for lead_routing_rules and lead_routing_state. Sprint
 * 03, Module 4 — Lead Capture & Auto-Routing Engine.
 *
 * Rule-matching logic and the round-robin fallback itself live in
 * services/LeadRoutingService.php; this class is data access only,
 * same split as every other model/service pair in this project.
 */

declare(strict_types=1);

class LeadRoutingRule
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /** Active rules for a tenant, evaluated lowest-priority-number-first. */
    public function findActiveByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT lrr.*, users.name AS assign_to_user_name
             FROM lead_routing_rules lrr
             INNER JOIN users ON users.id = lrr.assign_to_user_id AND users.tenant_id = lrr.tenant_id
             WHERE lrr.tenant_id = :tenant_id AND lrr.is_active = 1
             ORDER BY lrr.priority ASC, lrr.id ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    /** All rules (active + inactive) for the settings page. */
    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT lrr.*, users.name AS assign_to_user_name
             FROM lead_routing_rules lrr
             INNER JOIN users ON users.id = lrr.assign_to_user_id AND users.tenant_id = lrr.tenant_id
             WHERE lrr.tenant_id = :tenant_id
             ORDER BY lrr.priority ASC, lrr.id ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function findByIdForTenant(int $ruleId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM lead_routing_rules WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['id' => $ruleId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @param array $data rule_name, match_field, match_value, assign_to_user_id, priority, is_active */
    public function create(int $tenantId, array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO lead_routing_rules
                (tenant_id, rule_name, match_field, match_value, assign_to_user_id, priority, is_active)
             VALUES
                (:tenant_id, :rule_name, :match_field, :match_value, :assign_to_user_id, :priority, :is_active)'
        );
        $stmt->execute([
            'tenant_id'         => $tenantId,
            'rule_name'         => $data['rule_name'],
            'match_field'       => $data['match_field'],
            'match_value'       => $data['match_value'],
            'assign_to_user_id' => $data['assign_to_user_id'],
            'priority'          => $data['priority'] ?? 0,
            'is_active'         => array_key_exists('is_active', $data) ? (int) (bool) $data['is_active'] : 1,
        ]);
        return (int) $this->db->lastInsertId();
    }

    public function update(int $ruleId, int $tenantId, array $data): bool
    {
        $columns = ['rule_name', 'match_field', 'match_value', 'assign_to_user_id', 'priority', 'is_active'];

        $set    = [];
        $params = ['id' => $ruleId, 'tenant_id' => $tenantId];

        foreach ($columns as $column) {
            if (array_key_exists($column, $data)) {
                $value = $data[$column];
                if ($column === 'is_active') {
                    $value = (int) (bool) $value;
                }
                $set[] = "{$column} = :{$column}";
                $params[$column] = $value;
            }
        }

        if (empty($set)) {
            return false;
        }

        $sql = 'UPDATE lead_routing_rules SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $ruleId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM lead_routing_rules WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $ruleId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    // -----------------------------------------------------------------
    // Round-robin state
    // -----------------------------------------------------------------

    public function getLastAssignedUserId(int $tenantId): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT last_assigned_user_id FROM lead_routing_state WHERE tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row && $row['last_assigned_user_id'] !== null ? (int) $row['last_assigned_user_id'] : null;
    }

    public function setLastAssignedUserId(int $tenantId, int $userId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO lead_routing_state (tenant_id, last_assigned_user_id)
             VALUES (:tenant_id, :user_id)
             ON DUPLICATE KEY UPDATE last_assigned_user_id = :user_id2'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'user_id' => $userId, 'user_id2' => $userId]);
    }
}
