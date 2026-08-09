<?php
/**
 * models/Notification.php
 *
 * Data access for the notifications table (database notification
 * channel for reminders, grace-period, and suspension events).
 */

declare(strict_types=1);

class Notification
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function create(int $tenantId, ?int $userId, string $type, string $title, string $message): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO notifications (tenant_id, user_id, type, title, message) VALUES (:tenant_id, :user_id, :type, :title, :message)'
        );
        $stmt->execute([
            'tenant_id' => $tenantId,
            'user_id'   => $userId,
            'type'      => $type,
            'title'     => $title,
            'message'   => $message,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function findByTenantId(int $tenantId, int $limit = 20): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM notifications WHERE tenant_id = :tenant_id ORDER BY created_at DESC LIMIT ' . (int) $limit
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }
}
