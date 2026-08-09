<?php
/**
 * models/Plan.php
 *
 * Data access for the global plans catalog (Sprint 01 - Module 2,
 * Phase 1: subscription foundation only).
 */

declare(strict_types=1);

class Plan
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function findByName(string $planName): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM plans WHERE plan_name = :name LIMIT 1');
        $stmt->execute(['name' => $planName]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findById(int $planId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM plans WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $planId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Full catalog, ordered cheapest first — used by the upgrade/downgrade comparison page. */
    public function all(): array
    {
        $stmt = $this->db->query('SELECT * FROM plans ORDER BY price ASC');
        return $stmt->fetchAll();
    }
}
