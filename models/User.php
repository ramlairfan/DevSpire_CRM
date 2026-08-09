<?php
/**
 * models/User.php
 *
 * Data access for the users table. Users are always tenant-scoped;
 * every query in this class filters (or inserts) by tenant_id to
 * enforce data isolation at the model layer.
 */

declare(strict_types=1);

class User
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /** Returns true if this email is already used within the given tenant. */
    public function existsByEmailInTenant(int $tenantId, string $email): bool
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM users WHERE tenant_id = :tenant_id AND email = :email LIMIT 1'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'email' => $email]);
        return (bool) $stmt->fetch();
    }

    /** Full row (including password hash) for login. Scoped to tenant_id — never looked up by email alone. */
    public function findByEmailInTenant(int $tenantId, string $email): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM users WHERE tenant_id = :tenant_id AND email = :email LIMIT 1'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'email' => $email]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function create(int $tenantId, string $name, string $email, string $plainPassword): int
    {
        $hashedPassword = password_hash($plainPassword, PASSWORD_DEFAULT);

        $stmt = $this->db->prepare(
            'INSERT INTO users (tenant_id, name, email, password, status)
             VALUES (:tenant_id, :name, :email, :password, :status)'
        );
        $stmt->execute([
            'tenant_id' => $tenantId,
            'name'      => $name,
            'email'     => $email,
            'password'  => $hashedPassword,
            'status'    => 'active',
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Module 3 (CRM-1.1) Part 2 — looks up a user by id, scoped to tenant_id. */
    public function findById(int $tenantId, int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, name, email, status, created_at FROM users WHERE tenant_id = :tenant_id AND id = :id LIMIT 1'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'id' => $userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT id, name, email, status, created_at FROM users WHERE tenant_id = :tenant_id');
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function countByTenantId(int $tenantId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM users WHERE tenant_id = :tenant_id');
        $stmt->execute(['tenant_id' => $tenantId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Sprint 02, Module 1 (CRM-1.3) — tenant-scoped users holding a
     * given role (e.g. every "Tenant Admin" for a tenant, to notify on
     * suspension/reactivation). Same tenant-scoping convention as
     * every other method in this class.
     */
    public function findByTenantIdAndRole(int $tenantId, string $roleName): array
    {
        $stmt = $this->db->prepare(
            'SELECT u.id, u.name, u.email, u.status, u.created_at
             FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE u.tenant_id = :tenant_id AND r.role_name = :role_name'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'role_name' => $roleName]);
        return $stmt->fetchAll();
    }
}
