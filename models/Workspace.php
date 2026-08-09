<?php
/**
 * models/Workspace.php
 *
 * Data access for the workspaces table. Each tenant owns exactly
 * one workspace, which every future module (contacts, leads, tickets)
 * will be scoped to.
 */

declare(strict_types=1);

class Workspace
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function create(int $tenantId, string $workspaceName, ?string $supportEmail = null): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO workspaces (tenant_id, workspace_name, support_email) VALUES (:tenant_id, :name, :support_email)'
        );
        $stmt->execute([
            'tenant_id'     => $tenantId,
            'name'          => $workspaceName,
            'support_email' => $supportEmail,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function findByTenantId(int $tenantId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM workspaces WHERE tenant_id = :tenant_id');
        $stmt->execute(['tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Module 3 (CRM-1.1) Part 3 — marks a workspace as fully initialized
     * (default data seeded). Guarded by "initialized = 0" so a retry
     * after a partial failure can never double-mark or race with
     * another initialization attempt for the same workspace.
     *
     * @return bool true if this call was the one that marked it.
     */
    public function markInitialized(int $workspaceId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE workspaces SET initialized = 1, initialized_at = NOW() WHERE id = :id AND initialized = 0'
        );
        $stmt->execute(['id' => $workspaceId]);

        return $stmt->rowCount() === 1;
    }
}
