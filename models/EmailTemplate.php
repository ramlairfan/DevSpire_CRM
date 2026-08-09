<?php
/**
 * models/EmailTemplate.php
 *
 * Sprint 06, Module 1, Part 2 — Email Template System.
 *
 * Data access for the new email_templates table (see migration 018).
 * Every method is tenant-scoped: tenant_id is always an explicit
 * parameter and always part of the WHERE clause, same convention as
 * models/EmailLog.php and models/Account.php — a row can never be
 * read or written outside the caller's own tenant.
 */

declare(strict_types=1);

class EmailTemplate
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param array $data {
     *   template_name: string, email_subject: string, email_body: string,
     *   is_active?: bool
     * }
     */
    public function create(int $tenantId, array $data, ?int $createdBy): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO email_templates
                (tenant_id, template_name, email_subject, email_body, is_active, created_by)
             VALUES
                (:tenant_id, :template_name, :email_subject, :email_body, :is_active, :created_by)'
        );
        $stmt->execute([
            'tenant_id'     => $tenantId,
            'template_name' => $data['template_name'],
            'email_subject' => $data['email_subject'],
            'email_body'    => $data['email_body'],
            'is_active'     => array_key_exists('is_active', $data) ? (int) (bool) $data['is_active'] : 1,
            'created_by'    => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Only the columns present in $data are updated (partial update, same convention as Account::update()). */
    public function update(int $id, int $tenantId, array $data): bool
    {
        $allowed = ['template_name', 'email_subject', 'email_body', 'is_active'];
        $sets    = [];
        $params  = ['id' => $id, 'tenant_id' => $tenantId];

        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $sets[]         = "{$field} = :{$field}";
                $params[$field] = $field === 'is_active' ? (int) (bool) $data[$field] : $data[$field];
            }
        }

        if (empty($sets)) {
            return false;
        }

        $sql = 'UPDATE email_templates SET ' . implode(', ', $sets) . ' WHERE id = :id AND tenant_id = :tenant_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function findByIdForTenant(int $id, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM email_templates WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['id' => $id, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** Case-insensitive name check within the tenant, for duplicate-name prevention. */
    public function nameExistsForTenant(int $tenantId, string $templateName, ?int $excludeId = null): bool
    {
        $sql    = 'SELECT id FROM email_templates WHERE tenant_id = :tenant_id AND LOWER(template_name) = LOWER(:template_name)';
        $params = ['tenant_id' => $tenantId, 'template_name' => $templateName];

        if ($excludeId !== null) {
            $sql .= ' AND id != :exclude_id';
            $params['exclude_id'] = $excludeId;
        }

        $stmt = $this->db->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        return $stmt->fetch() !== false;
    }

    /**
     * Paginated, searchable list for the Template List admin page.
     * Same shape as AccountService::listAccounts()'s underlying query.
     */
    public function findByTenantId(int $tenantId, int $page, int $perPage, ?string $search = null, ?string $status = null): array
    {
        $where  = ['tenant_id = :tenant_id'];
        $params = ['tenant_id' => $tenantId];

        if ($search !== null && $search !== '') {
            $where[]         = '(template_name LIKE :search OR email_subject LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($status === 'active') {
            $where[] = 'is_active = 1';
        } elseif ($status === 'inactive') {
            $where[] = 'is_active = 0';
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM email_templates WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $stmt   = $this->db->prepare(
            "SELECT * FROM email_templates
             WHERE {$whereSql}
             ORDER BY template_name ASC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total];
    }

    /** Active templates only, id+name, for the "Send Email" compose dropdown. */
    public function findActiveForTenant(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, template_name, email_subject, email_body
             FROM email_templates
             WHERE tenant_id = :tenant_id AND is_active = 1
             ORDER BY template_name ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function setActive(int $id, int $tenantId, bool $isActive): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE email_templates SET is_active = :is_active WHERE id = :id AND tenant_id = :tenant_id'
        );
        $stmt->execute(['is_active' => (int) $isActive, 'id' => $id, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    public function delete(int $id, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM email_templates WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $id, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }
}
