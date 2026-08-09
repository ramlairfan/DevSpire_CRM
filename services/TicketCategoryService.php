<?php
/**
 * services/TicketCategoryService.php
 *
 * Sprint 04 — Ticket Categorization & Priority System.
 *
 * Business rules for ticket_categories: CRUD plus a delete guard
 * that refuses to remove a category still assigned to tickets
 * unless the tickets are reassigned first — same pattern as
 * PipelineService::deleteStage()'s "move deals out first" guard.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/TicketCategory.php';
require_once __DIR__ . '/../models/AuditLog.php';

class TicketCategoryService
{
    private TicketCategory $categoryModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->categoryModel = new TicketCategory($db);
        $this->auditLog      = new AuditLog($db);
    }

    public function listCategories(int $tenantId): array
    {
        return ['success' => true, 'categories' => $this->categoryModel->findByTenantId($tenantId)];
    }

    public function createCategory(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        if (empty(trim((string) ($data['category_name'] ?? '')))) {
            return ['success' => false, 'message' => 'Category name is required.'];
        }

        $categoryId = $this->categoryModel->create($tenantId, $data);

        $this->auditLog->record($tenantId, $actorId, 'Ticket Category Created', "Category \"{$data['category_name']}\" created.", 'ticket_category', $categoryId, $ip);

        return ['success' => true, 'category' => $this->categoryModel->findByIdForTenant($categoryId, $tenantId)];
    }

    public function updateCategory(int $categoryId, int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $existing = $this->categoryModel->findByIdForTenant($categoryId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Category not found.'];
        }

        $updated = $this->categoryModel->update($categoryId, $tenantId, $data);
        if (!$updated) {
            return ['success' => false, 'message' => 'No changes were made.'];
        }

        $this->auditLog->record($tenantId, $actorId, 'Ticket Category Updated', "Category \"{$existing['category_name']}\" updated.", 'ticket_category', $categoryId, $ip);

        return ['success' => true, 'category' => $this->categoryModel->findByIdForTenant($categoryId, $tenantId)];
    }

    public function deleteCategory(int $categoryId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->categoryModel->findByIdForTenant($categoryId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Category not found.'];
        }

        $ticketCount = $this->categoryModel->countTicketsInCategory($categoryId, $tenantId);
        if ($ticketCount > 0) {
            return [
                'success'     => false,
                'message'     => "This category is used by {$ticketCount} ticket(s). Reassign them before deleting.",
                'ticket_count' => $ticketCount,
            ];
        }

        $this->categoryModel->delete($categoryId, $tenantId);

        $this->auditLog->record($tenantId, $actorId, 'Ticket Category Deleted', "Category \"{$existing['category_name']}\" deleted.", 'ticket_category', $categoryId, $ip);

        return ['success' => true];
    }
}
