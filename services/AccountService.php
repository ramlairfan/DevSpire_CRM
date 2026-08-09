<?php
/**
 * services/AccountService.php
 *
 * Sprint 02, Module 3 (CRM-2.1) Part 1 — Contact & Account
 * Management backend foundation. Extended in Part 2 (UI-support
 * helpers) and Part 3 (CRM Integration & Data Quality: duplicate
 * detection, delete validation, statistics, expanded audit logging).
 *
 * Orchestrates Account CRUD: business rules, transaction handling,
 * and audit-log integration (reuses the existing AuditLog model —
 * no second logging mechanism). Every method takes tenant_id as an
 * explicit parameter and every model call is tenant-scoped, so
 * cross-tenant access is impossible at this layer regardless of what
 * a controller passes in.
 *
 * Deliberately built so Lead/Opportunity/Activity services (future
 * modules) can compose with it directly (e.g. resolving an
 * account_id before creating a related record) without duplicating
 * tenant-ownership checks.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/AuditLog.php';

class AccountService
{
    private PDO $db;
    private Account $accountModel;
    private Contact $contactModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->db           = $db;
        $this->accountModel = new Account($db);
        $this->contactModel = new Contact($db);
        $this->auditLog      = new AuditLog($db);
    }

    /**
     * @param bool        $overrideDuplicate User already saw the duplicate
     *                                        warning and chose "Continue
     *                                        Anyway".
     * @param string|null $ipAddress         For the audit log only.
     * @return array{success: bool, message: string, account?: array, duplicate?: bool, duplicates?: array}
     */
    public function createAccount(
        int $tenantId,
        array $data,
        ?int $userId,
        bool $overrideDuplicate = false,
        ?string $ipAddress = null
    ): array {
        // --- Duplicate detection (CRM-2.1 Part 3) ---------------------
        $duplicates = $this->findDuplicates($tenantId, $data['company_name'] ?? null, $data['website'] ?? null);

        if (!empty($duplicates) && !$overrideDuplicate) {
            $this->auditLog->record(
                $tenantId,
                $userId,
                'Duplicate Detected',
                'Possible duplicate while creating account "' . ($data['company_name'] ?? '') . '"',
                'account',
                null,
                $ipAddress,
                ['matched_account_ids' => array_column($duplicates, 'id')]
            );

            return [
                'success'    => false,
                'duplicate'  => true,
                'message'    => 'A matching account already exists for this tenant.',
                'duplicates' => $duplicates,
            ];
        }

        $this->db->beginTransaction();

        try {
            $accountId = $this->accountModel->create($tenantId, $data, $userId);
            $this->auditLog->record($tenantId, $userId, 'Account Created', $data['company_name'], 'account', $accountId, $ipAddress);

            if (!empty($duplicates) && $overrideDuplicate) {
                $this->auditLog->record(
                    $tenantId,
                    $userId,
                    'Duplicate Override',
                    'Created account "' . $data['company_name'] . '" despite a matching existing record',
                    'account',
                    $accountId,
                    $ipAddress,
                    ['matched_account_ids' => array_column($duplicates, 'id')]
                );
            }

            $account = $this->accountModel->findByIdForTenant($accountId, $tenantId);

            $this->db->commit();

            return ['success' => true, 'message' => 'Account created successfully.', 'account' => $account];
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Account creation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to create account due to a server error.'];
        }
    }

    /** @return array{success: bool, message?: string, account?: array} */
    public function getAccount(int $accountId, int $tenantId): array
    {
        $account = $this->accountModel->findByIdForTenant($accountId, $tenantId);

        if ($account === null) {
            return ['success' => false, 'message' => 'Account not found.'];
        }

        // Relationship retrieval: contacts under this account, for
        // the account detail view — always tenant-scoped. Part 3's
        // paginated/searchable Related Contacts table on the Account
        // Profile page uses the dedicated list-contacts endpoint
        // (ContactService::listContacts with an account_id filter)
        // instead of this full unpaginated list; this stays here for
        // any caller that genuinely wants "every contact, no paging".
        $account['contacts'] = $this->contactModel->findByAccountId($accountId, $tenantId);

        return ['success' => true, 'account' => $account];
    }

    /**
     * Sprint 02, Module 3 (CRM-2.1) Part 3 — Account Profile statistics.
     * Deliberately small and honest: only reports what actually exists
     * today (linked contacts). Future modules (Leads, Opportunities,
     * Activities, Tasks, Notes, Tickets) should add their own key here
     * rather than this method inventing placeholder numbers.
     *
     * @return array{contacts_count: int}
     */
    public function getAccountStatistics(int $accountId, int $tenantId): array
    {
        return [
            'contacts_count' => $this->accountModel->countContacts($accountId, $tenantId),
        ];
    }

    /**
     * Sprint 02, Module 3 (CRM-2.1) Part 3 — duplicate detection.
     * Tenant-scoped; matches on company_name OR website (either one is
     * a meaningful "this is probably the same company" signal).
     * $excludeAccountId lets Edit ignore the record being edited.
     *
     * @return array<int, array{id:int, company_name:string, website:?string, status:string, matched_on:string[]}>
     */
    public function findDuplicates(int $tenantId, ?string $companyName, ?string $website, ?int $excludeAccountId = null): array
    {
        $matches = [];

        $companyName = $companyName !== null ? trim($companyName) : null;
        if ($companyName !== null && $companyName !== '') {
            foreach ($this->accountModel->findByCompanyName($tenantId, $companyName, $excludeAccountId) as $row) {
                $id = (int) $row['id'];
                $matches[$id] ??= $row;
                $matches[$id]['matched_on'][] = 'company_name';
            }
        }

        $normalizedWebsite = self::normalizeWebsite($website);
        if ($normalizedWebsite !== null) {
            foreach ($this->accountModel->findByWebsite($tenantId, $normalizedWebsite, $excludeAccountId) as $row) {
                $id = (int) $row['id'];
                $matches[$id] ??= $row;
                $matches[$id]['matched_on'][] = 'website';
            }
        }

        return array_values($matches);
    }

    /** Lowercase, trim, drop a trailing slash — so "Acme.com/" and "acme.com" are recognized as the same site. */
    public static function normalizeWebsite(?string $website): ?string
    {
        if ($website === null) {
            return null;
        }
        $website = strtolower(trim($website));
        $website = rtrim($website, '/');
        return $website === '' ? null : $website;
    }

    /**
     * @return array{success: bool, message?: string, accounts?: array, total?: int, page?: int, per_page?: int}
     */
    public function listAccounts(int $tenantId, int $page, int $perPage, ?string $search, ?string $status): array
    {
        $page    = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $offset  = ($page - 1) * $perPage;

        $result = $this->accountModel->findByTenantId($tenantId, $perPage, $offset, $search, $status);

        // Sprint 02, Module 3 (CRM-2.1) Part 2 — Contact & Account Management
        // UI. The Account List's required "Number of Contacts" column, added
        // here as one batched query (not per-row) covering every account
        // returned on this page.
        if (!empty($result['rows'])) {
            $accountIds = array_map(static fn(array $row): int => (int) $row['id'], $result['rows']);
            $counts     = $this->accountModel->countContactsForAccounts($accountIds, $tenantId);

            foreach ($result['rows'] as &$row) {
                $row['contacts_count'] = $counts[(int) $row['id']] ?? 0;
            }
            unset($row);
        }

        return [
            'success'  => true,
            'accounts' => $result['rows'],
            'total'    => $result['total'],
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param bool        $overrideDuplicate User already saw the duplicate
     *                                        warning and chose "Continue
     *                                        Anyway".
     * @param string|null $ipAddress         For the audit log only.
     * @return array{success: bool, message: string, account?: array, duplicate?: bool, duplicates?: array}
     */
    public function updateAccount(
        int $accountId,
        int $tenantId,
        array $data,
        ?int $userId,
        bool $overrideDuplicate = false,
        ?string $ipAddress = null
    ): array {
        if (!$this->accountModel->existsForTenant($accountId, $tenantId)) {
            return ['success' => false, 'message' => 'Account not found.'];
        }

        // --- Duplicate detection (CRM-2.1 Part 3), ignoring this record itself ---
        if (array_key_exists('company_name', $data) || array_key_exists('website', $data)) {
            $duplicates = $this->findDuplicates($tenantId, $data['company_name'] ?? null, $data['website'] ?? null, $accountId);

            if (!empty($duplicates) && !$overrideDuplicate) {
                $this->auditLog->record(
                    $tenantId,
                    $userId,
                    'Duplicate Detected',
                    'Possible duplicate while updating account #' . $accountId,
                    'account',
                    $accountId,
                    $ipAddress,
                    ['matched_account_ids' => array_column($duplicates, 'id')]
                );

                return [
                    'success'    => false,
                    'duplicate'  => true,
                    'message'    => 'A matching account already exists for this tenant.',
                    'duplicates' => $duplicates,
                ];
            }
        } else {
            $duplicates = [];
        }

        $this->db->beginTransaction();

        try {
            $this->accountModel->update($accountId, $tenantId, $data, $userId);
            $description = $data['company_name'] ?? ('Account #' . $accountId);
            $this->auditLog->record($tenantId, $userId, 'Account Updated', $description, 'account', $accountId, $ipAddress);

            if (!empty($duplicates) && $overrideDuplicate) {
                $this->auditLog->record(
                    $tenantId,
                    $userId,
                    'Duplicate Override',
                    'Updated account #' . $accountId . ' despite a matching existing record',
                    'account',
                    $accountId,
                    $ipAddress,
                    ['matched_account_ids' => array_column($duplicates, 'id')]
                );
            }

            $account = $this->accountModel->findByIdForTenant($accountId, $tenantId);

            $this->db->commit();

            return ['success' => true, 'message' => 'Account updated successfully.', 'account' => $account];
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Account update failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to update account due to a server error.'];
        }
    }

    /** @return array{success: bool, message: string} */
    public function deleteAccount(int $accountId, int $tenantId, ?int $userId, ?string $ipAddress = null): array
    {
        $account = $this->accountModel->findByIdForTenant($accountId, $tenantId);

        if ($account === null) {
            return ['success' => false, 'message' => 'Account not found.'];
        }

        // Sprint 02, Module 3 (CRM-2.1) Part 3 business rule: an account
        // with linked contacts cannot be deleted outright — the contacts
        // would silently become unlinked (FK ON DELETE SET NULL), which is
        // surprising data loss for an enterprise CRM. The user must
        // reassign or remove the contacts first.
        $linkedContacts = $this->accountModel->countContacts($accountId, $tenantId);
        if ($linkedContacts > 0) {
            return [
                'success' => false,
                'message' => "Cannot delete this account: {$linkedContacts} contact(s) are still linked to it. "
                    . 'Reassign or delete those contacts first.',
            ];
        }

        $this->db->beginTransaction();

        try {
            $this->accountModel->delete($accountId, $tenantId);
            $this->auditLog->record($tenantId, $userId, 'Account Deleted', $account['company_name'], 'account', $accountId, $ipAddress);

            $this->db->commit();

            return ['success' => true, 'message' => 'Account deleted successfully.'];
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Account deletion failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to delete account due to a server error.'];
        }
    }
}
