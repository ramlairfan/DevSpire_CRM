<?php
/**
 * models/WorkspaceSetting.php
 *
 * Data access for workspace_settings (Module 3 / CRM-1.1 Part 3).
 * Generic key/value store used to seed a workspace's default CRM
 * modules, default permission map, and default configuration.
 */

declare(strict_types=1);

class WorkspaceSetting
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Seeds a single default setting, only if it does not already
     * exist. Idempotent via INSERT IGNORE against the unique
     * (workspace_id, setting_key) key — safe to call on every
     * initialization retry without ever duplicating or overwriting
     * a value the tenant may since have customized.
     */
    public function setIfMissing(int $tenantId, int $workspaceId, string $key, string $value): void
    {
        $stmt = $this->db->prepare(
            'INSERT IGNORE INTO workspace_settings (tenant_id, workspace_id, setting_key, setting_value)
             VALUES (:tenant_id, :workspace_id, :setting_key, :setting_value)'
        );
        $stmt->execute([
            'tenant_id'     => $tenantId,
            'workspace_id'  => $workspaceId,
            'setting_key'   => $key,
            'setting_value' => $value,
        ]);
    }

    public function get(int $workspaceId, string $key): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT setting_value FROM workspace_settings WHERE workspace_id = :workspace_id AND setting_key = :setting_key LIMIT 1'
        );
        $stmt->execute(['workspace_id' => $workspaceId, 'setting_key' => $key]);
        $row = $stmt->fetch();
        return $row ? (string) $row['setting_value'] : null;
    }

    /** @return array<string,string> setting_key => setting_value for the given workspace. */
    public function allForWorkspace(int $workspaceId): array
    {
        $stmt = $this->db->prepare('SELECT setting_key, setting_value FROM workspace_settings WHERE workspace_id = :workspace_id');
        $stmt->execute(['workspace_id' => $workspaceId]);
        $settings = [];
        foreach ($stmt->fetchAll() as $row) {
            $settings[$row['setting_key']] = $row['setting_value'];
        }
        return $settings;
    }
}
