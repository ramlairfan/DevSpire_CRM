<?php
/**
 * services/ContactService.php
 *
 * Sprint 02, Module 3 (CRM-2.1) Part 1 — Contact & Account
 * Management backend foundation. Extended in Part 3 (CRM Integration
 * & Data Quality: duplicate detection, relationship audit logging,
 * statistics).
 *
 * Orchestrates Contact CRUD: business rules, transaction handling,
 * relationship validation (a contact's account_id, if supplied, must
 * belong to the same tenant), and audit-log integration (reuses the
 * existing AuditLog model). Every method takes tenant_id as an
 * explicit parameter and every model call is tenant-scoped.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Activity.php';

class ContactService
{
    private PDO $db;
    private Contact $contactModel;
    private Account $accountModel;
    private AuditLog $auditLog;
    private User $userModel;
    private Activity $activityModel;

    public function __construct(PDO $db)
    {
        $this->db            = $db;
        $this->contactModel  = new Contact($db);
        $this->accountModel  = new Account($db);
        $this->auditLog      = new AuditLog($db);
        $this->userModel     = new User($db);
        // Sprint 06, Module 3, Part 2 — read-only; used only to fold
        // manually-logged Call/Meeting rows into getActivityTimeline()
        // below. No write path lives here — creation stays entirely
        // in ActivityService::createActivity(), same "model stays
        // dumb, service owns the write" split Activity.php documents.
        $this->activityModel = new Activity($db);
    }

    /**
     * @param bool        $overrideDuplicate User already saw the duplicate
     *                                        warning and chose "Continue
     *                                        Anyway".
     * @param string|null $ipAddress         For the audit log only.
     * @return array{success: bool, message: string, contact?: array, duplicate?: bool, duplicates?: array}
     */
    public function createContact(
        int $tenantId,
        array $data,
        ?int $userId,
        bool $overrideDuplicate = false,
        ?string $ipAddress = null
    ): array {
        // --- Relationship validation -----------------------------------
        // A contact's account, if supplied, must belong to this exact
        // tenant — this is what makes cross-tenant linking impossible
        // regardless of what a controller passes in.
        if (!empty($data['account_id']) && !$this->accountModel->existsForTenant((int) $data['account_id'], $tenantId)) {
            return ['success' => false, 'message' => 'The selected account does not exist for this organization.'];
        }

        // --- Duplicate detection (CRM-2.1 Part 3) -----------------------
        $duplicates = $this->findDuplicates($tenantId, $data['email'] ?? null, $data['phone'] ?? null);

        if (!empty($duplicates) && !$overrideDuplicate) {
            $fullName = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));
            $this->auditLog->record(
                $tenantId,
                $userId,
                'Duplicate Detected',
                'Possible duplicate while creating contact "' . $fullName . '"',
                'contact',
                null,
                $ipAddress,
                ['matched_contact_ids' => array_column($duplicates, 'id')]
            );

            return [
                'success'    => false,
                'duplicate'  => true,
                'message'    => 'A matching contact already exists for this tenant.',
                'duplicates' => $duplicates,
            ];
        }

        $this->db->beginTransaction();

        try {
            $contactId = $this->contactModel->create($tenantId, $data, $userId);
            $fullName  = trim($data['first_name'] . ' ' . $data['last_name']);
            $this->auditLog->record($tenantId, $userId, 'Contact Created', $fullName, 'contact', $contactId, $ipAddress);

            if (!empty($data['account_id'])) {
                $this->auditLog->record(
                    $tenantId,
                    $userId,
                    'Relationship Created',
                    "Linked contact \"{$fullName}\" to account #{$data['account_id']}",
                    'contact',
                    $contactId,
                    $ipAddress,
                    ['account_id' => (int) $data['account_id']]
                );
            }

            if (!empty($duplicates) && $overrideDuplicate) {
                $this->auditLog->record(
                    $tenantId,
                    $userId,
                    'Duplicate Override',
                    'Created contact "' . $fullName . '" despite a matching existing record',
                    'contact',
                    $contactId,
                    $ipAddress,
                    ['matched_contact_ids' => array_column($duplicates, 'id')]
                );
            }

            $contact = $this->contactModel->findByIdForTenant($contactId, $tenantId);

            $this->db->commit();

            return ['success' => true, 'message' => 'Contact created successfully.', 'contact' => $contact];
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Contact creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to create contact due to a server error.'];
        }
    }

    /** @return array{success: bool, message?: string, contact?: array} */
    public function getContact(int $contactId, int $tenantId): array
    {
        $contact = $this->contactModel->findByIdForTenant($contactId, $tenantId);

        if ($contact === null) {
            return ['success' => false, 'message' => 'Contact not found.'];
        }

        // Relationship retrieval: the parent account, for the contact
        // detail view — always tenant-scoped, and gracefully null if
        // this contact has no account yet.
        if ($contact['account_id'] !== null) {
            $contact['account'] = $this->accountModel->findByIdForTenant((int) $contact['account_id'], $tenantId);
        } else {
            $contact['account'] = null;
        }

        return ['success' => true, 'contact' => $contact];
    }

    /**
     * Sprint 02, Module 3 (CRM-2.1) Part 3 — Contact Profile statistics.
     * Deliberately small and honest: only reports what actually exists
     * today. Future modules (Activities, Tasks, Notes, Emails,
     * Opportunities, Tickets) should add their own key here rather than
     * this method inventing placeholder numbers.
     *
     * @return array{has_account: bool}
     */
    public function getContactStatistics(int $contactId, int $tenantId): array
    {
        $contact = $this->contactModel->findByIdForTenant($contactId, $tenantId);
        return [
            'has_account' => $contact !== null && $contact['account_id'] !== null,
        ];
    }

    /**
     * Sprint 03, Module 1 — Contact Activity Timeline. Extended by
     * Sprint 06, Module 3, Part 2 (Manual Call & Meeting Logging) to
     * also fold in the activities table Part 1 introduced.
     *
     * Reuses the audit trail Sprint 02 Part 3 already writes on every
     * create/update/delete/relationship/duplicate event for a contact
     * (see AuditLog::record() calls above) — no new table, no new
     * write path for that half. Manually-logged Call/Meeting rows
     * (models/Activity.php, written by ActivityService::createActivity())
     * are a separate table by design (see migration 022's docblock —
     * audit_log is a free-text event trail, activities is typed/
     * queryable interaction data), so this method is the single place
     * the two sources get merged into one chronological read
     * projection. There is still only one timeline: one query result,
     * one sort, one render path in assets/js/crm.js — Part 2 does not
     * add a second timeline UI or a second endpoint.
     *
     * @return array{success: bool, message?: string, timeline?: array<int, array{
     *   action: string, description: string, actor_name: string,
     *   created_at: string, metadata: ?array
     * }>}
     */
    public function getActivityTimeline(int $contactId, int $tenantId): array
    {
        $contact = $this->contactModel->findByIdForTenant($contactId, $tenantId);
        if ($contact === null) {
            return ['success' => false, 'message' => 'Contact not found.'];
        }

        $events = $this->auditLog->findByEntity($tenantId, 'contact', $contactId);

        // Batch-resolve actor names so a long timeline doesn't issue one
        // users query per event; most timelines are one or two actors.
        $userCache = [];
        $resolveActor = function (?int $userId) use ($tenantId, &$userCache): string {
            if ($userId === null) {
                return 'System';
            }
            if (!array_key_exists($userId, $userCache)) {
                $user = $this->userModel->findById($tenantId, $userId);
                $userCache[$userId] = $user['name'] ?? 'Former user';
            }
            return $userCache[$userId];
        };

        $timeline = array_map(function (array $event) use ($resolveActor): array {
            return [
                'action'      => $event['action'],
                'description' => $event['description'] ?? '',
                'actor_name'  => $resolveActor($event['user_id'] !== null ? (int) $event['user_id'] : null),
                'created_at'  => $event['created_at'],
                'metadata'    => $event['metadata'] !== null ? json_decode($event['metadata'], true) : null,
            ];
        }, $events);

        $activities = $this->activityModel->findByContactForTenant($contactId, $tenantId);
        foreach ($activities as $activity) {
            $timeline[] = [
                'action'      => $activity['activity_type'] === 'call' ? 'Call Logged' : 'Meeting Logged',
                'description' => $this->describeActivity($activity),
                'actor_name'  => $activity['logged_by_name'] ?? $resolveActor($activity['user_id'] !== null ? (int) $activity['user_id'] : null),
                'created_at'  => $activity['created_at'],
                'metadata'    => null,
            ];
        }

        // Single chronological sort across both sources — newest
        // first, same convention AuditLog::findByEntity() and
        // Activity::findByContactForTenant() each already use on
        // their own. usort (not the DB) because the merge happens
        // in PHP after two separate tenant-scoped queries.
        usort($timeline, fn(array $a, array $b) => strcmp($b['created_at'], $a['created_at']));

        return ['success' => true, 'timeline' => $timeline];
    }

    /** Notes/Outcome, in that order, skipping whichever is empty — same "don't render a blank field" convention the audit trail's description already follows. */
    private function describeActivity(array $activity): string
    {
        $parts = [];
        if (!empty($activity['outcome'])) {
            $parts[] = 'Outcome: ' . $activity['outcome'];
        }
        if (!empty($activity['notes'])) {
            $parts[] = 'Notes: ' . $activity['notes'];
        }
        return implode(' — ', $parts);
    }

    /**
     * Sprint 02, Module 3 (CRM-2.1) Part 3 — duplicate detection.
     * Tenant-scoped; matches on email OR phone (either one is a
     * meaningful "this is probably the same person" signal).
     * $excludeContactId lets Edit ignore the record being edited.
     *
     * @return array<int, array{id:int, first_name:string, last_name:string, email:?string, phone:?string, status:string, matched_on:string[]}>
     */
    public function findDuplicates(int $tenantId, ?string $email, ?string $phone, ?int $excludeContactId = null): array
    {
        $matches = [];

        $email = $email !== null ? trim($email) : null;
        if ($email !== null && $email !== '') {
            foreach ($this->contactModel->findByEmail($tenantId, $email, $excludeContactId) as $row) {
                $id = (int) $row['id'];
                $matches[$id] ??= $row;
                $matches[$id]['matched_on'][] = 'email';
            }
        }

        $phone = $phone !== null ? trim($phone) : null;
        if ($phone !== null && $phone !== '') {
            foreach ($this->contactModel->findByPhone($tenantId, $phone, $excludeContactId) as $row) {
                $id = (int) $row['id'];
                $matches[$id] ??= $row;
                $matches[$id]['matched_on'][] = 'phone';
            }
        }

        return array_values($matches);
    }

    /**
     * Sprint 03, Module 1 (CRM-2.4) Part 3 — Contact Filtering &
     * Segmentation adds $tagIds/$industry/$region on top of the
     * unchanged Part-1/2 search+status+account behavior. See
     * Contact::findByTenantId() for how each is applied at the query
     * level (tag AND-semantics, industry/region via the linked
     * account, all still tenant-scoped).
     *
     * @param int[]|null $tagIds
     * @return array{success: bool, message?: string, contacts?: array, total?: int, page?: int, per_page?: int}
     */
    public function listContacts(
        int $tenantId,
        int $page,
        int $perPage,
        ?string $search,
        ?string $status,
        ?int $accountId,
        ?array $tagIds = null,
        ?string $industry = null,
        ?string $region = null
    ): array {
        $page    = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $offset  = ($page - 1) * $perPage;

        $result = $this->contactModel->findByTenantId(
            $tenantId,
            $perPage,
            $offset,
            $search,
            $status,
            $accountId,
            $tagIds,
            $industry,
            $region
        );

        return [
            'success'  => true,
            'contacts' => $result['rows'],
            'total'    => $result['total'],
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * Sprint 03, Module 1 (CRM-2.4) Part 3 — feeds the Industry/Region
     * filter dropdowns on the Contact list. Tenant-scoped read-only
     * lookup; no business rules to apply.
     *
     * @return array{success: bool, industries: string[], regions: string[]}
     */
    public function getFilterOptions(int $tenantId): array
    {
        $options = $this->contactModel->findDistinctIndustriesAndRegions($tenantId);

        return [
            'success'    => true,
            'industries' => $options['industries'],
            'regions'    => $options['regions'],
        ];
    }

    /**
     * @param bool        $overrideDuplicate User already saw the duplicate
     *                                        warning and chose "Continue
     *                                        Anyway".
     * @param string|null $ipAddress         For the audit log only.
     * @return array{success: bool, message: string, contact?: array, duplicate?: bool, duplicates?: array}
     */
    public function updateContact(
        int $contactId,
        int $tenantId,
        array $data,
        ?int $userId,
        bool $overrideDuplicate = false,
        ?string $ipAddress = null
    ): array {
        $existing = $this->contactModel->findByIdForTenant($contactId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Contact not found.'];
        }

        // --- Relationship validation -----------------------------------
        // Prevents cross-tenant linking and invalid/broken account
        // references; a client-supplied account_id that doesn't belong
        // to this tenant is rejected outright rather than silently
        // ignored, so it can never point at another tenant's account.
        if (array_key_exists('account_id', $data) && $data['account_id'] !== null
            && !$this->accountModel->existsForTenant((int) $data['account_id'], $tenantId)
        ) {
            return ['success' => false, 'message' => 'The selected account does not exist for this organization.'];
        }

        // --- Duplicate detection (CRM-2.1 Part 3), ignoring this record itself ---
        if (array_key_exists('email', $data) || array_key_exists('phone', $data)) {
            $duplicates = $this->findDuplicates(
                $tenantId,
                array_key_exists('email', $data) ? $data['email'] : $existing['email'],
                array_key_exists('phone', $data) ? $data['phone'] : $existing['phone'],
                $contactId
            );

            if (!empty($duplicates) && !$overrideDuplicate) {
                $this->auditLog->record(
                    $tenantId,
                    $userId,
                    'Duplicate Detected',
                    'Possible duplicate while updating contact #' . $contactId,
                    'contact',
                    $contactId,
                    $ipAddress,
                    ['matched_contact_ids' => array_column($duplicates, 'id')]
                );

                return [
                    'success'    => false,
                    'duplicate'  => true,
                    'message'    => 'A matching contact already exists for this tenant.',
                    'duplicates' => $duplicates,
                ];
            }
        } else {
            $duplicates = [];
        }

        $this->db->beginTransaction();

        try {
            $this->contactModel->update($contactId, $tenantId, $data, $userId);

            $firstName = $data['first_name'] ?? $existing['first_name'];
            $lastName  = $data['last_name'] ?? $existing['last_name'];
            $fullName  = trim($firstName . ' ' . $lastName);
            $this->auditLog->record($tenantId, $userId, 'Contact Updated', $fullName, 'contact', $contactId, $ipAddress);

            // Relationship audit: only when account_id was actually part
            // of this update, and only when it actually changed.
            if (array_key_exists('account_id', $data)) {
                $oldAccountId = $existing['account_id'] !== null ? (int) $existing['account_id'] : null;
                $newAccountId = $data['account_id'] !== null ? (int) $data['account_id'] : null;

                if ($oldAccountId !== $newAccountId) {
                    if ($oldAccountId === null && $newAccountId !== null) {
                        $action      = 'Relationship Created';
                        $description = "Linked contact \"{$fullName}\" to account #{$newAccountId}";
                    } elseif ($oldAccountId !== null && $newAccountId === null) {
                        $action      = 'Relationship Removed';
                        $description = "Unlinked contact \"{$fullName}\" from account #{$oldAccountId}";
                    } else {
                        $action      = 'Relationship Updated';
                        $description = "Re-linked contact \"{$fullName}\" from account #{$oldAccountId} to account #{$newAccountId}";
                    }

                    $this->auditLog->record(
                        $tenantId,
                        $userId,
                        $action,
                        $description,
                        'contact',
                        $contactId,
                        $ipAddress,
                        ['old_account_id' => $oldAccountId, 'new_account_id' => $newAccountId]
                    );
                }
            }

            if (!empty($duplicates) && $overrideDuplicate) {
                $this->auditLog->record(
                    $tenantId,
                    $userId,
                    'Duplicate Override',
                    'Updated contact #' . $contactId . ' despite a matching existing record',
                    'contact',
                    $contactId,
                    $ipAddress,
                    ['matched_contact_ids' => array_column($duplicates, 'id')]
                );
            }

            $contact = $this->contactModel->findByIdForTenant($contactId, $tenantId);

            $this->db->commit();

            return ['success' => true, 'message' => 'Contact updated successfully.', 'contact' => $contact];
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Contact update failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to update contact due to a server error.'];
        }
    }

    /** @return array{success: bool, message: string} */
    public function deleteContact(int $contactId, int $tenantId, ?int $userId, ?string $ipAddress = null): array
    {
        $contact = $this->contactModel->findByIdForTenant($contactId, $tenantId);

        if ($contact === null) {
            return ['success' => false, 'message' => 'Contact not found.'];
        }

        $this->db->beginTransaction();

        try {
            $this->contactModel->delete($contactId, $tenantId);
            $fullName = trim($contact['first_name'] . ' ' . $contact['last_name']);
            $this->auditLog->record($tenantId, $userId, 'Contact Deleted', $fullName, 'contact', $contactId, $ipAddress);

            $this->db->commit();

            return ['success' => true, 'message' => 'Contact deleted successfully.'];
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Contact deletion failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to delete contact due to a server error.'];
        }
    }
}
