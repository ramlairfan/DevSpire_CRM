<?php
/**
 * services/AuthService.php
 *
 * Login is necessarily a cross-tenant lookup at the entry point (the
 * client supplies which organization they belong to), but everything
 * downstream of a successful login uses only the tenant_id written
 * into the session — never a client-supplied tenant_id.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Role.php';

class AuthService
{
    private Tenant $tenantModel;
    private User $userModel;
    private Role $roleModel;

    public function __construct(PDO $db)
    {
        $this->tenantModel = new Tenant($db);
        $this->userModel   = new User($db);
        $this->roleModel   = new Role($db);
    }

    /**
     * @return array{tenant_id:int, user_id:int, name:string, roles:string[]}|null
     *         null on any failure — deliberately the same generic result whether
     *         the organization, the email, or the password was wrong, so a login
     *         form can't be used to enumerate which organizations exist.
     */
    public function attemptLogin(string $organizationName, string $email, string $password): ?array
    {
        $tenant = $this->tenantModel->findByName($organizationName);
        if ($tenant === null || $tenant['status'] !== 'active') {
            return null;
        }

        $user = $this->userModel->findByEmailInTenant((int) $tenant['id'], strtolower($email));
        if ($user === null || $user['status'] !== 'active') {
            return null;
        }

        if (!password_verify($password, $user['password'])) {
            return null;
        }

        return [
            'tenant_id' => (int) $tenant['id'],
            'user_id'   => (int) $user['id'],
            'name'      => $user['name'],
            'roles'     => $this->roleModel->getRolesForUser((int) $user['id']),
        ];
    }
}
