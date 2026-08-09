<?php
/**
 * models/TicketRoutingRule.php
 *
 * Data access for ticket_routing_rules and ticket_routing_state.
 * Sprint 04 — Ticket Categorization & Priority System. Same shape as
 * models/LeadRoutingRule.php: rule CRUD here, matching/round-robin
 * logic in services/TicketRoutingService.php.
 */

declare(strict_types=1);

class TicketRoutingRule
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function findActiveByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT trr.*, tc.category_name AS set_category_name, users.name AS assign_to_user_name
             FROM ticket_routing_rules trr
             LEFT JOIN ticket_categories tc ON tc.id = trr.set_category_id AND tc.tenant_id = trr.tenant_id
             LEFT JOIN users ON users.id = trr.assign_to_user_id AND users.tenant_id = trr.tenant_id
             WHERE trr.tenant_id = :tenant_id AND trr.is_active = 1
             ORDER BY trr.priority ASC, trr.id ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT trr.*, tc.category_name AS set_category_name, users.name AS assign_to_user_name
             FROM ticket_routing_rules trr
             LEFT JOIN ticket_categories tc ON tc.id = trr.set_category_id AND tc.tenant_id = trr.tenant_id
             LEFT JOIN users ON users.id = trr.assign_to_user_id AND users.tenant_id = trr.tenant_id
             WHERE trr.tenant_id = :tenant_id
             ORDER BY trr.priority ASC, trr.id ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function findByIdForTenant(int $ruleId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM ticket_routing_rules WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['id' => $ruleId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @param array $data rule_name, match_field, match_value, set_category_id, set_priority, assign_to_user_id, priority, is_active */
    public function create(int $tenantId, array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO ticket_routing_rules
                (tenant_id, rule_name, match_field, match_value, set_category_id, set_priority, assign_to_user_id, priority, is_active)
             VALUES
                (:tenant_id, :rule_name, :match_field, :match_value, :set_category_id, :set_priority, :assign_to_user_id, :priority, :is_active)'
        );
        $stmt->execute([
            'tenant_id'         => $tenantId,
            'rule_name'         => $data['rule_name'],
            'match_field'       => $data['match_field'],
            'match_value'       => $data['match_value'],
            'set_category_id'   => $data['set_category_id'] ?? null,
            'set_priority'      => $data['set_priority'] ?? null,
            'assign_to_user_id' => $data['assign_to_user_id'] ?? null,
            'priority'          => $data['priority'] ?? 0,
            'is_active'         => array_key_exists('is_active', $data) ? (int) (bool) $data['is_active'] : 1,
        ]);
        return (int) $this->db->lastInsertId();
    }

    public function update(int $ruleId, int $tenantId, array $data): bool
    {
        $columns = ['rule_name', 'match_field', 'match_value', 'set_category_id', 'set_priority', 'assign_to_user_id', 'priority', 'is_active'];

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

        $sql = 'UPDATE ticket_routing_rules SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $ruleId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM ticket_routing_rules WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $ruleId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    // -----------------------------------------------------------------
    // Round-robin state (Support Agent fallback)
    // -----------------------------------------------------------------

    public function getLastAssignedUserId(int $tenantId): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT last_assigned_user_id FROM ticket_routing_state WHERE tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row && $row['last_assigned_user_id'] !== null ? (int) $row['last_assigned_user_id'] : null;
    }

    public function setLastAssignedUserId(int $tenantId, int $userId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO ticket_routing_state (tenant_id, last_assigned_user_id)
             VALUES (:tenant_id, :user_id)
             ON DUPLICATE KEY UPDATE last_assigned_user_id = :user_id2'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'user_id' => $userId, 'user_id2' => $userId]);
    }
}
