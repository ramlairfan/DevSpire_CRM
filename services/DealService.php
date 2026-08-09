<?php
/**
 * services/DealService.php
 *
 * Sprint 03, Module 3 — Configurable Pipeline Stages & Deal Movement.
 *
 * Business rules for deals: CRUD, tenant-ownership validation of the
 * linked account/contact/owner/stage, and the "Deal Movement" flow —
 * moveDeal() — which is the module's core piece: dragging a card
 * between kanban columns hits this, validates the target stage
 * belongs to the tenant, derives status from the target stage's
 * is_won/is_lost flags, and logs a "Deal Stage Changed" audit event
 * (metadata: from_stage/to_stage) so DealController::timeline() can
 * show a full movement history per deal — reusing audit_log exactly
 * the way Contact Activity Timeline (Sprint 03, Module 1) already
 * does, no new history table needed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Deal.php';
require_once __DIR__ . '/../models/PipelineStage.php';
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/PipelineService.php';

class DealService
{
    private PDO $db;
    private Deal $dealModel;
    private PipelineStage $stageModel;
    private Account $accountModel;
    private Contact $contactModel;
    private User $userModel;
    private AuditLog $auditLog;
    private PipelineService $pipelineService;

    public function __construct(PDO $db)
    {
        $this->db              = $db;
        $this->dealModel       = new Deal($db);
        $this->stageModel      = new PipelineStage($db);
        $this->accountModel    = new Account($db);
        $this->contactModel    = new Contact($db);
        $this->userModel       = new User($db);
        $this->auditLog        = new AuditLog($db);
        $this->pipelineService = new PipelineService($db);
    }

    public function getBoard(int $tenantId): array
    {
        $this->pipelineService->ensureDefaultStages($tenantId);

        $stages   = $this->stageModel->findByTenantId($tenantId);
        $deals    = $this->dealModel->findAllForBoard($tenantId);
        $totals   = $this->dealModel->sumValueByStage($tenantId);

        $byStage = [];
        foreach ($deals as $deal) {
            $byStage[(int) $deal['stage_id']][] = $deal;
        }

        $board = [];
        foreach ($stages as $stage) {
            $stageId = (int) $stage['id'];
            $board[] = [
                'stage'       => $stage,
                'deals'       => $byStage[$stageId] ?? [],
                'total_value' => $totals[$stageId]['total_value'] ?? 0.0,
                'total_count' => $totals[$stageId]['total_count'] ?? 0,
            ];
        }

        return ['success' => true, 'board' => $board];
    }

    public function listDeals(
        int $tenantId,
        int $page,
        int $perPage,
        ?string $search,
        ?string $status,
        ?int $stageId,
        ?int $ownerId
    ): array {
        $page    = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $offset  = ($page - 1) * $perPage;

        $result = $this->dealModel->findByTenantId($tenantId, $perPage, $offset, $search, $status, $stageId, $ownerId);

        return [
            'success'  => true,
            'deals'    => $result['rows'],
            'total'    => $result['total'],
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    public function getDeal(int $dealId, int $tenantId): array
    {
        $deal = $this->dealModel->findByIdForTenant($dealId, $tenantId);
        if ($deal === null) {
            return ['success' => false, 'message' => 'Deal not found.'];
        }
        return ['success' => true, 'deal' => $deal];
    }

    /** Reuses AuditLog::findByEntity — identical pattern to ContactService::getActivityTimeline(). */
    public function getDealTimeline(int $dealId, int $tenantId): array
    {
        $deal = $this->dealModel->findByIdForTenant($dealId, $tenantId);
        if ($deal === null) {
            return ['success' => false, 'message' => 'Deal not found.'];
        }

        $events = $this->auditLog->findByEntity($tenantId, 'deal', $dealId);

        $userIds = array_unique(array_filter(array_column($events, 'user_id')));
        $actors  = [];
        foreach ($userIds as $userId) {
            $user = $this->userModel->findById($tenantId, (int) $userId);
            $actors[(int) $userId] = $user['name'] ?? 'Unknown user';
        }

        $timeline = array_map(function (array $event) use ($actors): array {
            return [
                'action'      => $event['action'],
                'description' => $event['description'],
                'actor_name'  => $event['user_id'] ? ($actors[(int) $event['user_id']] ?? 'Unknown user') : 'System',
                'created_at'  => $event['created_at'],
                'metadata'    => $event['metadata'] ? json_decode($event['metadata'], true) : null,
            ];
        }, $events);

        return ['success' => true, 'timeline' => $timeline];
    }

    /**
     * @param array $data title, account_id, contact_id, stage_id, value,
     *                     currency, expected_close_date, owner_id, notes
     */
    public function createDeal(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $this->pipelineService->ensureDefaultStages($tenantId);

        $error = $this->validateRelations($tenantId, $data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        if (empty($data['stage_id'])) {
            $first = $this->stageModel->findFirstForTenant($tenantId);
            $data['stage_id'] = $first['id'] ?? null;
        }
        if (empty($data['stage_id'])) {
            return ['success' => false, 'message' => 'No pipeline stage is configured for this tenant yet.'];
        }

        $stage = $this->stageModel->findByIdForTenant((int) $data['stage_id'], $tenantId);
        $data['status'] = $this->statusForStage($stage);

        $dealId = $this->dealModel->create($tenantId, $data, $actorId);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Deal Created',
            "Deal \"{$data['title']}\" created in stage \"{$stage['stage_name']}\".",
            'deal',
            $dealId,
            $ip
        );

        return ['success' => true, 'deal' => $this->dealModel->findByIdForTenant($dealId, $tenantId)];
    }

    /** Field edits (title, value, owner, dates, notes, account/contact links) — not stage movement. Use moveDeal() for that. */
    public function updateDeal(int $dealId, int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $existing = $this->dealModel->findByIdForTenant($dealId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Deal not found.'];
        }

        // Stage changes go through moveDeal() so status derivation and
        // the "Deal Stage Changed" audit event stay in one place.
        unset($data['stage_id'], $data['status']);

        $error = $this->validateRelations($tenantId, $data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $updated = $this->dealModel->update($dealId, $tenantId, $data, $actorId);
        if (!$updated) {
            return ['success' => false, 'message' => 'No changes were made.'];
        }

        $this->auditLog->record($tenantId, $actorId, 'Deal Updated', "Deal \"{$existing['title']}\" updated.", 'deal', $dealId, $ip);

        return ['success' => true, 'deal' => $this->dealModel->findByIdForTenant($dealId, $tenantId)];
    }

    /**
     * The "Deal Movement" flow. Moves a deal to a different pipeline
     * stage — this is what a kanban drag-and-drop, or an explicit
     * "Move to..." action, calls. Derives deals.status from the
     * target stage's is_won/is_lost flags (a deal dropped onto a
     * Closed Won column becomes status=won automatically — no
     * separate "mark as won" action needed). $lostReason is only
     * stored when the target stage is a lost stage.
     */
    public function moveDeal(int $dealId, int $tenantId, int $newStageId, ?string $lostReason, ?int $actorId, ?string $ip): array
    {
        $deal = $this->dealModel->findByIdForTenant($dealId, $tenantId);
        if ($deal === null) {
            return ['success' => false, 'message' => 'Deal not found.'];
        }

        $newStage = $this->stageModel->findByIdForTenant($newStageId, $tenantId);
        if ($newStage === null) {
            return ['success' => false, 'message' => 'Target pipeline stage not found.'];
        }

        if ((int) $deal['stage_id'] === $newStageId) {
            return ['success' => true, 'deal' => $deal, 'unchanged' => true];
        }

        $newStatus = $this->statusForStage($newStage);

        $update = ['stage_id' => $newStageId, 'status' => $newStatus];
        if ($newStatus === 'lost') {
            $update['lost_reason'] = $lostReason !== null && $lostReason !== '' ? $lostReason : null;
        } elseif ($newStatus === 'open') {
            // Moving a previously-lost/won deal back into an open stage clears the stale reason.
            $update['lost_reason'] = null;
        }

        $this->dealModel->update($dealId, $tenantId, $update, $actorId);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Deal Stage Changed',
            "Deal \"{$deal['title']}\" moved from \"{$deal['stage_name']}\" to \"{$newStage['stage_name']}\"."
                . ($newStatus === 'lost' && $update['lost_reason'] ? " Reason: {$update['lost_reason']}" : ''),
            'deal',
            $dealId,
            $ip,
            [
                'from_stage_id'   => (int) $deal['stage_id'],
                'from_stage_name' => $deal['stage_name'],
                'to_stage_id'     => $newStageId,
                'to_stage_name'   => $newStage['stage_name'],
                'new_status'      => $newStatus,
            ]
        );

        return ['success' => true, 'deal' => $this->dealModel->findByIdForTenant($dealId, $tenantId)];
    }

    public function deleteDeal(int $dealId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->dealModel->findByIdForTenant($dealId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Deal not found.'];
        }

        $this->dealModel->delete($dealId, $tenantId);

        $this->auditLog->record($tenantId, $actorId, 'Deal Deleted', "Deal \"{$existing['title']}\" deleted.", 'deal', $dealId, $ip);

        return ['success' => true];
    }

    private function statusForStage(?array $stage): string
    {
        if ($stage === null) {
            return 'open';
        }
        if (!empty($stage['is_won'])) {
            return 'won';
        }
        if (!empty($stage['is_lost'])) {
            return 'lost';
        }
        return 'open';
    }

    /** Confirms account_id/contact_id/owner_id/stage_id (whichever are present) belong to this tenant. */
    private function validateRelations(int $tenantId, array $data): ?string
    {
        if (!empty($data['account_id']) && $this->accountModel->findByIdForTenant((int) $data['account_id'], $tenantId) === null) {
            return 'Linked account not found.';
        }
        if (!empty($data['contact_id']) && $this->contactModel->findByIdForTenant((int) $data['contact_id'], $tenantId) === null) {
            return 'Linked contact not found.';
        }
        if (!empty($data['owner_id']) && $this->userModel->findById($tenantId, (int) $data['owner_id']) === null) {
            return 'Selected owner not found.';
        }
        if (!empty($data['stage_id']) && $this->stageModel->findByIdForTenant((int) $data['stage_id'], $tenantId) === null) {
            return 'Pipeline stage not found.';
        }
        return null;
    }
}
