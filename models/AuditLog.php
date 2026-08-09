<?php
/**
 * models/AuditLog.php
 *
 * Data access for audit_log. Sprint 01 required logging four events
 * (Tenant Created, Workspace Created, User Created, Role Assigned —
 * see services/TenantService.php). Sprint 02, Module 3 (CRM-2.1)
 * Part 3 expands the CRM audit trail (Contact/Account Created/
 * Updated/Deleted, Duplicate Detected, Duplicate Override,
 * Relationship Created/Updated/Removed) and adds entity_type/
 * entity_id/ip_address/metadata columns — see migration 009. All
 * four are optional/nullable specifically so this stays a pure
 * additive change: every existing call to record() with the original
 * 4-argument signature keeps working exactly as before.
 */

declare(strict_types=1);

class AuditLog
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param string|null $entityType e.g. 'contact', 'account'. Null for
     *                                 the pre-Part-3 tenant/user/billing
     *                                 events that aren't about one entity.
     * @param int|null    $entityId   The record's primary key, when
     *                                 $entityType is set.
     * @param string|null $ipAddress  Caller's IP, when available (see
     *                                 controllers — $_SERVER['REMOTE_ADDR']).
     * @param array|null  $metadata   Small structured extra context (e.g.
     *                                 which fields matched a duplicate).
     *                                 JSON-encoded as-is; keep it small.
     */
    public function record(
        int $tenantId,
        ?int $userId,
        string $action,
        string $description = '',
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $ipAddress = null,
        ?array $metadata = null
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO audit_log (tenant_id, user_id, action, entity_type, entity_id, description, ip_address, metadata)
             VALUES (:tenant_id, :user_id, :action, :entity_type, :entity_id, :description, :ip_address, :metadata)'
        );
        $stmt->execute([
            'tenant_id'   => $tenantId,
            'user_id'     => $userId,
            'action'      => $action,
            'entity_type' => $entityType,
            'entity_id'   => $entityId,
            'description' => $description,
            'ip_address'  => $ipAddress,
            'metadata'    => $metadata !== null ? json_encode($metadata) : null,
        ]);
    }

    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM audit_log WHERE tenant_id = :tenant_id ORDER BY created_at DESC');
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    /**
     * Sprint 02, Module 3 (CRM-2.1) Part 3 — full audit history for one
     * record (e.g. every event logged against account #42), tenant-scoped.
     * Reusable by future modules (Leads, Opportunities, Helpdesk, ...) for
     * their own "activity history" panels.
     */
    public function findByEntity(int $tenantId, string $entityType, int $entityId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM audit_log
             WHERE tenant_id = :tenant_id AND entity_type = :entity_type AND entity_id = :entity_id
             ORDER BY created_at DESC'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'entity_type' => $entityType, 'entity_id' => $entityId]);
        return $stmt->fetchAll();
    }
}
