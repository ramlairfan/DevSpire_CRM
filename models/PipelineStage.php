<?php
/**
 * models/PipelineStage.php
 *
 * Data access for the pipeline_stages table. Sprint 03, Module 3 —
 * Configurable Pipeline Stages & Deal Movement.
 *
 * Every query is tenant-scoped, same convention as models/Account.php
 * and models/Contact.php. Models contain data access only — business
 * rules (default seeding, delete guards, reordering) live in
 * services/PipelineService.php.
 */

declare(strict_types=1);

class PipelineStage
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function countForTenant(int $tenantId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM pipeline_stages WHERE tenant_id = :tenant_id');
        $stmt->execute(['tenant_id' => $tenantId]);
        return (int) $stmt->fetchColumn();
    }

    /** @param array $stages each: stage_name, stage_order, probability, color, is_won, is_lost */
    public function seedDefaults(int $tenantId, array $stages): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO pipeline_stages (tenant_id, stage_name, stage_order, probability, color, is_won, is_lost)
             VALUES (:tenant_id, :stage_name, :stage_order, :probability, :color, :is_won, :is_lost)'
        );
        foreach ($stages as $stage) {
            $stmt->execute([
                'tenant_id'   => $tenantId,
                'stage_name'  => $stage['stage_name'],
                'stage_order' => $stage['stage_order'],
                'probability' => $stage['probability'],
                'color'       => $stage['color'],
                'is_won'      => $stage['is_won'] ? 1 : 0,
                'is_lost'     => $stage['is_lost'] ? 1 : 0,
            ]);
        }
    }

    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM pipeline_stages WHERE tenant_id = :tenant_id ORDER BY stage_order ASC, id ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function findByIdForTenant(int $stageId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM pipeline_stages WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['id' => $stageId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function nextOrder(int $tenantId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COALESCE(MAX(stage_order), 0) + 1 FROM pipeline_stages WHERE tenant_id = :tenant_id'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return (int) $stmt->fetchColumn();
    }

    public function create(int $tenantId, array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO pipeline_stages (tenant_id, stage_name, stage_order, probability, color, is_won, is_lost)
             VALUES (:tenant_id, :stage_name, :stage_order, :probability, :color, :is_won, :is_lost)'
        );
        $stmt->execute([
            'tenant_id'   => $tenantId,
            'stage_name'  => $data['stage_name'],
            'stage_order' => $data['stage_order'],
            'probability' => $data['probability'] ?? 0,
            'color'       => $data['color'] ?? '#0e7c86',
            'is_won'      => !empty($data['is_won']) ? 1 : 0,
            'is_lost'     => !empty($data['is_lost']) ? 1 : 0,
        ]);
        return (int) $this->db->lastInsertId();
    }

    /** @param array $data Only present keys are updated. */
    public function update(int $stageId, int $tenantId, array $data): bool
    {
        $columns = ['stage_name', 'stage_order', 'probability', 'color', 'is_won', 'is_lost'];

        $set    = [];
        $params = ['id' => $stageId, 'tenant_id' => $tenantId];

        foreach ($columns as $column) {
            if (array_key_exists($column, $data)) {
                $set[] = "{$column} = :{$column}";
                $value = $data[$column];
                if (in_array($column, ['is_won', 'is_lost'], true)) {
                    $value = $value ? 1 : 0;
                }
                $params[$column] = $value;
            }
        }

        if (empty($set)) {
            return false;
        }

        $sql = 'UPDATE pipeline_stages SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    /** Bulk order update: [stage_id => new_order]. Used by drag-to-reorder in the settings UI. */
    public function reorder(int $tenantId, array $orderMap): void
    {
        $stmt = $this->db->prepare(
            'UPDATE pipeline_stages SET stage_order = :stage_order WHERE id = :id AND tenant_id = :tenant_id'
        );
        foreach ($orderMap as $stageId => $order) {
            $stmt->execute(['stage_order' => $order, 'id' => (int) $stageId, 'tenant_id' => $tenantId]);
        }
    }

    public function delete(int $stageId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM pipeline_stages WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $stageId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    /** How many deals currently sit in this stage — guards against deleting a stage in use. */
    public function countDealsInStage(int $stageId, int $tenantId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM deals WHERE stage_id = :stage_id AND tenant_id = :tenant_id'
        );
        $stmt->execute(['stage_id' => $stageId, 'tenant_id' => $tenantId]);
        return (int) $stmt->fetchColumn();
    }

    /** Reassigns every deal in $fromStageId to $toStageId (used when deleting a stage with a "move deals to" choice). */
    public function reassignDeals(int $fromStageId, int $toStageId, int $tenantId): int
    {
        $stmt = $this->db->prepare(
            'UPDATE deals SET stage_id = :to_stage WHERE stage_id = :from_stage AND tenant_id = :tenant_id'
        );
        $stmt->execute(['to_stage' => $toStageId, 'from_stage' => $fromStageId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount();
    }

    /** First stage in tenant order — used as the default stage for a newly created or converted deal. */
    public function findFirstForTenant(int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM pipeline_stages WHERE tenant_id = :tenant_id ORDER BY stage_order ASC, id ASC LIMIT 1'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }
}
