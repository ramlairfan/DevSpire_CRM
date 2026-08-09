<?php
/**
 * services/TicketRoutingService.php
 *
 * Sprint 04 — Ticket Categorization & Priority System.
 *
 * Owns ticket_routing_rules CRUD and the categorization decision
 * itself: categorize() evaluates the tenant's active rules in
 * priority order against the inbound ticket's sender/subject and
 * returns the first match's category/priority/assignee. Unlike lead
 * routing (which only assigns an owner), a ticket rule can set
 * category and/or priority independently of assignment — a rule may
 * only set priority (e.g. subject contains "down" -> urgent) without
 * forcing an assignee, so the caller (TicketService) merges whichever
 * fields the matched rule actually set with its own defaults.
 *
 * Falls back to round-robin across active Support Agents for
 * assignment when no rule matches (or a matching rule didn't specify
 * an assignee), same mechanism as LeadRoutingService.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/TicketRoutingRule.php';
require_once __DIR__ . '/../models/TicketCategory.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';

class TicketRoutingService
{
    private PDO $db;
    private TicketRoutingRule $ruleModel;
    private TicketCategory $categoryModel;
    private User $userModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->db            = $db;
        $this->ruleModel     = new TicketRoutingRule($db);
        $this->categoryModel = new TicketCategory($db);
        $this->userModel     = new User($db);
        $this->auditLog      = new AuditLog($db);
    }

    // -----------------------------------------------------------------
    // Rules CRUD
    // -----------------------------------------------------------------

    public function listRules(int $tenantId): array
    {
        return ['success' => true, 'rules' => $this->ruleModel->findByTenantId($tenantId)];
    }

    public function createRule(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $error = $this->validateRule($tenantId, $data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $ruleId = $this->ruleModel->create($tenantId, $data);

        $this->auditLog->record($tenantId, $actorId, 'Ticket Routing Rule Created', "Rule \"{$data['rule_name']}\" created.", 'ticket_routing_rule', $ruleId, $ip);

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

        $this->auditLog->record($tenantId, $actorId, 'Ticket Routing Rule Updated', "Rule \"{$existing['rule_name']}\" updated.", 'ticket_routing_rule', $ruleId, $ip);

        return ['success' => true, 'rule' => $this->ruleModel->findByIdForTenant($ruleId, $tenantId)];
    }

    public function deleteRule(int $ruleId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->ruleModel->findByIdForTenant($ruleId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Routing rule not found.'];
        }

        $this->ruleModel->delete($ruleId, $tenantId);

        $this->auditLog->record($tenantId, $actorId, 'Ticket Routing Rule Deleted', "Rule \"{$existing['rule_name']}\" deleted.", 'ticket_routing_rule', $ruleId, $ip);

        return ['success' => true];
    }

    // -----------------------------------------------------------------
    // The engine
    // -----------------------------------------------------------------

    /**
     * @param array $ticketData requester_email, subject
     * @return array{category_id: ?int, priority: ?string, user_id: ?int,
     *               rule_id: ?int, reason: string}
     *               category_id/priority/user_id are null when nothing
     *               determined them — TicketService fills defaults.
     */
    public function categorize(int $tenantId, array $ticketData): array
    {
        $rule = $this->matchRule($tenantId, $ticketData);

        if ($rule !== null) {
            $userId = $rule['assign_to_user_id'] !== null ? (int) $rule['assign_to_user_id'] : $this->nextRoundRobinAgent($tenantId);
            if ($userId !== null && $rule['assign_to_user_id'] === null) {
                $this->ruleModel->setLastAssignedUserId($tenantId, $userId);
            }

            return [
                'category_id' => $rule['set_category_id'] !== null ? (int) $rule['set_category_id'] : null,
                'priority'    => $rule['set_priority'],
                'user_id'     => $userId,
                'rule_id'     => (int) $rule['id'],
                'reason'      => "Matched rule \"{$rule['rule_name']}\".",
            ];
        }

        $userId = $this->nextRoundRobinAgent($tenantId);
        if ($userId !== null) {
            $this->ruleModel->setLastAssignedUserId($tenantId, $userId);
        }

        return [
            'category_id' => null,
            'priority'    => null,
            'user_id'     => $userId,
            'rule_id'     => null,
            'reason'      => $userId !== null
                ? 'Assigned by round-robin (no routing rule matched).'
                : 'No routing rule matched and no active Support Agents to fall back to.',
        ];
    }

    private function matchRule(int $tenantId, array $ticketData): ?array
    {
        foreach ($this->ruleModel->findActiveByTenantId($tenantId) as $rule) {
            if ($this->ruleMatches($rule, $ticketData)) {
                return $rule;
            }
        }
        return null;
    }

    private function ruleMatches(array $rule, array $ticketData): bool
    {
        $matchValue = strtolower(trim($rule['match_value']));
        if ($matchValue === '') {
            return false;
        }

        switch ($rule['match_field']) {
            case 'sender_email':
                return strtolower(trim((string) ($ticketData['requester_email'] ?? ''))) === $matchValue;

            case 'sender_domain':
                $email = strtolower(trim((string) ($ticketData['requester_email'] ?? '')));
                if ($email === '' || !str_contains($email, '@')) {
                    return false;
                }
                $domain = substr($email, strpos($email, '@') + 1);
                return $domain === ltrim($matchValue, '@');

            case 'subject_keyword':
                $subject = strtolower(trim((string) ($ticketData['subject'] ?? '')));
                return $subject !== '' && str_contains($subject, $matchValue);

            default:
                return false;
        }
    }

    /** Rotates evenly across the tenant's active Support Agents, ordered by id. */
    private function nextRoundRobinAgent(int $tenantId): ?int
    {
        $agents = array_values(array_filter(
            $this->userModel->findByTenantIdAndRole($tenantId, 'Support Agent'),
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

        $nextIndex = $index === null ? 0 : ($index + 1) % count($agents);

        return (int) $agents[$nextIndex]['id'];
    }

    private function validateRule(int $tenantId, array $data): ?string
    {
        if (empty(trim((string) ($data['rule_name'] ?? '')))) {
            return 'Rule name is required.';
        }
        if (!in_array($data['match_field'] ?? '', ['sender_email', 'sender_domain', 'subject_keyword'], true)) {
            return 'Match field must be one of: sender_email, sender_domain, subject_keyword.';
        }
        if (empty(trim((string) ($data['match_value'] ?? '')))) {
            return 'Match value is required.';
        }
        if (!empty($data['set_category_id']) && $this->categoryModel->findByIdForTenant((int) $data['set_category_id'], $tenantId) === null) {
            return 'Selected category not found.';
        }
        if (!empty($data['set_priority']) && !in_array($data['set_priority'], ['low', 'medium', 'high', 'urgent'], true)) {
            return 'Priority must be one of: low, medium, high, urgent.';
        }
        if (!empty($data['assign_to_user_id']) && $this->userModel->findById($tenantId, (int) $data['assign_to_user_id']) === null) {
            return 'Selected assignee not found.';
        }
        if (empty($data['set_category_id']) && empty($data['set_priority']) && empty($data['assign_to_user_id'])) {
            return 'A rule must set at least a category, a priority, or an assignee.';
        }
        return null;
    }
}
