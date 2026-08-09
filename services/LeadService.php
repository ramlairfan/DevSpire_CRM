<?php
/**
 * services/LeadService.php
 *
 * Sprint 03, Module 4 — Lead Capture & Auto-Routing Engine.
 *
 * Business rules for leads: capture (the entry point both the public
 * capture endpoint and the internal "Add Lead" form call), CRUD,
 * manual reassignment, and conversion into an Account/Contact/Deal.
 *
 * captureLead() is the single place a lead is ever created — it
 * always calls LeadRoutingService::assignLead() right after insert,
 * so every lead (whether it came from a public web form or was typed
 * in by an agent) goes through the same auto-routing engine.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Lead.php';
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/PipelineStage.php';
require_once __DIR__ . '/../models/Deal.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/LeadRoutingService.php';
require_once __DIR__ . '/PipelineService.php';

class LeadService
{
    private PDO $db;
    private Lead $leadModel;
    private Account $accountModel;
    private Contact $contactModel;
    private PipelineStage $stageModel;
    private Deal $dealModel;
    private User $userModel;
    private AuditLog $auditLog;
    private LeadRoutingService $routingService;
    private PipelineService $pipelineService;

    public function __construct(PDO $db)
    {
        $this->db              = $db;
        $this->leadModel       = new Lead($db);
        $this->accountModel    = new Account($db);
        $this->contactModel    = new Contact($db);
        $this->stageModel      = new PipelineStage($db);
        $this->dealModel       = new Deal($db);
        $this->userModel       = new User($db);
        $this->auditLog        = new AuditLog($db);
        $this->routingService  = new LeadRoutingService($db);
        $this->pipelineService = new PipelineService($db);
    }

    /**
     * The single lead-creation entry point. $actorId is null for
     * public/API captures (no session); set for leads an agent adds
     * manually from inside the app.
     */
    public function captureLead(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $error = $this->validate($data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $assignment = $this->routingService->assignLead($tenantId, $data);
        $data['assigned_to']       = $assignment['user_id'];
        $data['routed_by_rule_id'] = $assignment['rule_id'];

        $leadId = $this->leadModel->create($tenantId, $data, $actorId);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Lead Captured',
            "Lead \"{$data['first_name']}" . (!empty($data['last_name']) ? " {$data['last_name']}" : '') . "\" captured via {$data['source']}.",
            'lead',
            $leadId,
            $ip,
            ['source' => $data['source'] ?? 'manual']
        );

        if ($assignment['user_id'] !== null) {
            $this->auditLog->record(
                $tenantId,
                $actorId,
                'Lead Auto-Routed',
                $assignment['reason'],
                'lead',
                $leadId,
                $ip,
                ['assigned_to' => $assignment['user_id'], 'rule_id' => $assignment['rule_id']]
            );
        }

        return ['success' => true, 'lead' => $this->leadModel->findByIdForTenant($leadId, $tenantId)];
    }

    public function listLeads(int $tenantId, int $page, int $perPage, ?string $search, ?string $status, ?int $assignedTo): array
    {
        $page    = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $offset  = ($page - 1) * $perPage;

        $result = $this->leadModel->findByTenantId($tenantId, $perPage, $offset, $search, $status, $assignedTo);

        return ['success' => true, 'leads' => $result['rows'], 'total' => $result['total'], 'page' => $page, 'per_page' => $perPage];
    }

    public function getLead(int $leadId, int $tenantId): array
    {
        $lead = $this->leadModel->findByIdForTenant($leadId, $tenantId);
        if ($lead === null) {
            return ['success' => false, 'message' => 'Lead not found.'];
        }
        return ['success' => true, 'lead' => $lead];
    }

    /** Reuses AuditLog::findByEntity — same timeline pattern as Contacts/Deals. */
    public function getLeadTimeline(int $leadId, int $tenantId): array
    {
        $lead = $this->leadModel->findByIdForTenant($leadId, $tenantId);
        if ($lead === null) {
            return ['success' => false, 'message' => 'Lead not found.'];
        }

        $events  = $this->auditLog->findByEntity($tenantId, 'lead', $leadId);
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
            ];
        }, $events);

        return ['success' => true, 'timeline' => $timeline];
    }

    public function updateLead(int $leadId, int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $existing = $this->leadModel->findByIdForTenant($leadId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Lead not found.'];
        }

        if (isset($data['status']) && !in_array($data['status'], ['new', 'contacted', 'qualified', 'disqualified', 'converted'], true)) {
            return ['success' => false, 'message' => 'Invalid status.'];
        }

        $reassigning = array_key_exists('assigned_to', $data) && (int) $data['assigned_to'] !== (int) $existing['assigned_to'];

        if (!empty($data['assigned_to']) && $this->userModel->findById($tenantId, (int) $data['assigned_to']) === null) {
            return ['success' => false, 'message' => 'Selected assignee not found.'];
        }

        $updated = $this->leadModel->update($leadId, $tenantId, $data);
        if (!$updated) {
            return ['success' => false, 'message' => 'No changes were made.'];
        }

        $action = $reassigning ? 'Lead Reassigned' : 'Lead Updated';
        $this->auditLog->record($tenantId, $actorId, $action, "Lead updated.", 'lead', $leadId, $ip);

        return ['success' => true, 'lead' => $this->leadModel->findByIdForTenant($leadId, $tenantId)];
    }

    public function deleteLead(int $leadId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->leadModel->findByIdForTenant($leadId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Lead not found.'];
        }

        $this->leadModel->delete($leadId, $tenantId);

        $this->auditLog->record($tenantId, $actorId, 'Lead Deleted', "Lead \"{$existing['first_name']} {$existing['last_name']}\" deleted.", 'lead', $leadId, $ip);

        return ['success' => true];
    }

    /**
     * Converts a lead into an Account (if company given and no exact
     * match exists), a Contact, and optionally a Deal in the
     * tenant's first pipeline stage. Idempotent per lead — a lead
     * already converted cannot be converted again.
     */
    public function convertLead(int $leadId, int $tenantId, ?int $actorId, ?string $ip, bool $createDeal = false, ?float $dealValue = null, ?string $dealTitle = null): array
    {
        $lead = $this->leadModel->findByIdForTenant($leadId, $tenantId);
        if ($lead === null) {
            return ['success' => false, 'message' => 'Lead not found.'];
        }
        if ($lead['status'] === 'converted') {
            return ['success' => false, 'message' => 'This lead has already been converted.'];
        }

        $accountId = null;
        if (!empty($lead['company'])) {
            $matches = $this->accountModel->findByCompanyName($tenantId, $lead['company']);
            $accountId = !empty($matches) ? (int) $matches[0]['id'] : $this->accountModel->create($tenantId, ['company_name' => $lead['company']], $actorId);
        }

        $contactId = $this->contactModel->create($tenantId, [
            'account_id' => $accountId,
            'first_name' => $lead['first_name'],
            'last_name'  => $lead['last_name'] ?: '—',
            'email'      => $lead['email'],
            'phone'      => $lead['phone'],
            'notes'      => $lead['message'],
        ], $actorId);

        $dealId = null;
        if ($createDeal) {
            $this->pipelineService->ensureDefaultStages($tenantId);
            $firstStage = $this->stageModel->findFirstForTenant($tenantId);
            if ($firstStage !== null) {
                $dealId = $this->dealModel->create($tenantId, [
                    'title'      => $dealTitle ?: ($lead['company'] ?: trim($lead['first_name'] . ' ' . $lead['last_name'])) . ' — Opportunity',
                    'account_id' => $accountId,
                    'contact_id' => $contactId,
                    'stage_id'   => $firstStage['id'],
                    'value'      => $dealValue ?? 0,
                    'owner_id'   => $lead['assigned_to'],
                ], $actorId);
            }
        }

        $this->leadModel->update($leadId, $tenantId, [
            'status'               => 'converted',
            'converted_account_id' => $accountId,
            'converted_contact_id' => $contactId,
            'converted_deal_id'    => $dealId,
        ]);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Lead Converted',
            "Lead \"{$lead['first_name']} {$lead['last_name']}\" converted" . ($dealId ? ' with a new deal.' : '.'),
            'lead',
            $leadId,
            $ip,
            ['account_id' => $accountId, 'contact_id' => $contactId, 'deal_id' => $dealId]
        );

        return [
            'success'    => true,
            'lead'       => $this->leadModel->findByIdForTenant($leadId, $tenantId),
            'account_id' => $accountId,
            'contact_id' => $contactId,
            'deal_id'    => $dealId,
        ];
    }

    private function validate(array $data): ?string
    {
        if (empty(trim((string) ($data['first_name'] ?? '')))) {
            return 'First name is required.';
        }
        if (empty($data['email']) && empty($data['phone'])) {
            return 'Either an email or a phone number is required.';
        }
        if (!empty($data['email']) && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            return 'A valid email address is required.';
        }
        return null;
    }
}
