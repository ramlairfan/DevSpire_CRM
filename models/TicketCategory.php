<?php
/**
 * models/TicketCategory.php
 *
 * Data access for ticket_categories. Sprint 04 — Ticket
 * Categorization & Priority System. Tenant-scoped, same convention
 * as every other model. Business rules (delete guard when tickets
 * still use a category) live in services/TicketCategoryService.php.
 */

declare(strict_types=1);

class TicketCategory
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM ticket_categories WHERE tenant_id = :tenant_id ORDER BY category_name ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function findByIdForTenant(int $categoryId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM ticket_categories WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['id' => $categoryId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function create(int $tenantId, array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO ticket_categories (tenant_id, category_name, color) VALUES (:tenant_id, :category_name, :color)'
        );
        $stmt->execute([
            'tenant_id'     => $tenantId,
            'category_name' => $data['category_name'],
            'color'         => $data['color'] ?? '#0e7c86',
        ]);
        return (int) $this->db->lastInsertId();
    }

    public function update(int $categoryId, int $tenantId, array $data): bool
    {
        $set    = [];
        $params = ['id' => $categoryId, 'tenant_id' => $tenantId];

        foreach (['category_name', 'color'] as $column) {
            if (array_key_exists($column, $data)) {
                $set[] = "{$column} = :{$column}";
                $params[$column] = $data[$column];
            }
        }

        if (empty($set)) {
            return false;
        }

        $sql = 'UPDATE ticket_categories SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $categoryId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM ticket_categories WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $categoryId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    public function countTicketsInCategory(int $categoryId, int $tenantId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM tickets WHERE category_id = :category_id AND tenant_id = :tenant_id'
        );
        $stmt->execute(['category_id' => $categoryId, 'tenant_id' => $tenantId]);
        return (int) $stmt->fetchColumn();
    }
}
