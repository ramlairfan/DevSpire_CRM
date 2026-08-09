<?php
/**
 * models/Account.php
 *
 * Data access for the accounts table. Sprint 02, Module 3 (CRM-2.1)
 * Part 1 — Contact & Account Management backend foundation.
 *
 * Every query is scoped by tenant_id (mirrors User::findByTenantId /
 * Invoice::findByIdForTenant) so one tenant can never read, update,
 * count, or delete another tenant's account records. No method in
 * this class accepts an id without also requiring a tenant_id.
 *
 * Models contain data access only — validation and business rules
 * live in services/AccountService.php.
 */

declare(strict_types=1);

class Account
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param array $data company_name, industry, website, phone, email,
     *                     billing_address, shipping_address, city, state,
     *                     country, postal_code, notes, status
     */
    public function create(int $tenantId, array $data, ?int $createdBy): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO accounts
                (tenant_id, company_name, industry, website, phone, email,
                 billing_address, shipping_address, city, state, country, postal_code,
                 notes, status, created_by, updated_by)
             VALUES
                (:tenant_id, :company_name, :industry, :website, :phone, :email,
                 :billing_address, :shipping_address, :city, :state, :country, :postal_code,
                 :notes, :status, :created_by, :updated_by)'
        );

        $stmt->execute([
            'tenant_id'        => $tenantId,
            'company_name'     => $data['company_name'],
            'industry'         => $data['industry'] ?? null,
            'website'          => $data['website'] ?? null,
            'phone'            => $data['phone'] ?? null,
            'email'            => $data['email'] ?? null,
            'billing_address'  => $data['billing_address'] ?? null,
            'shipping_address' => $data['shipping_address'] ?? null,
            'city'             => $data['city'] ?? null,
            'state'            => $data['state'] ?? null,
            'country'          => $data['country'] ?? null,
            'postal_code'      => $data['postal_code'] ?? null,
            'notes'            => $data['notes'] ?? null,
            'status'           => $data['status'] ?? 'active',
            'created_by'       => $createdBy,
            'updated_by'       => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function findByIdForTenant(int $accountId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM accounts WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['id' => $accountId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** True if this exact id belongs to this tenant (existence + ownership check, no row transfer). */
    public function existsForTenant(int $accountId, int $tenantId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM accounts WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['id' => $accountId, 'tenant_id' => $tenantId]);
        return (bool) $stmt->fetch();
    }

    /**
     * Pagination-ready tenant listing with optional search + status
     * filter. Used by AccountService::listAccounts().
     *
     * @return array{rows: array, total: int}
     */
    public function findByTenantId(int $tenantId, int $limit, int $offset, ?string $search, ?string $status): array
    {
        $where  = 'tenant_id = :tenant_id';
        $params = ['tenant_id' => $tenantId];

        if ($search !== null && $search !== '') {
            $where .= ' AND (company_name LIKE :search OR email LIKE :search OR phone LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($status !== null && $status !== '') {
            $where .= ' AND status = :status';
            $params['status'] = $status;
        }

        $countStmt = $this->db->prepare("SELECT COUNT(*) AS total FROM accounts WHERE {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['total'];

        $stmt = $this->db->prepare(
            "SELECT * FROM accounts WHERE {$where} ORDER BY company_name ASC LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total];
    }

    /**
     * @param array $data Same shape as create(); only present keys are updated.
     */
    public function update(int $accountId, int $tenantId, array $data, ?int $updatedBy): bool
    {
        $columns = [
            'company_name', 'industry', 'website', 'phone', 'email',
            'billing_address', 'shipping_address', 'city', 'state',
            'country', 'postal_code', 'notes', 'status',
        ];

        $set    = [];
        $params = ['id' => $accountId, 'tenant_id' => $tenantId, 'updated_by' => $updatedBy];

        foreach ($columns as $column) {
            if (array_key_exists($column, $data)) {
                $set[] = "{$column} = :{$column}";
                $params[$column] = $data[$column];
            }
        }

        if (empty($set)) {
            return false;
        }

        $set[] = 'updated_by = :updated_by';
        $sql = 'UPDATE accounts SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $accountId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM accounts WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $accountId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    /** Relationship retrieval: contacts belonging to this account, tenant-scoped. Used by AccountService for cascading detail. */
    public function countContacts(int $accountId, int $tenantId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) AS total FROM contacts WHERE account_id = :account_id AND tenant_id = :tenant_id'
        );
        $stmt->execute(['account_id' => $accountId, 'tenant_id' => $tenantId]);
        return (int) $stmt->fetch()['total'];
    }

    /**
     * Sprint 02, Module 3 (CRM-2.1) Part 2 — Contact & Account Management UI.
     *
     * Batched "number of contacts" lookup for the Account List page (one
     * grouped query for every account on the current page, instead of an
     * N+1 loop calling countContacts() per row). Tenant-scoped like every
     * other method here.
     *
     * @param int[] $accountIds
     * @return array<int,int> account_id => contact count (accounts with
     *                        zero contacts are simply absent from the map)
     */
    public function countContactsForAccounts(array $accountIds, int $tenantId): array
    {
        if (empty($accountIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($accountIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT account_id, COUNT(*) AS total FROM contacts
             WHERE tenant_id = ? AND account_id IN ({$placeholders})
             GROUP BY account_id"
        );
        $stmt->execute(array_merge([$tenantId], $accountIds));

        $counts = [];
        foreach ($stmt->fetchAll() as $row) {
            $counts[(int) $row['account_id']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Sprint 02, Module 3 (CRM-2.1) Part 3 — CRM Integration & Data
     * Quality. Duplicate detection: tenant-scoped, case-insensitive
     * exact match on company_name. $excludeAccountId lets editing an
     * existing record ignore itself. Capped at 5 — this feeds a
     * warning dialog, not a report.
     */
    public function findByCompanyName(int $tenantId, string $companyName, ?int $excludeAccountId = null): array
    {
        $sql = 'SELECT id, company_name, website, status FROM accounts
                WHERE tenant_id = :tenant_id AND LOWER(company_name) = LOWER(:company_name)';
        $params = ['tenant_id' => $tenantId, 'company_name' => $companyName];

        if ($excludeAccountId !== null) {
            $sql .= ' AND id != :exclude_id';
            $params['exclude_id'] = $excludeAccountId;
        }

        $sql .= ' LIMIT 5';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Duplicate detection by website. $website is expected already
     * normalized (lowercased, no trailing slash — see
     * AccountService::normalizeWebsite()); matches both that exact
     * stored value and the same value with a trailing slash, so
     * "acme.com" and "acme.com/" are recognized as the same site.
     * (Deliberately avoids MySQL-only TRIM(...FROM...)/REGEXP syntax
     * so this also runs against the SQLite test suite.)
     */
    public function findByWebsite(int $tenantId, string $website, ?int $excludeAccountId = null): array
    {
        $sql = 'SELECT id, company_name, website, status FROM accounts
                WHERE tenant_id = :tenant_id
                  AND website IS NOT NULL
                  AND (LOWER(website) = :website OR LOWER(website) = :website_slash)';
        $params = ['tenant_id' => $tenantId, 'website' => $website, 'website_slash' => $website . '/'];

        if ($excludeAccountId !== null) {
            $sql .= ' AND id != :exclude_id';
            $params['exclude_id'] = $excludeAccountId;
        }

        $sql .= ' LIMIT 5';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
}
