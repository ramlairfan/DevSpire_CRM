<?php
/**
 * models/Role.php
 *
 * Data access for roles and the user_roles pivot table (RBAC).
 * The role catalog itself is global and pre-seeded by database.sql;
 * this class only reads roles and assigns them to users.
 */

declare(strict_types=1);

class Role
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function findByName(string $roleName): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM roles WHERE role_name = :name LIMIT 1');
        $stmt->execute(['name' => $roleName]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @return string[] role_name values held by this user, for populating the session at login. */
    public function getRolesForUser(int $userId): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.role_name FROM roles r
             INNER JOIN user_roles ur ON ur.role_id = r.id
             WHERE ur.user_id = :user_id'
        );
        $stmt->execute(['user_id' => $userId]);
        return array_column($stmt->fetchAll(), 'role_name');
    }

    public function assignToUser(int $userId, int $roleId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)'
        );
        $stmt->execute(['user_id' => $userId, 'role_id' => $roleId]);
    }

    /**
     * Guarantees the default role catalog exists (CRM-1.1 Part 1: "Create
     * default roles"). Idempotent — INSERT IGNORE against the unique
     * `role_name` key means this is a safe no-op on every call once the
     * roles are present, so it can run as part of every tenant
     * registration without ever duplicating a row.
     *
     * The role catalog here is global (shared across all tenants, not
     * tenant-scoped — see the class docblock), matching how it's already
     * used throughout the app: RoleMiddleware, the RBAC test suite, and
     * the "admin/rbac-test" route all check the role name "Tenant Admin".
     * That name is this project's existing equivalent of the spec's
     * generic "Admin" role, and "Sales Agent"/"Support Agent" are its
     * existing equivalents of a generic "Agent" role. Introducing
     * separate rows literally named "Admin"/"Agent" would fragment RBAC
     * (two different role names meaning the same thing) and break every
     * "Tenant Admin"-gated check already in place — so this seeds the
     * project's actual default roles instead of new, conflicting ones.
     */
    public function ensureDefaultRolesExist(): void
    {
        $stmt = $this->db->prepare('INSERT IGNORE INTO roles (role_name) VALUES (:name)');
        foreach (['Tenant Admin', 'Manager', 'Sales Agent', 'Support Agent', 'Super Admin'] as $roleName) {
            $stmt->execute(['name' => $roleName]);
        }
    }
}
