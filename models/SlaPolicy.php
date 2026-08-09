<?php
/**
 * models/SlaPolicy.php
 *
 * Data access for sla_policies. Sprint 05 — Module 2, Part 1:
 * SLA Policy Foundation. Tenant-scoped, same convention as
 * models/TicketCategory.php. Business rules (duplicate prevention,
 * validation) live in services/SlaPolicyService.php.
 */

declare(strict_types=1);

class SlaPolicy
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT sp.*, tc.category_name
             FROM sla_policies sp
             LEFT JOIN ticket_categories tc ON tc.id = sp.category_id
             WHERE sp.tenant_id = :tenant_id
             ORDER BY FIELD(sp.priority, "urgent", "high", "medium", "low"), tc.category_name ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function findByIdForTenant(int $policyId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT sp.*, tc.category_name
             FROM sla_policies sp
             LEFT JOIN ticket_categories tc ON tc.id = sp.category_id
             WHERE sp.id = :id AND sp.tenant_id = :tenant_id
             LIMIT 1'
        );
        $stmt->execute(['id' => $policyId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * NULL-safe lookup for an existing policy with the same
     * priority + category (category_id can be NULL, meaning "all
     * categories"). Uses the NULL-safe equality operator so a
     * duplicate with category_id = NULL is caught the same way a
     * duplicate with a concrete category_id is — a plain "=" would
     * silently miss the NULL case. Excludes $excludeId on update, so
     * saving a policy's other fields doesn't flag itself as a
     * duplicate of itself.
     */
    public function findDuplicate(int $tenantId, string $priority, ?int $categoryId, ?int $excludeId = null): ?array
    {
        $sql = 'SELECT * FROM sla_policies
                WHERE tenant_id = :tenant_id
                  AND priority = :priority
                  AND category_id <=> :category_id';
        $params = ['tenant_id' => $tenantId, 'priority' => $priority, 'category_id' => $categoryId];

        if ($excludeId !== null) {
            $sql .= ' AND id != :exclude_id';
            $params['exclude_id'] = $excludeId;
        }
        $sql .= ' LIMIT 1';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Sprint 05, Module 2, Part 2 — the SLA Calculation Engine's policy
     * lookup: the active policy for this priority scoped to the exact
     * category wins; if none exists, falls back to the active policy
     * for this priority with no category (category_id IS NULL, i.e.
     * "applies to every category"). Returns null if neither exists —
     * the ticket then has no SLA to calculate against.
     */
    public function findApplicablePolicy(int $tenantId, string $priority, ?int $categoryId): ?array
    {
        if ($categoryId !== null) {
            $stmt = $this->db->prepare(
                'SELECT * FROM sla_policies
                 WHERE tenant_id = :tenant_id AND priority = :priority AND category_id = :category_id AND is_active = 1
                 LIMIT 1'
            );
            $stmt->execute(['tenant_id' => $tenantId, 'priority' => $priority, 'category_id' => $categoryId]);
            $row = $stmt->fetch();
            if ($row) {
                return $row;
            }
        }

        $stmt = $this->db->prepare(
            'SELECT * FROM sla_policies
             WHERE tenant_id = :tenant_id AND priority = :priority AND category_id IS NULL AND is_active = 1
             LIMIT 1'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'priority' => $priority]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function create(int $tenantId, array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO sla_policies
                (tenant_id, priority, category_id, first_response_time_minutes, resolution_time_minutes, is_active)
             VALUES
                (:tenant_id, :priority, :category_id, :first_response_time_minutes, :resolution_time_minutes, :is_active)'
        );
        $stmt->execute([
            'tenant_id'                    => $tenantId,
            'priority'                     => $data['priority'],
            'category_id'                  => $data['category_id'] ?? null,
            'first_response_time_minutes'  => $data['first_response_time_minutes'],
            'resolution_time_minutes'      => $data['resolution_time_minutes'],
            'is_active'                    => array_key_exists('is_active', $data) ? (int) (bool) $data['is_active'] : 1,
        ]);
        return (int) $this->db->lastInsertId();
    }

    public function update(int $policyId, int $tenantId, array $data): bool
    {
        $set    = [];
        $params = ['id' => $policyId, 'tenant_id' => $tenantId];

        foreach (['priority', 'category_id', 'first_response_time_minutes', 'resolution_time_minutes'] as $column) {
            if (array_key_exists($column, $data)) {
                $set[] = "{$column} = :{$column}";
                $params[$column] = $data[$column];
            }
        }
        if (array_key_exists('is_active', $data)) {
            $set[] = 'is_active = :is_active';
            $params['is_active'] = (int) (bool) $data['is_active'];
        }

        if (empty($set)) {
            return false;
        }

        $sql = 'UPDATE sla_policies SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $policyId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM sla_policies WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $policyId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }
}
