<?php
/**
 * models/TicketResolutionSetting.php
 *
 * Data access for ticket_resolution_settings. Sprint 05 — Module 3,
 * Part 3: Ticket Resolution Workflow (Auto-Close & Customer Reopen
 * Window). Same one-row-per-tenant shape and get-with-defaults /
 * upsert convention as models/BusinessHours.php's getSettings()/
 * saveSettings() — tenant-scoped throughout. Business rules
 * (validation) live in services/TicketService.php.
 */

declare(strict_types=1);

class TicketResolutionSetting
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Returns the tenant's ticket_resolution_settings row, or sane
     * built-in defaults (auto-close enabled, 3 days; 7-day reopen
     * window) if the tenant hasn't saved one yet — migration 016
     * seeds a default row for every tenant that existed at migration
     * time, but a tenant created afterward has no row until it visits
     * the settings page.
     */
    public function getSettings(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM ticket_resolution_settings WHERE tenant_id = :tenant_id LIMIT 1');
        $stmt->execute(['tenant_id' => $tenantId]);
        $row = $stmt->fetch();

        if ($row) {
            return $row;
        }

        return [
            'tenant_id'          => $tenantId,
            'auto_close_enabled' => 1,
            'auto_close_days'    => 3,
            'reopen_window_days' => 7,
        ];
    }

    public function saveSettings(int $tenantId, array $data): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO ticket_resolution_settings (tenant_id, auto_close_enabled, auto_close_days, reopen_window_days)
             VALUES (:tenant_id, :auto_close_enabled, :auto_close_days, :reopen_window_days)
             ON DUPLICATE KEY UPDATE
                auto_close_enabled = VALUES(auto_close_enabled),
                auto_close_days = VALUES(auto_close_days),
                reopen_window_days = VALUES(reopen_window_days)'
        );
        $stmt->execute([
            'tenant_id'          => $tenantId,
            'auto_close_enabled' => (int) (bool) $data['auto_close_enabled'],
            'auto_close_days'    => (int) $data['auto_close_days'],
            'reopen_window_days' => (int) $data['reopen_window_days'],
        ]);
    }
}
