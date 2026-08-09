<?php
/**
 * models/Contact.php
 *
 * Data access for the contacts table. Sprint 02, Module 3 (CRM-2.1)
 * Part 1 — Contact & Account Management backend foundation.
 *
 * Every query is scoped by tenant_id, the same tenant-isolation
 * convention as models/Account.php. Models contain data access only
 * — validation and business rules live in services/ContactService.php.
 */

declare(strict_types=1);

class Contact
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param array $data first_name, last_name, email, phone, mobile,
     *                     job_title, notes, status, account_id
     */
    public function create(int $tenantId, array $data, ?int $createdBy): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO contacts
                (tenant_id, account_id, first_name, last_name, email, phone, mobile,
                 job_title, notes, status, created_by, updated_by)
             VALUES
                (:tenant_id, :account_id, :first_name, :last_name, :email, :phone, :mobile,
                 :job_title, :notes, :status, :created_by, :updated_by)'
        );

        $stmt->execute([
            'tenant_id'  => $tenantId,
            'account_id' => $data['account_id'] ?? null,
            'first_name' => $data['first_name'],
            'last_name'  => $data['last_name'],
            'email'      => $data['email'] ?? null,
            'phone'      => $data['phone'] ?? null,
            'mobile'     => $data['mobile'] ?? null,
            'job_title'  => $data['job_title'] ?? null,
            'notes'      => $data['notes'] ?? null,
            'status'     => $data['status'] ?? 'active',
            'created_by' => $createdBy,
            'updated_by' => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function findByIdForTenant(int $contactId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM contacts WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['id' => $contactId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Pagination-ready tenant listing with optional search, status,
     * account, tag, industry, and region filters. Used by
     * ContactService::listContacts().
     *
     * Sprint 03, Module 1 (CRM-2.4) Part 3 — Contact Filtering &
     * Segmentation adds $tagIds/$industry/$region on top of the
     * unchanged Part-1/2 search+status+account behavior above.
     * Industry/Region reuse the existing accounts.industry and
     * accounts.state columns (this project has no contacts.industry
     * or contacts.region column — "region" maps to accounts.state,
     * the closest existing location field) via the same LEFT JOIN
     * accounts already used for the "Company" column/search, so no
     * schema change and no data duplicated onto contacts.
     *
     * @param int[]|null $tagIds Tag ids to filter by. Multiple ids use
     *                            AND semantics: a contact must have
     *                            every listed tag (see the HAVING
     *                            COUNT(...) subquery below). An empty
     *                            array (as opposed to null) means "tags
     *                            were selected but the set is empty" and
     *                            intentionally matches nothing.
     * @return array{rows: array, total: int}
     */
    public function findByTenantId(
        int $tenantId,
        int $limit,
        int $offset,
        ?string $search,
        ?string $status,
        ?int $accountId,
        ?array $tagIds = null,
        ?string $industry = null,
        ?string $region = null
    ): array {
        // Sprint 02, Module 3 (CRM-2.1) Part 2 — Contact & Account
        // Management UI. Both the count and the row query now join
        // accounts (tenant-scoped on both sides, via the existing
        // idx_contacts_tenant_account index) so (a) the list can show the
        // required "Company" column and (b) "Company" can be one of the
        // required search fields alongside name/email/phone. LEFT JOIN
        // (not INNER) so standalone contacts with no account still match.
        $where  = 'contacts.tenant_id = :tenant_id';
        $params = ['tenant_id' => $tenantId];

        if ($search !== null && $search !== '') {
            $where .= ' AND (contacts.first_name LIKE :search OR contacts.last_name LIKE :search
                OR contacts.email LIKE :search OR contacts.phone LIKE :search OR accounts.company_name LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($status !== null && $status !== '') {
            $where .= ' AND contacts.status = :status';
            $params['status'] = $status;
        }

        if ($accountId !== null) {
            $where .= ' AND contacts.account_id = :account_id';
            $params['account_id'] = $accountId;
        }

        // Industry / Region segmentation (Part 3) — both live on the
        // linked account, scoped on both sides by the same
        // tenant-matched LEFT JOIN below, so a contact can never be
        // matched via another tenant's account row.
        if ($industry !== null && $industry !== '') {
            $where .= ' AND accounts.industry = :industry';
            $params['industry'] = $industry;
        }

        if ($region !== null && $region !== '') {
            $where .= ' AND accounts.state = :region';
            $params['region'] = $region;
        }

        $joinSql = ' FROM contacts LEFT JOIN accounts
            ON accounts.id = contacts.account_id AND accounts.tenant_id = contacts.tenant_id';

        // Tag filter (Part 3) — reuses the existing tags/contact_tags
        // tables from Part 1 unchanged. Implemented as a single
        // IN(...)+GROUP BY/HAVING subquery rather than one JOIN per
        // selected tag, so N selected tags stays one query and never
        // duplicates a contact row across the LIMIT/OFFSET pagination
        // above. contact_tags carries no tenant_id of its own, but
        // every id in it points at a real (already tenant-checked)
        // contact/tag pair, and the outer WHERE contacts.tenant_id
        // above still applies — so a tag id from another tenant can
        // only ever resolve to that other tenant's own contacts,
        // which this tenant's outer filter then excludes.
        if ($tagIds !== null) {
            $tagIds = array_values(array_unique(array_map('intval', $tagIds)));

            if (empty($tagIds)) {
                // Tag filter was explicitly applied with an empty
                // selection — match nothing rather than silently
                // ignoring the filter.
                $where .= ' AND 1 = 0';
            } else {
                $placeholders = [];
                foreach ($tagIds as $i => $tagId) {
                    $key = 'tag' . $i;
                    $placeholders[] = ':' . $key;
                    $params[$key] = $tagId;
                }
                $where .= ' AND contacts.id IN (
                    SELECT contact_id FROM contact_tags
                    WHERE tag_id IN (' . implode(',', $placeholders) . ')
                    GROUP BY contact_id
                    HAVING COUNT(DISTINCT tag_id) = ' . count($tagIds) . '
                )';
            }
        }

        $countStmt = $this->db->prepare("SELECT COUNT(*) AS total {$joinSql} WHERE {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['total'];

        $stmt = $this->db->prepare(
            "SELECT contacts.*, accounts.company_name AS account_name {$joinSql}
             WHERE {$where} ORDER BY contacts.last_name ASC, contacts.first_name ASC LIMIT :limit OFFSET :offset"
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
     * Sprint 03, Module 1 (CRM-2.4) Part 3 — distinct Industry/Region
     * values available to filter this tenant's contacts by, sourced
     * from the accounts those contacts are actually linked to (so the
     * dropdowns never offer a value that would return zero results).
     * No new table, no hardcoded values — reuses accounts.industry
     * and accounts.state exactly as stored.
     *
     * @return array{industries: string[], regions: string[]}
     */
    public function findDistinctIndustriesAndRegions(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT DISTINCT accounts.industry AS value
             FROM contacts INNER JOIN accounts
                ON accounts.id = contacts.account_id AND accounts.tenant_id = contacts.tenant_id
             WHERE contacts.tenant_id = :tenant_id
                AND accounts.industry IS NOT NULL AND accounts.industry <> \'\'
             ORDER BY accounts.industry ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        $industries = array_column($stmt->fetchAll(), 'value');

        $stmt = $this->db->prepare(
            'SELECT DISTINCT accounts.state AS value
             FROM contacts INNER JOIN accounts
                ON accounts.id = contacts.account_id AND accounts.tenant_id = contacts.tenant_id
             WHERE contacts.tenant_id = :tenant_id
                AND accounts.state IS NOT NULL AND accounts.state <> \'\'
             ORDER BY accounts.state ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        $regions = array_column($stmt->fetchAll(), 'value');

        return ['industries' => $industries, 'regions' => $regions];
    }

    /** Relationship retrieval: all contacts under one account, tenant-scoped. Reused by AccountService for account detail views. */
    public function findByAccountId(int $accountId, int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM contacts WHERE account_id = :account_id AND tenant_id = :tenant_id
             ORDER BY last_name ASC, first_name ASC'
        );
        $stmt->execute(['account_id' => $accountId, 'tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    /**
     * @param array $data Same shape as create(); only present keys are updated.
     */
    public function update(int $contactId, int $tenantId, array $data, ?int $updatedBy): bool
    {
        $columns = [
            'account_id', 'first_name', 'last_name', 'email', 'phone',
            'mobile', 'job_title', 'notes', 'status',
        ];

        $set    = [];
        $params = ['id' => $contactId, 'tenant_id' => $tenantId, 'updated_by' => $updatedBy];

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
        $sql = 'UPDATE contacts SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $contactId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM contacts WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $contactId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Sprint 02, Module 3 (CRM-2.1) Part 3 — CRM Integration & Data
     * Quality. Duplicate detection: tenant-scoped, case-insensitive
     * exact match on email. $excludeContactId lets editing an existing
     * record ignore itself. Capped at 5 — this feeds a warning
     * dialog, not a report.
     */
    public function findByEmail(int $tenantId, string $email, ?int $excludeContactId = null): array
    {
        $sql = 'SELECT id, first_name, last_name, email, phone, status FROM contacts
                WHERE tenant_id = :tenant_id AND email IS NOT NULL AND LOWER(email) = LOWER(:email)';
        $params = ['tenant_id' => $tenantId, 'email' => $email];

        if ($excludeContactId !== null) {
            $sql .= ' AND id != :exclude_id';
            $params['exclude_id'] = $excludeContactId;
        }

        $sql .= ' LIMIT 5';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Duplicate detection by phone. Digit-only comparison (so
     * "+1 (555) 123-4567" and "555-123-4567" match) is done in PHP
     * rather than SQL, since MySQL's REGEXP_REPLACE has no SQLite
     * equivalent and this must also run against the SQLite test
     * suite. The tenant_id + "phone IS NOT NULL" filter still uses
     * idx_contacts_tenant_phone to keep the candidate set small.
     */
    public function findByPhone(int $tenantId, string $phone, ?int $excludeContactId = null): array
    {
        $digitsOnly = preg_replace('/\D+/', '', $phone);
        if ($digitsOnly === '') {
            return [];
        }

        $sql = 'SELECT id, first_name, last_name, email, phone, status FROM contacts
                WHERE tenant_id = :tenant_id AND phone IS NOT NULL';
        $params = ['tenant_id' => $tenantId];

        if ($excludeContactId !== null) {
            $sql .= ' AND id != :exclude_id';
            $params['exclude_id'] = $excludeContactId;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $matches = [];
        foreach ($stmt->fetchAll() as $row) {
            if (preg_replace('/\D+/', '', (string) $row['phone']) === $digitsOnly) {
                $matches[] = $row;
                if (count($matches) >= 5) {
                    break;
                }
            }
        }

        return $matches;
    }
}
