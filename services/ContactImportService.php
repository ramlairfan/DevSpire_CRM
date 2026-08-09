<?php
/**
 * services/ContactImportService.php
 *
 * Sprint 03, Module 2 — Contact CSV Import.
 *
 * Kept as its own service (same reasoning as TenantLogoService vs
 * TenantBrandingService): file-handling and row-by-row parsing are a
 * distinct concern from the single-record validation ContactService
 * already owns. Reuses the existing Contact/AuditLog models and the
 * same Validator helpers ContactController uses — no new validation
 * mechanism introduced. Does not touch ContactService, ContactController's
 * existing create/update/delete flow, or the contacts table schema.
 *
 * Import is intentionally "best effort, not all-or-nothing": a bad row
 * (validation failure) or a row matching an existing contact (email or
 * phone) is skipped and reported back, while every other valid row in
 * the same file is still imported. This mirrors the "advisory, not a
 * hard block" duplicate-detection philosophy already established for
 * the single-contact form in ContactService::findDuplicates() /
 * migration 009's comments.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/AuditLog.php';

class ContactImportService
{
    private const MAX_BYTES = 2 * 1024 * 1024; // 2 MB
    private const MAX_ROWS  = 500;             // data rows, excluding header
    private const ALLOWED_EXTENSIONS = ['csv'];

    /** Header aliases accepted in the CSV -> canonical field name. */
    private const HEADER_MAP = [
        'first_name' => 'first_name', 'first name' => 'first_name', 'firstname' => 'first_name',
        'last_name'  => 'last_name',  'last name'  => 'last_name',  'lastname'  => 'last_name',
        'email'      => 'email',
        'phone'      => 'phone',
        'mobile'     => 'mobile',
        'job_title'  => 'job_title',  'job title'  => 'job_title',  'title' => 'job_title',
        'status'     => 'status',
    ];

    private const REQUIRED_FIELDS = ['first_name', 'last_name'];

    private PDO $db;
    private Contact $contactModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->db           = $db;
        $this->contactModel = new Contact($db);
        $this->auditLog     = new AuditLog($db);
    }

    /**
     * @param array $file Raw $_FILES['csv_file'] entry.
     * @return array{
     *   success: bool, message: string,
     *   summary?: array{total_rows:int, imported:int, skipped_duplicates:int, failed:int},
     *   errors?: array<int, array{row:int, message:string}>,
     *   duplicates?: array<int, array{row:int, matched_on:string, value:string}>
     * }
     */
    public function importFromFile(int $tenantId, ?int $userId, array $file, ?string $ipAddress = null): array
    {
        $fileError = $this->validateFile($file);
        if ($fileError !== null) {
            return ['success' => false, 'message' => $fileError];
        }

        $handle = fopen($file['tmp_name'], 'r');
        if ($handle === false) {
            return ['success' => false, 'message' => 'Unable to read the uploaded file.'];
        }

        try {
            $headerRow = fgetcsv($handle);
            if ($headerRow === false || $headerRow === null) {
                return ['success' => false, 'message' => 'The CSV file is empty.'];
            }

            $columnMap = $this->mapHeader($headerRow);
            $missing   = array_diff(self::REQUIRED_FIELDS, array_values($columnMap));
            if (!empty($missing)) {
                return [
                    'success' => false,
                    'message' => 'The CSV is missing required column(s): ' . implode(', ', $missing)
                        . '. Expected headers: first_name, last_name (email, phone, mobile, job_title, status are optional).',
                ];
            }

            $imported          = 0;
            $failed            = 0;
            $skippedDuplicates = 0;
            $errors            = [];
            $duplicates        = [];
            $rowNumber         = 1; // header was row 1
            $dataRowCount      = 0;

            while (($raw = fgetcsv($handle)) !== false) {
                $rowNumber++;

                // fgetcsv on a fully blank line returns [null] in some PHP
                // versions — treat as a genuinely empty row and skip silently.
                if ($raw === null || (count($raw) === 1 && ($raw[0] === null || trim((string) $raw[0]) === ''))) {
                    continue;
                }

                $dataRowCount++;
                if ($dataRowCount > self::MAX_ROWS) {
                    $errors[] = ['row' => $rowNumber, 'message' => 'Row limit of ' . self::MAX_ROWS . ' exceeded; remaining rows were not processed.'];
                    break;
                }

                $row = $this->mapRow($raw, $columnMap);

                $validationError = $this->validateRow($row);
                if ($validationError !== null) {
                    $failed++;
                    $errors[] = ['row' => $rowNumber, 'message' => $validationError];
                    continue;
                }

                $duplicate = $this->findExistingMatch($tenantId, $row['email'] ?? null, $row['phone'] ?? null);
                if ($duplicate !== null) {
                    $skippedDuplicates++;
                    $duplicates[] = ['row' => $rowNumber, 'matched_on' => $duplicate['field'], 'value' => $duplicate['value']];
                    continue;
                }

                try {
                    $this->contactModel->create($tenantId, $row, $userId);
                    $imported++;
                } catch (Throwable $e) {
                    $failed++;
                    $errors[] = ['row' => $rowNumber, 'message' => 'Could not save this row due to a server error.'];
                    error_log('Contact CSV import row failed: ' . $e->getMessage());
                }
            }

            $summary = [
                'total_rows'         => $dataRowCount,
                'imported'           => $imported,
                'skipped_duplicates' => $skippedDuplicates,
                'failed'             => $failed,
            ];

            // One summary audit event for the whole import, not one per
            // row — keeps the audit log readable for a 500-row file.
            // entity_type/entity_id are left null (same convention as
            // the pre-Part-3 tenant/user/billing events): this action
            // isn't about one record, it's about a batch.
            $this->auditLog->record(
                $tenantId,
                $userId,
                'Contacts Imported',
                "Imported {$imported} of {$dataRowCount} contacts from CSV ({$skippedDuplicates} duplicates skipped, {$failed} failed).",
                null,
                null,
                $ipAddress,
                $summary
            );

            return [
                'success'    => true,
                'message'    => "Import complete: {$imported} contact(s) added.",
                'summary'    => $summary,
                'errors'     => $errors,
                'duplicates' => $duplicates,
            ];
        } finally {
            fclose($handle);
        }
    }

    /** @param array $file Raw $_FILES entry. Returns an error message, or null if valid. */
    private function validateFile(array $file): ?string
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            return $this->uploadErrorMessage((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE));
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0) {
            return 'The uploaded file is empty.';
        }
        if ($size > self::MAX_BYTES) {
            return 'CSV file must be 2 MB or smaller.';
        }

        $originalName = (string) ($file['name'] ?? '');
        if ($originalName === '' || strpos($originalName, "\0") !== false
            || strpos($originalName, '/') !== false || strpos($originalName, '\\') !== false
        ) {
            return 'Invalid file name.';
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return 'Only .csv files are allowed.';
        }

        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return 'Invalid upload.';
        }

        return null;
    }

    /** @return array<int, string> column index => canonical field name (unrecognized columns are dropped) */
    private function mapHeader(array $headerRow): array
    {
        $map = [];
        foreach ($headerRow as $index => $label) {
            $normalized = strtolower(trim((string) $label));
            // Strip a UTF-8 BOM if Excel added one to the first header cell.
            $normalized = preg_replace('/^\xEF\xBB\xBF/', '', $normalized) ?? $normalized;
            if (isset(self::HEADER_MAP[$normalized])) {
                $map[$index] = self::HEADER_MAP[$normalized];
            }
        }
        return $map;
    }

    /** @return array<string, string|null> canonical field name => trimmed value */
    private function mapRow(array $raw, array $columnMap): array
    {
        $row = [];
        foreach ($columnMap as $index => $field) {
            $value = isset($raw[$index]) ? trim((string) $raw[$index]) : '';
            $row[$field] = $value === '' ? null : $value;
        }
        return $row;
    }

    /** Same rules as ContactController::validate(), reused via the shared Validator helpers. */
    private function validateRow(array $row): ?string
    {
        $error = Validator::required($row['first_name'] ?? null, 'First name', 2);
        if ($error) {
            return $error;
        }
        $error = Validator::optionalMaxLength($row['first_name'] ?? null, 'First name', 100);
        if ($error) {
            return $error;
        }

        $error = Validator::required($row['last_name'] ?? null, 'Last name', 2);
        if ($error) {
            return $error;
        }
        $error = Validator::optionalMaxLength($row['last_name'] ?? null, 'Last name', 100);
        if ($error) {
            return $error;
        }

        $error = Validator::optionalEmail($row['email'] ?? null, 'Email');
        if ($error) {
            return $error;
        }

        $error = Validator::optionalPhone($row['phone'] ?? null, 'Phone');
        if ($error) {
            return $error;
        }

        $error = Validator::optionalPhone($row['mobile'] ?? null, 'Mobile');
        if ($error) {
            return $error;
        }

        $error = Validator::optionalMaxLength($row['job_title'] ?? null, 'Job title', 100);
        if ($error) {
            return $error;
        }

        if (!empty($row['status'])) {
            $error = Validator::inEnum($row['status'], 'Status', ['active', 'inactive']);
            if ($error) {
                return $error;
            }
        } else {
            $row['status'] = 'active';
        }

        return null;
    }

    /**
     * Tenant-scoped exact match on email or phone, reusing the same
     * Contact model lookups ContactService::findDuplicates() uses for
     * the single-record form. Returns the first match found, or null.
     */
    private function findExistingMatch(int $tenantId, ?string $email, ?string $phone): ?array
    {
        if ($email !== null && $email !== '') {
            $matches = $this->contactModel->findByEmail($tenantId, $email);
            if (!empty($matches)) {
                return ['field' => 'email', 'value' => $email];
            }
        }

        if ($phone !== null && $phone !== '') {
            $matches = $this->contactModel->findByPhone($tenantId, $phone);
            if (!empty($matches)) {
                return ['field' => 'phone', 'value' => $phone];
            }
        }

        return null;
    }

    private function uploadErrorMessage(int $errorCode): string
    {
        switch ($errorCode) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return 'CSV file must be 2 MB or smaller.';
            case UPLOAD_ERR_NO_FILE:
                return 'Please choose a CSV file to upload.';
            case UPLOAD_ERR_PARTIAL:
                return 'The upload was interrupted. Please try again.';
            default:
                return 'Failed to upload the file. Please try again.';
        }
    }
}
