<?php
/**
 * models/Deal.php
 *
 * Data access for the deals table. Sprint 03, Module 3 — Configurable
 * Pipeline Stages & Deal Movement.
 *
 * Every query is tenant-scoped, same convention as models/Account.php
 * and models/Contact.php — no method here accepts an id without also
 * requiring a tenant_id. Business rules (stage-move validation,
 * won/lost status derivation, audit logging) live in
 * services/DealService.php.
 */

declare(strict_types=1);

class Deal
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param array $data title, account_id, contact_id, stage_id, value,
     *                     currency, expected_close_date, owner_id, notes
     */
    public function create(int $tenantId, array $data, ?int $createdBy): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO deals
                (tenant_id, title, account_id, contact_id, stage_id, value, currency,
                 expected_close_date, owner_id, status, notes, created_by, updated_by)
             VALUES
                (:tenant_id, :title, :account_id, :contact_id, :stage_id, :value, :currency,
                 :expected_close_date, :owner_id, :status, :notes, :created_by, :updated_by)'
        );

        $stmt->execute([
            'tenant_id'           => $tenantId,
            'title'               => $data['title'],
            'account_id'          => $data['account_id'] ?? null,
            'contact_id'          => $data['contact_id'] ?? null,
            'stage_id'            => $data['stage_id'],
            'value'               => $data['value'] ?? 0,
            'currency'            => $data['currency'] ?? 'USD',
            'expected_close_date' => $data['expected_close_date'] ?? null,
            'owner_id'            => $data['owner_id'] ?? null,
            'status'              => $data['status'] ?? 'open',
            'notes'               => $data['notes'] ?? null,
            'created_by'          => $createdBy,
            'updated_by'          => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function findByIdForTenant(int $dealId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT deals.*, pipeline_stages.stage_name, pipeline_stages.is_won, pipeline_stages.is_lost,
                    accounts.company_name AS account_name,
                    CONCAT(contacts.first_name, " ", contacts.last_name) AS contact_name
             FROM deals
             LEFT JOIN pipeline_stages ON pipeline_stages.id = deals.stage_id
             LEFT JOIN accounts ON accounts.id = deals.account_id AND accounts.tenant_id = deals.tenant_id
             LEFT JOIN contacts ON contacts.id = deals.contact_id AND contacts.tenant_id = deals.tenant_id
             WHERE deals.id = :id AND deals.tenant_id = :tenant_id
             LIMIT 1'
        );
        $stmt->execute(['id' => $dealId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Board view: every deal for the tenant, grouped client-side by
     * stage_id (kept as a flat list here — DealService groups it,
     * same "keep the model dumb" split used elsewhere in this project).
     */
    public function findAllForBoard(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT deals.*, accounts.company_name AS account_name,
                    CONCAT(contacts.first_name, " ", contacts.last_name) AS contact_name,
                    users.name AS owner_name
             FROM deals
             LEFT JOIN accounts ON accounts.id = deals.account_id AND accounts.tenant_id = deals.tenant_id
             LEFT JOIN contacts ON contacts.id = deals.contact_id AND contacts.tenant_id = deals.tenant_id
             LEFT JOIN users ON users.id = deals.owner_id AND users.tenant_id = deals.tenant_id
             WHERE deals.tenant_id = :tenant_id
             ORDER BY deals.updated_at DESC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    /**
     * Pagination-ready tenant listing (table view), optional search/
     * status/stage/owner filters. Same shape as Contact::findByTenantId().
     *
     * @return array{rows: array, total: int}
     */
    public function findByTenantId(
        int $tenantId,
        int $limit,
        int $offset,
        ?string $search,
        ?string $status,
        ?int $stageId,
        ?int $ownerId
    ): array {
        $where  = 'deals.tenant_id = :tenant_id';
        $params = ['tenant_id' => $tenantId];

        if ($search !== null && $search !== '') {
            $where .= ' AND (deals.title LIKE :search OR accounts.company_name LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }
        if ($status !== null && $status !== '') {
            $where .= ' AND deals.status = :status';
            $params['status'] = $status;
        }
        if ($stageId !== null) {
            $where .= ' AND deals.stage_id = :stage_id';
            $params['stage_id'] = $stageId;
        }
        if ($ownerId !== null) {
            $where .= ' AND deals.owner_id = :owner_id';
            $params['owner_id'] = $ownerId;
        }

        $joinSql = ' FROM deals
            LEFT JOIN accounts ON accounts.id = deals.account_id AND accounts.tenant_id = deals.tenant_id';

        $countStmt = $this->db->prepare("SELECT COUNT(*) AS total {$joinSql} WHERE {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['total'];

        $stmt = $this->db->prepare(
            "SELECT deals.*, accounts.company_name AS account_name, pipeline_stages.stage_name
             {$joinSql}
             LEFT JOIN pipeline_stages ON pipeline_stages.id = deals.stage_id
             WHERE {$where} ORDER BY deals.updated_at DESC LIMIT :limit OFFSET :offset"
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
    public function update(int $dealId, int $tenantId, array $data, ?int $updatedBy): bool
    {
        $columns = [
            'title', 'account_id', 'contact_id', 'stage_id', 'value', 'currency',
            'expected_close_date', 'owner_id', 'status', 'lost_reason', 'notes',
        ];

        $set    = [];
        $params = ['id' => $dealId, 'tenant_id' => $tenantId, 'updated_by' => $updatedBy];

        foreach ($columns as $column) {
            if (array_key_exists($column, $data)) {
                $set[] = "{$column} = :{$column}";
                $params[$column] = $data[$column];
            }
        }

        if (empty($set)) {
            return false;
        }

        $set[] = 'updated_by = :updated_by';
        $sql = 'UPDATE deals SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $dealId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM deals WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $dealId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    /** Open pipeline value grouped by stage — feeds the board's per-column totals. */
    public function sumValueByStage(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT stage_id, SUM(value) AS total_value, COUNT(*) AS total_count
             FROM deals WHERE tenant_id = :tenant_id AND status = "open" GROUP BY stage_id'
        );
        $stmt->execute(['tenant_id' => $tenantId]);

        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $result[(int) $row['stage_id']] = [
                'total_value' => (float) $row['total_value'],
                'total_count' => (int) $row['total_count'],
            ];
        }
        return $result;
    }
}
