<?php
/**
 * models/Tag.php
 *
 * Data access for the tags and contact_tags tables. Sprint 03,
 * Module 1 (CRM-2.4) Part 1 — Contact Tagging & Segmentation, Tag
 * Foundation & Database.
 *
 * Every query is scoped by tenant_id, the same tenant-isolation
 * convention as models/Contact.php and models/Account.php. Models
 * contain data access only — validation and business rules live in
 * services/TagService.php.
 */

declare(strict_types=1);

class Tag
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function create(int $tenantId, string $name): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO tags (tenant_id, name) VALUES (:tenant_id, :name)'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'name' => $name]);

        return (int) $this->db->lastInsertId();
    }

    public function findByIdForTenant(int $tagId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM tags WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
        );
        $stmt->execute(['id' => $tagId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Case-insensitive duplicate-name check within one tenant.
     * $excludeTagId lets a future rename ignore the tag being renamed
     * (unused today — create() is the only write path in Part 1 —
     * but kept consistent with Contact::findByEmail()'s convention).
     */
    public function findByNameForTenant(int $tenantId, string $name, ?int $excludeTagId = null): ?array
    {
        $sql = 'SELECT * FROM tags WHERE tenant_id = :tenant_id AND LOWER(name) = LOWER(:name)';
        $params = ['tenant_id' => $tenantId, 'name' => $name];

        if ($excludeTagId !== null) {
            $sql .= ' AND id != :exclude_id';
            $params['exclude_id'] = $excludeTagId;
        }

        $sql .= ' LIMIT 1';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Tenant-scoped tag list, alphabetical — the primary read Parts 2/3 will reuse. */
    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM tags WHERE tenant_id = :tenant_id ORDER BY name ASC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function delete(int $tagId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM tags WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $tagId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    /** Relationship retrieval: all tags currently attached to one contact, tenant-scoped via the tags join. */
    public function findByContactId(int $contactId, int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT tags.* FROM tags
             INNER JOIN contact_tags ON contact_tags.tag_id = tags.id
             WHERE contact_tags.contact_id = :contact_id AND tags.tenant_id = :tenant_id
             ORDER BY tags.name ASC'
        );
        $stmt->execute(['contact_id' => $contactId, 'tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    /** True if this exact contact/tag relationship already exists — the duplicate-assignment guard. */
    public function relationshipExists(int $contactId, int $tagId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM contact_tags WHERE contact_id = :contact_id AND tag_id = :tag_id LIMIT 1'
        );
        $stmt->execute(['contact_id' => $contactId, 'tag_id' => $tagId]);
        return (bool) $stmt->fetchColumn();
    }

    public function attachToContact(int $contactId, int $tagId): bool
    {
        $stmt = $this->db->prepare(
            'INSERT INTO contact_tags (contact_id, tag_id) VALUES (:contact_id, :tag_id)'
        );
        return $stmt->execute(['contact_id' => $contactId, 'tag_id' => $tagId]);
    }

    public function detachFromContact(int $contactId, int $tagId): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM contact_tags WHERE contact_id = :contact_id AND tag_id = :tag_id'
        );
        $stmt->execute(['contact_id' => $contactId, 'tag_id' => $tagId]);
        return $stmt->rowCount() > 0;
    }
}
