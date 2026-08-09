<?php
/**
 * services/LeadRoutingService.php
 *
 * Sprint 03, Module 4 — Lead Capture & Auto-Routing Engine.
 *
 * Owns lead_routing_rules CRUD and the routing decision itself:
 * assignLead() is the engine — given a captured lead's data, it
 * evaluates the tenant's active rules in priority order (lowest
 * number first) and returns the first match; if nothing matches, it
 * falls back to round-robin across the tenant's active Sales Agents,
 * using lead_routing_state to remember whose turn is next so the
 * rotation is even instead of restarting from the same person.
 *
 * Kept separate from LeadService (which owns the leads table itself)
 * the same way ContactImportService is kept separate from
 * ContactService — routing is a distinct concern from lead CRUD.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/LeadRoutingRule.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';

class LeadRoutingService
{
    private PDO $db;
    private LeadRoutingRule $ruleModel;
    private User $userModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->db        = $db;
        $this->ruleModel = new LeadRoutingRule($db);
        $this->userModel = new User($db);
        $this->auditLog  = new AuditLog($db);
    }

    // -----------------------------------------------------------------
    // Rules CRUD
    // -----------------------------------------------------------------

    public function listRules(int $tenantId): array
    {
        return ['success' => true, 'rules' => $this->ruleModel->findByTenantId($tenantId)];
    }

    /** @param array $data rule_name, match_field, match_value, assign_to_user_id, priority, is_active */
    public function createRule(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $error = $this->validateRule($tenantId, $data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $ruleId = $this->ruleModel->create($tenantId, $data);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Lead Routing Rule Created',
            "Rule \"{$data['rule_name']}\" created.",
            'lead_routing_rule',
            $ruleId,
            $ip
        );

        return ['success' => true, 'rule' => $this->ruleModel->findByIdForTenant($ruleId, $tenantId)];
    }

    public function updateRule(int $ruleId, int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $existing = $this->ruleModel->findByIdForTenant($ruleId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Routing rule not found.'];
        }

        $merged = array_merge($existing, $data);
        $error  = $this->validateRule($tenantId, $merged);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $this->ruleModel->update($ruleId, $tenantId, $data);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Lead Routing Rule Updated',
            "Rule \"{$existing['rule_name']}\" updated.",
            'lead_routing_rule',
            $ruleId,
            $ip
        );

        return ['success' => true, 'rule' => $this->ruleModel->findByIdForTenant($ruleId, $tenantId)];
    }

    public function deleteRule(int $ruleId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->ruleModel->findByIdForTenant($ruleId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Routing rule not found.'];
        }

        $this->ruleModel->delete($ruleId, $tenantId);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Lead Routing Rule Deleted',
            "Rule \"{$existing['rule_name']}\" deleted.",
            'lead_routing_rule',
            $ruleId,
            $ip
        );

        return ['success' => true];
    }

    // -----------------------------------------------------------------
    // The engine
    // -----------------------------------------------------------------

    /**
     * @param array $leadData source, company, email (the fields rules
     *                         can match against)
     * @return array{user_id: ?int, rule_id: ?int, reason: string}
     *               user_id is null only when the tenant has no active
     *               Sales Agents at all to fall back to (lead stays
     *               unassigned).
     */
    public function assignLead(int $tenantId, array $leadData): array
    {
        $rule = $this->matchRule($tenantId, $leadData);
        if ($rule !== null) {
            return [
                'user_id' => (int) $rule['assign_to_user_id'],
                'rule_id' => (int) $rule['id'],
                'reason'  => "Matched rule \"{$rule['rule_name']}\".",
            ];
        }

        $userId = $this->nextRoundRobinAgent($tenantId);
        if ($userId === null) {
            return ['user_id' => null, 'rule_id' => null, 'reason' => 'No active Sales Agents available to assign.'];
        }

        $this->ruleModel->setLastAssignedUserId($tenantId, $userId);

        return ['user_id' => $userId, 'rule_id' => null, 'reason' => 'Assigned by round-robin (no routing rule matched).'];
    }

    private function matchRule(int $tenantId, array $leadData): ?array
    {
        $rules = $this->ruleModel->findActiveByTenantId($tenantId);

        foreach ($rules as $rule) {
            if ($this->ruleMatches($rule, $leadData)) {
                return $rule;
            }
        }

        return null;
    }

    private function ruleMatches(array $rule, array $leadData): bool
    {
        $matchValue = strtolower(trim($rule['match_value']));
        if ($matchValue === '') {
            return false;
        }

        switch ($rule['match_field']) {
            case 'source':
                return strtolower(trim((string) ($leadData['source'] ?? ''))) === $matchValue;

            case 'company':
                $company = strtolower(trim((string) ($leadData['company'] ?? '')));
                return $company !== '' && str_contains($company, $matchValue);

            case 'email_domain':
                $email = strtolower(trim((string) ($leadData['email'] ?? '')));
                if ($email === '' || !str_contains($email, '@')) {
                    return false;
                }
                $domain = substr($email, strpos($email, '@') + 1);
                return $domain === ltrim($matchValue, '@');

            default:
                return false;
        }
    }

    /** Rotates evenly across the tenant's active Sales Agents, ordered by id. */
    private function nextRoundRobinAgent(int $tenantId): ?int
    {
        $agents = array_values(array_filter(
            $this->userModel->findByTenantIdAndRole($tenantId, 'Sales Agent'),
            fn(array $u) => $u['status'] === 'active'
        ));

        if (empty($agents)) {
            return null;
        }

        usort($agents, fn(array $a, array $b) => $a['id'] <=> $b['id']);

        $lastAssigned = $this->ruleModel->getLastAssignedUserId($tenantId);
        if ($lastAssigned === null) {
            return (int) $agents[0]['id'];
        }

        $index = null;
        foreach ($agents as $i => $agent) {
            if ((int) $agent['id'] === $lastAssigned) {
                $index = $i;
                break;
            }
        }

        // Last-assigned agent may no longer be active/exist — restart from the top.
        $nextIndex = $index === null ? 0 : ($index + 1) % count($agents);

        return (int) $agents[$nextIndex]['id'];
    }

    private function validateRule(int $tenantId, array $data): ?string
    {
        if (empty(trim((string) ($data['rule_name'] ?? '')))) {
            return 'Rule name is required.';
        }
        if (!in_array($data['match_field'] ?? '', ['source', 'company', 'email_domain'], true)) {
            return 'Match field must be one of: source, company, email_domain.';
        }
        if (empty(trim((string) ($data['match_value'] ?? '')))) {
            return 'Match value is required.';
        }
        if (empty($data['assign_to_user_id']) || $this->userModel->findById($tenantId, (int) $data['assign_to_user_id']) === null) {
            return 'Selected assignee not found.';
        }
        return null;
    }
}
