<?php
/**
 * models/Holiday.php
 *
 * Data access for holidays. Sprint 05 — Module 2, Part 2: Business
 * Hours & SLA Countdown Engine. Tenant-scoped, same convention as
 * models/TicketCategory.php. Business rules (validation, duplicate
 * dates) live in services/BusinessHoursService.php.
 */

declare(strict_types=1);

class Holiday
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM holidays WHERE tenant_id = :tenant_id ORDER BY holiday_date ASC');
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function findByIdForTenant(int $holidayId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM holidays WHERE id = :id AND tenant_id = :tenant_id LIMIT 1');
        $stmt->execute(['id' => $holidayId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByDate(int $tenantId, string $date, ?int $excludeId = null): ?array
    {
        $sql = 'SELECT * FROM holidays WHERE tenant_id = :tenant_id AND holiday_date = :holiday_date';
        $params = ['tenant_id' => $tenantId, 'holiday_date' => $date];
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

    /** @return string[] Every holiday date (Y-m-d) for the tenant, as a lookup set for the calculation engine. */
    public function datesForTenant(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT holiday_date FROM holidays WHERE tenant_id = :tenant_id');
        $stmt->execute(['tenant_id' => $tenantId]);
        return array_column($stmt->fetchAll(), 'holiday_date');
    }

    public function create(int $tenantId, array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO holidays (tenant_id, holiday_name, holiday_date, description)
             VALUES (:tenant_id, :holiday_name, :holiday_date, :description)'
        );
        $stmt->execute([
            'tenant_id'    => $tenantId,
            'holiday_name' => $data['holiday_name'],
            'holiday_date' => $data['holiday_date'],
            'description'  => $data['description'] ?? null,
        ]);
        return (int) $this->db->lastInsertId();
    }

    public function update(int $holidayId, int $tenantId, array $data): bool
    {
        $set    = [];
        $params = ['id' => $holidayId, 'tenant_id' => $tenantId];

        foreach (['holiday_name', 'holiday_date', 'description'] as $column) {
            if (array_key_exists($column, $data)) {
                $set[] = "{$column} = :{$column}";
                $params[$column] = $data[$column];
            }
        }

        if (empty($set)) {
            return false;
        }

        $sql = 'UPDATE holidays SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $holidayId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM holidays WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $holidayId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }
}
