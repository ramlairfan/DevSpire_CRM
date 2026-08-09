<?php
/**
 * services/PipelineService.php
 *
 * Sprint 03, Module 3 — Configurable Pipeline Stages & Deal Movement.
 *
 * Business rules for pipeline_stages: default-stage seeding (new
 * tenants, and existing ones that predate migration 010), CRUD,
 * drag-to-reorder, and a delete guard that refuses to remove a stage
 * still holding deals unless the caller supplies a
 * reassign_to_stage_id to move them to first.
 *
 * Reuses AuditLog for a lightweight "Pipeline Stage" audit trail —
 * same entity_type/entity_id convention as accounts/contacts.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/PipelineStage.php';
require_once __DIR__ . '/../models/AuditLog.php';

class PipelineService
{
    private const DEFAULT_STAGES = [
        ['stage_name' => 'New',           'stage_order' => 1, 'probability' => 10,  'color' => '#6b7280', 'is_won' => 0, 'is_lost' => 0],
        ['stage_name' => 'Qualified',     'stage_order' => 2, 'probability' => 25,  'color' => '#0e7c86', 'is_won' => 0, 'is_lost' => 0],
        ['stage_name' => 'Proposal Sent', 'stage_order' => 3, 'probability' => 50,  'color' => '#2563eb', 'is_won' => 0, 'is_lost' => 0],
        ['stage_name' => 'Negotiation',   'stage_order' => 4, 'probability' => 75,  'color' => '#d97706', 'is_won' => 0, 'is_lost' => 0],
        ['stage_name' => 'Closed Won',    'stage_order' => 5, 'probability' => 100, 'color' => '#1b7a3d', 'is_won' => 1, 'is_lost' => 0],
        ['stage_name' => 'Closed Lost',   'stage_order' => 6, 'probability' => 0,   'color' => '#c0392b', 'is_won' => 0, 'is_lost' => 1],
    ];

    private PDO $db;
    private PipelineStage $stageModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->db         = $db;
        $this->stageModel = new PipelineStage($db);
        $this->auditLog   = new AuditLog($db);
    }

    /** Idempotent: seeds the six default stages only if the tenant has none yet. */
    public function ensureDefaultStages(int $tenantId): void
    {
        if ($this->stageModel->countForTenant($tenantId) > 0) {
            return;
        }
        $this->stageModel->seedDefaults($tenantId, self::DEFAULT_STAGES);
    }

    public function listStages(int $tenantId): array
    {
        $this->ensureDefaultStages($tenantId);
        return ['success' => true, 'stages' => $this->stageModel->findByTenantId($tenantId)];
    }

    public function createStage(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $data['stage_order'] = $data['stage_order'] ?? $this->stageModel->nextOrder($tenantId);
        $stageId = $this->stageModel->create($tenantId, $data);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Pipeline Stage Created',
            "Stage \"{$data['stage_name']}\" created.",
            'pipeline_stage',
            $stageId,
            $ip
        );

        return ['success' => true, 'stage' => $this->stageModel->findByIdForTenant($stageId, $tenantId)];
    }

    public function updateStage(int $stageId, int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $existing = $this->stageModel->findByIdForTenant($stageId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Pipeline stage not found.'];
        }

        $updated = $this->stageModel->update($stageId, $tenantId, $data);
        if (!$updated) {
            return ['success' => false, 'message' => 'No changes were made.'];
        }

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Pipeline Stage Updated',
            "Stage \"{$existing['stage_name']}\" updated.",
            'pipeline_stage',
            $stageId,
            $ip
        );

        return ['success' => true, 'stage' => $this->stageModel->findByIdForTenant($stageId, $tenantId)];
    }

    /** @param int[] $orderedStageIds Stage ids in the new left-to-right order. */
    public function reorderStages(int $tenantId, array $orderedStageIds, ?int $actorId, ?string $ip): array
    {
        $existingIds = array_column($this->stageModel->findByTenantId($tenantId), 'id');
        foreach ($orderedStageIds as $id) {
            if (!in_array((int) $id, $existingIds, true)) {
                return ['success' => false, 'message' => 'One or more stages do not belong to this tenant.'];
            }
        }

        $orderMap = [];
        foreach (array_values($orderedStageIds) as $index => $stageId) {
            $orderMap[(int) $stageId] = $index + 1;
        }
        $this->stageModel->reorder($tenantId, $orderMap);

        $this->auditLog->record($tenantId, $actorId, 'Pipeline Stages Reordered', '', 'pipeline_stage', null, $ip);

        return ['success' => true, 'stages' => $this->stageModel->findByTenantId($tenantId)];
    }

    /**
     * Deletes a stage. If deals still reference it, refuses unless
     * $reassignToStageId is supplied, in which case every deal in the
     * deleted stage is moved there first (a plain reassignment, not a
     * "Deal Movement" business event, so it does not write a
     * per-deal audit entry — the stage-deletion audit entry below
     * covers it).
     */
    public function deleteStage(int $stageId, int $tenantId, ?int $reassignToStageId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->stageModel->findByIdForTenant($stageId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Pipeline stage not found.'];
        }

        $dealCount = $this->stageModel->countDealsInStage($stageId, $tenantId);
        if ($dealCount > 0) {
            if ($reassignToStageId === null) {
                return [
                    'success'    => false,
                    'message'    => "This stage has {$dealCount} deal(s) in it. Choose another stage to move them to before deleting.",
                    'deal_count' => $dealCount,
                ];
            }

            $targetStage = $this->stageModel->findByIdForTenant($reassignToStageId, $tenantId);
            if ($targetStage === null) {
                return ['success' => false, 'message' => 'The stage to move deals into was not found.'];
            }
            if ($reassignToStageId === $stageId) {
                return ['success' => false, 'message' => 'Choose a different stage to move deals into.'];
            }

            $this->stageModel->reassignDeals($stageId, $reassignToStageId, $tenantId);
        }

        $this->stageModel->delete($stageId, $tenantId);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Pipeline Stage Deleted',
            "Stage \"{$existing['stage_name']}\" deleted." . ($dealCount > 0 ? " {$dealCount} deal(s) moved out." : ''),
            'pipeline_stage',
            $stageId,
            $ip
        );

        return ['success' => true];
    }
}
