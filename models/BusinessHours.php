<?php
/**
 * models/BusinessHours.php
 *
 * Data access for business_hours_settings + business_working_days.
 * Sprint 05 — Module 2, Part 2: Business Hours & SLA Countdown Engine.
 * Tenant-scoped throughout, same convention as every other model.
 * Business rules (validation) live in services/BusinessHoursService.php.
 */

declare(strict_types=1);

class BusinessHours
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Returns the tenant's business_hours_settings row, or sane
     * built-in defaults (enabled, 09:00-18:00, no lunch break) if the
     * tenant hasn't saved one yet — migration 015 seeds a default row
     * for every tenant that existed at migration time, but a tenant
     * created afterward has no row until it visits the settings page.
     */
    public function getSettings(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM business_hours_settings WHERE tenant_id = :tenant_id LIMIT 1');
        $stmt->execute(['tenant_id' => $tenantId]);
        $row = $stmt->fetch();

        if ($row) {
            return $row;
        }

        return [
            'tenant_id'            => $tenantId,
            'is_enabled'           => 1,
            'opening_time'         => '09:00:00',
            'closing_time'         => '18:00:00',
            'lunch_break_enabled'  => 0,
            'lunch_start_time'     => null,
            'lunch_end_time'       => null,
        ];
    }

    public function saveSettings(int $tenantId, array $data): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO business_hours_settings
                (tenant_id, is_enabled, opening_time, closing_time, lunch_break_enabled, lunch_start_time, lunch_end_time)
             VALUES
                (:tenant_id, :is_enabled, :opening_time, :closing_time, :lunch_break_enabled, :lunch_start_time, :lunch_end_time)
             ON DUPLICATE KEY UPDATE
                is_enabled = VALUES(is_enabled),
                opening_time = VALUES(opening_time),
                closing_time = VALUES(closing_time),
                lunch_break_enabled = VALUES(lunch_break_enabled),
                lunch_start_time = VALUES(lunch_start_time),
                lunch_end_time = VALUES(lunch_end_time)'
        );
        $stmt->execute([
            'tenant_id'           => $tenantId,
            'is_enabled'          => (int) (bool) $data['is_enabled'],
            'opening_time'        => $data['opening_time'],
            'closing_time'        => $data['closing_time'],
            'lunch_break_enabled' => (int) (bool) ($data['lunch_break_enabled'] ?? false),
            'lunch_start_time'    => $data['lunch_break_enabled'] ? ($data['lunch_start_time'] ?? null) : null,
            'lunch_end_time'      => $data['lunch_break_enabled'] ? ($data['lunch_end_time'] ?? null) : null,
        ]);
    }

    /** @return int[] Working days for the tenant, 0 (Sunday) .. 6 (Saturday). Empty array = every day treated as non-working. */
    public function getWorkingDays(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT day_of_week FROM business_working_days WHERE tenant_id = :tenant_id ORDER BY day_of_week ASC');
        $stmt->execute(['tenant_id' => $tenantId]);
        return array_map('intval', array_column($stmt->fetchAll(), 'day_of_week'));
    }

    /** @param int[] $days 0 (Sunday) .. 6 (Saturday) */
    public function setWorkingDays(int $tenantId, array $days): void
    {
        $this->db->beginTransaction();
        try {
            $del = $this->db->prepare('DELETE FROM business_working_days WHERE tenant_id = :tenant_id');
            $del->execute(['tenant_id' => $tenantId]);

            if (!empty($days)) {
                $insert = $this->db->prepare('INSERT INTO business_working_days (tenant_id, day_of_week) VALUES (:tenant_id, :day_of_week)');
                foreach (array_unique($days) as $day) {
                    $insert->execute(['tenant_id' => $tenantId, 'day_of_week' => (int) $day]);
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
