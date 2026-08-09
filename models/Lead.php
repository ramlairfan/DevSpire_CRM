<?php
/**
 * models/Lead.php
 *
 * Data access for the leads table. Sprint 03, Module 4 — Lead
 * Capture & Auto-Routing Engine.
 *
 * Every query is tenant-scoped, same convention as every other model
 * in this project. Business rules (routing, conversion, validation)
 * live in services/LeadService.php and services/LeadRoutingService.php.
 */

declare(strict_types=1);

class Lead
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param array $data first_name, last_name, email, phone, company,
     *                     source, message, assigned_to, routed_by_rule_id
     */
    public function create(int $tenantId, array $data, ?int $createdBy): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO leads
                (tenant_id, first_name, last_name, email, phone, company, source, message,
                 status, assigned_to, routed_by_rule_id, created_by)
             VALUES
                (:tenant_id, :first_name, :last_name, :email, :phone, :company, :source, :message,
                 :status, :assigned_to, :routed_by_rule_id, :created_by)'
        );

        $stmt->execute([
            'tenant_id'         => $tenantId,
            'first_name'        => $data['first_name'],
            'last_name'         => $data['last_name'] ?? null,
            'email'             => $data['email'] ?? null,
            'phone'             => $data['phone'] ?? null,
            'company'           => $data['company'] ?? null,
            'source'            => $data['source'] ?? 'manual',
            'message'           => $data['message'] ?? null,
            'status'            => $data['status'] ?? 'new',
            'assigned_to'       => $data['assigned_to'] ?? null,
            'routed_by_rule_id' => $data['routed_by_rule_id'] ?? null,
            'created_by'        => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function findByIdForTenant(int $leadId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT leads.*, users.name AS assigned_to_name
             FROM leads
             LEFT JOIN users ON users.id = leads.assigned_to AND users.tenant_id = leads.tenant_id
             WHERE leads.id = :id AND leads.tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['id' => $leadId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array{rows: array, total: int}
     */
    public function findByTenantId(
        int $tenantId,
        int $limit,
        int $offset,
        ?string $search,
        ?string $status,
        ?int $assignedTo
    ): array {
        $where  = 'leads.tenant_id = :tenant_id';
        $params = ['tenant_id' => $tenantId];

        if ($search !== null && $search !== '') {
            $where .= ' AND (leads.first_name LIKE :search OR leads.last_name LIKE :search
                OR leads.email LIKE :search OR leads.company LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }
        if ($status !== null && $status !== '') {
            $where .= ' AND leads.status = :status';
            $params['status'] = $status;
        }
        if ($assignedTo !== null) {
            $where .= ' AND leads.assigned_to = :assigned_to';
            $params['assigned_to'] = $assignedTo;
        }

        $joinSql = ' FROM leads LEFT JOIN users ON users.id = leads.assigned_to AND users.tenant_id = leads.tenant_id';

        $countStmt = $this->db->prepare("SELECT COUNT(*) AS total {$joinSql} WHERE {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['total'];

        $stmt = $this->db->prepare(
            "SELECT leads.*, users.name AS assigned_to_name {$joinSql}
             WHERE {$where} ORDER BY leads.created_at DESC LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total];
    }

    /** @param array $data Same shape as create(); only present keys are updated. */
    public function update(int $leadId, int $tenantId, array $data): bool
    {
        $columns = [
            'first_name', 'last_name', 'email', 'phone', 'company', 'source', 'message',
            'status', 'assigned_to', 'routed_by_rule_id',
            'converted_account_id', 'converted_contact_id', 'converted_deal_id',
        ];

        $set    = [];
        $params = ['id' => $leadId, 'tenant_id' => $tenantId];

        foreach ($columns as $column) {
            if (array_key_exists($column, $data)) {
                $set[] = "{$column} = :{$column}";
                $params[$column] = $data[$column];
            }
        }

        if (empty($set)) {
            return false;
        }

        $sql = 'UPDATE leads SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $leadId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM leads WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $leadId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }
}
