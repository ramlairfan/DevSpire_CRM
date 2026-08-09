<?php
/**
 * services/SlaPolicyService.php
 *
 * Sprint 05 — Module 2, Part 1: SLA Policy Foundation.
 *
 * Business rules for sla_policies: required fields, valid
 * priority/category, non-negative time targets, duplicate
 * prevention (same tenant + priority + category), and tenant
 * isolation — same pattern as services/TicketCategoryService.php.
 *
 * Deliberately does NOT implement: countdown timers, business-hours/
 * holiday calculation, breach detection, reports, notifications,
 * or escalation. Those are later Module 2 parts.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/SlaPolicy.php';
require_once __DIR__ . '/../models/TicketCategory.php';
require_once __DIR__ . '/../models/AuditLog.php';

class SlaPolicyService
{
    private const PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    private SlaPolicy $policyModel;
    private TicketCategory $categoryModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->policyModel   = new SlaPolicy($db);
        $this->categoryModel = new TicketCategory($db);
        $this->auditLog      = new AuditLog($db);
    }

    public function listPolicies(int $tenantId): array
    {
        return ['success' => true, 'policies' => $this->policyModel->findByTenantId($tenantId)];
    }

    public function createPolicy(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $errors = $this->validate($tenantId, $data, false);
        if (!empty($errors)) {
            return ['success' => false, 'message' => reset($errors), 'errors' => $errors];
        }

        $categoryId = $data['category_id'] ?? null;

        $duplicate = $this->policyModel->findDuplicate($tenantId, $data['priority'], $categoryId);
        if ($duplicate !== null) {
            return ['success' => false, 'message' => 'An SLA policy for this priority and category already exists.'];
        }

        $policyId = $this->policyModel->create($tenantId, $data);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'SLA Policy Created',
            "SLA policy created for priority \"{$data['priority']}\".",
            'sla_policy',
            $policyId,
            $ip
        );

        return ['success' => true, 'policy' => $this->policyModel->findByIdForTenant($policyId, $tenantId)];
    }

    public function updatePolicy(int $policyId, int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $existing = $this->policyModel->findByIdForTenant($policyId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'SLA policy not found.'];
        }

        $errors = $this->validate($tenantId, $data, true);
        if (!empty($errors)) {
            return ['success' => false, 'message' => reset($errors), 'errors' => $errors];
        }

        $priority   = array_key_exists('priority', $data) ? $data['priority'] : $existing['priority'];
        $categoryId = array_key_exists('category_id', $data) ? $data['category_id'] : $existing['category_id'];

        $duplicate = $this->policyModel->findDuplicate($tenantId, $priority, $categoryId, $policyId);
        if ($duplicate !== null) {
            return ['success' => false, 'message' => 'An SLA policy for this priority and category already exists.'];
        }

        $updated = $this->policyModel->update($policyId, $tenantId, $data);
        if (!$updated) {
            return ['success' => false, 'message' => 'No changes were made.'];
        }

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'SLA Policy Updated',
            "SLA policy for priority \"{$priority}\" updated.",
            'sla_policy',
            $policyId,
            $ip
        );

        return ['success' => true, 'policy' => $this->policyModel->findByIdForTenant($policyId, $tenantId)];
    }

    public function deletePolicy(int $policyId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->policyModel->findByIdForTenant($policyId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'SLA policy not found.'];
        }

        $this->policyModel->delete($policyId, $tenantId);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'SLA Policy Deleted',
            "SLA policy for priority \"{$existing['priority']}\" deleted.",
            'sla_policy',
            $policyId,
            $ip
        );

        return ['success' => true];
    }

    /**
     * @param bool $partial true for update() — only validates fields
     *                       that were actually supplied.
     */
    private function validate(int $tenantId, array $data, bool $partial): array
    {
        $errors = [];

        if (!$partial || array_key_exists('priority', $data)) {
            if (empty($data['priority'])) {
                $errors['priority'] = 'Ticket priority is required.';
            } elseif (!in_array($data['priority'], self::PRIORITIES, true)) {
                $errors['priority'] = 'Invalid ticket priority.';
            }
        }

        if (array_key_exists('category_id', $data) && $data['category_id'] !== null) {
            $category = $this->categoryModel->findByIdForTenant((int) $data['category_id'], $tenantId);
            if ($category === null) {
                $errors['category_id'] = 'Invalid ticket category.';
            }
        }

        if (!$partial || array_key_exists('first_response_time_minutes', $data)) {
            if (!isset($data['first_response_time_minutes']) || $data['first_response_time_minutes'] === '') {
                $errors['first_response_time_minutes'] = 'First Response Time target is required.';
            } elseif (!is_numeric($data['first_response_time_minutes']) || (int) $data['first_response_time_minutes'] < 0) {
                $errors['first_response_time_minutes'] = 'First Response Time target cannot be negative.';
            }
        }

        if (!$partial || array_key_exists('resolution_time_minutes', $data)) {
            if (!isset($data['resolution_time_minutes']) || $data['resolution_time_minutes'] === '') {
                $errors['resolution_time_minutes'] = 'Resolution Time target is required.';
            } elseif (!is_numeric($data['resolution_time_minutes']) || (int) $data['resolution_time_minutes'] < 0) {
                $errors['resolution_time_minutes'] = 'Resolution Time target cannot be negative.';
            }
        }

        return $errors;
    }
}
