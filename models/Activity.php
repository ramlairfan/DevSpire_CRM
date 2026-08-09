<?php
/**
 * models/Activity.php
 *
 * Data access for the activities table. Sprint 06, Module 3, Part 1 —
 * Manual Call & Meeting Logging: Manual Activity Foundation & Database.
 *
 * Every query is tenant-scoped, same convention as models/Task.php
 * and models/Contact.php — no method here accepts an id without also
 * requiring a tenant_id. Business rules (activity type validation,
 * Contact tenant-ownership checks) live in services/ActivityService.php
 * — this model stays dumb, same "keep the model dumb" split
 * Task.php/Deal.php document.
 */

declare(strict_types=1);

class Activity
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param array $data contact_id, activity_type, notes?, outcome?
     */
    public function create(int $tenantId, array $data, ?int $userId): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO activities
                (tenant_id, contact_id, user_id, activity_type, notes, outcome)
             VALUES
                (:tenant_id, :contact_id, :user_id, :activity_type, :notes, :outcome)'
        );

        $stmt->execute([
            'tenant_id'     => $tenantId,
            'contact_id'    => $data['contact_id'],
            'user_id'       => $userId,
            'activity_type' => $data['activity_type'],
            'notes'         => $data['notes'] ?? null,
            'outcome'       => $data['outcome'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Single activity, tenant-scoped, with the logging user's name joined in — same shape Task::findByIdForTenant() joins in assignee/linked-record names. */
    public function findByIdForTenant(int $activityId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT activities.*,
                    users.name AS logged_by_name
             FROM activities
             LEFT JOIN users ON users.id = activities.user_id AND users.tenant_id = activities.tenant_id
             WHERE activities.id = :id AND activities.tenant_id = :tenant_id
             LIMIT 1'
        );
        $stmt->execute(['id' => $activityId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * All activities logged against one Contact, tenant-scoped,
     * newest first. Foundation for Part 3's chronological timeline —
     * not wired into any view yet.
     */
    public function findByContactForTenant(int $contactId, int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT activities.*,
                    users.name AS logged_by_name
             FROM activities
             LEFT JOIN users ON users.id = activities.user_id AND users.tenant_id = activities.tenant_id
             WHERE activities.contact_id = :contact_id AND activities.tenant_id = :tenant_id
             ORDER BY activities.created_at DESC'
        );
        $stmt->execute(['contact_id' => $contactId, 'tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }
}
