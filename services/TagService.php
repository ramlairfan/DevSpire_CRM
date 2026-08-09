<?php
/**
 * services/TagService.php
 *
 * Sprint 03, Module 1 (CRM-2.4) Part 1 — Contact Tagging &
 * Segmentation, Tag Foundation & Database.
 *
 * Business logic for Tags and the Contact<->Tag relationship: name
 * validation, tenant ownership, duplicate-name/duplicate-relationship
 * prevention, and cross-tenant protection. Every method takes
 * tenant_id as an explicit parameter (never trusted from the client)
 * and every model call is tenant-scoped — same convention as
 * services/ContactService.php and services/AccountService.php.
 *
 * Exposes exactly the operations Parts 2 (tagging UI) and 3
 * (segmentation) need at the service/data layer; no UI, no
 * filtering/segmentation endpoints are built here.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tag.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/AuditLog.php';

class TagService
{
    private const MAX_NAME_LENGTH = 50;

    private PDO $db;
    private Tag $tagModel;
    private Contact $contactModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->db           = $db;
        $this->tagModel     = new Tag($db);
        $this->contactModel = new Contact($db);
        $this->auditLog     = new AuditLog($db);
    }

    /**
     * @return array{success: bool, message: string, tag?: array}
     */
    public function createTag(int $tenantId, string $name, ?int $userId, ?string $ipAddress = null): array
    {
        $name = trim($name);

        if ($name === '') {
            return ['success' => false, 'message' => 'Tag name is required.'];
        }

        if (strlen($name) > self::MAX_NAME_LENGTH) {
            return ['success' => false, 'message' => 'Tag name must be ' . self::MAX_NAME_LENGTH . ' characters or fewer.'];
        }

        if ($this->tagModel->findByNameForTenant($tenantId, $name) !== null) {
            return ['success' => false, 'message' => 'A tag with this name already exists.'];
        }

        try {
            $tagId = $this->tagModel->create($tenantId, $name);
        } catch (Throwable $e) {
            // Backstop for the DB-level unique constraint (a concurrent
            // request could win the race between the check above and
            // this insert) rather than surfacing a raw 500.
            error_log('Tag creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'A tag with this name already exists.'];
        }

        $this->auditLog->record($tenantId, $userId, 'Tag Created', $name, 'tag', $tagId, $ipAddress);

        $tag = $this->tagModel->findByIdForTenant($tagId, $tenantId);

        return ['success' => true, 'message' => 'Tag created successfully.', 'tag' => $tag];
    }

    /** @return array{success: bool, tags?: array, message?: string} */
    public function listTags(int $tenantId): array
    {
        return ['success' => true, 'tags' => $this->tagModel->findByTenantId($tenantId)];
    }

    /** @return array{success: bool, message: string} */
    public function deleteTag(int $tagId, int $tenantId, ?int $userId, ?string $ipAddress = null): array
    {
        $tag = $this->tagModel->findByIdForTenant($tagId, $tenantId);

        if ($tag === null) {
            return ['success' => false, 'message' => 'Tag not found.'];
        }

        $this->tagModel->delete($tagId, $tenantId);
        $this->auditLog->record($tenantId, $userId, 'Tag Deleted', $tag['name'], 'tag', $tagId, $ipAddress);

        return ['success' => true, 'message' => 'Tag deleted successfully.'];
    }

    /** @return array{success: bool, tags?: array, message?: string} */
    public function getContactTags(int $contactId, int $tenantId): array
    {
        if ($this->contactModel->findByIdForTenant($contactId, $tenantId) === null) {
            return ['success' => false, 'message' => 'Contact not found.'];
        }

        return ['success' => true, 'tags' => $this->tagModel->findByContactId($contactId, $tenantId)];
    }

    /**
     * Attaches an existing tenant tag to a tenant contact. Both sides
     * of the relationship are re-verified against tenant_id here —
     * this is what makes a cross-tenant attach impossible regardless
     * of what a controller passes in.
     *
     * @return array{success: bool, message: string}
     */
    public function assignTag(int $contactId, int $tagId, int $tenantId, ?int $userId, ?string $ipAddress = null): array
    {
        $contact = $this->contactModel->findByIdForTenant($contactId, $tenantId);
        if ($contact === null) {
            return ['success' => false, 'message' => 'Contact not found.'];
        }

        $tag = $this->tagModel->findByIdForTenant($tagId, $tenantId);
        if ($tag === null) {
            return ['success' => false, 'message' => 'Tag not found.'];
        }

        if ($this->tagModel->relationshipExists($contactId, $tagId)) {
            return ['success' => false, 'message' => 'This tag is already assigned to this contact.'];
        }

        try {
            $this->tagModel->attachToContact($contactId, $tagId);
        } catch (Throwable $e) {
            // Backstop for the composite primary key (a concurrent
            // request could win the race between the check above and
            // this insert).
            error_log('Tag assignment failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'This tag is already assigned to this contact.'];
        }

        $this->auditLog->record(
            $tenantId,
            $userId,
            'Tag Assigned',
            "Assigned tag \"{$tag['name']}\" to contact #{$contactId}",
            'contact',
            $contactId,
            $ipAddress,
            ['tag_id' => $tagId]
        );

        return ['success' => true, 'message' => 'Tag assigned successfully.'];
    }

    /**
     * Removes a Contact<->Tag relationship. Both sides are re-verified
     * against tenant_id, same as assignTag().
     *
     * @return array{success: bool, message: string}
     */
    public function removeTag(int $contactId, int $tagId, int $tenantId, ?int $userId, ?string $ipAddress = null): array
    {
        $contact = $this->contactModel->findByIdForTenant($contactId, $tenantId);
        if ($contact === null) {
            return ['success' => false, 'message' => 'Contact not found.'];
        }

        $tag = $this->tagModel->findByIdForTenant($tagId, $tenantId);
        if ($tag === null) {
            return ['success' => false, 'message' => 'Tag not found.'];
        }

        if (!$this->tagModel->detachFromContact($contactId, $tagId)) {
            return ['success' => false, 'message' => 'This tag is not assigned to this contact.'];
        }

        $this->auditLog->record(
            $tenantId,
            $userId,
            'Tag Removed',
            "Removed tag \"{$tag['name']}\" from contact #{$contactId}",
            'contact',
            $contactId,
            $ipAddress,
            ['tag_id' => $tagId]
        );

        return ['success' => true, 'message' => 'Tag removed successfully.'];
    }
}
