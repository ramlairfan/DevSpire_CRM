<?php
/**
 * services/TenantLogoService.php
 *
 * Sprint 02, Module 2 (CRM-1.4) Part 2 — Tenant Logo Upload.
 * Validates, stores, and replaces the tenant's workspace logo. Kept
 * as its own service (rather than folded into TenantBrandingService)
 * because file-handling concerns (validation, unique naming, old-file
 * cleanup) are distinct from the plain text-field branding save that
 * Part 1 already implemented and which this module must not disturb.
 *
 * Reuses the existing Tenant model and AuditLog model — no new data
 * access layer or logging mechanism.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/AuditLog.php';

class TenantLogoService
{
    private const MAX_BYTES = 2 * 1024 * 1024; // 2 MB
    private const ALLOWED_EXTENSIONS = ['png', 'jpg', 'jpeg', 'svg'];
    private const UPLOAD_DIR = __DIR__ . '/../uploads/tenants/logos/';
    private const PUBLIC_PATH_PREFIX = 'uploads/tenants/logos/';

    private PDO $db;
    private Tenant $tenantModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->db          = $db;
        $this->tenantModel = new Tenant($db);
        $this->auditLog    = new AuditLog($db);
    }

    /**
     * @param array $file The raw $_FILES['logo'] entry.
     * @return array{success: bool, message: string, errors?: array, logo?: string}
     */
    public function uploadLogo(int $tenantId, ?int $userId, array $file): array
    {
        $tenant = $this->tenantModel->findById($tenantId);
        if ($tenant === null) {
            return ['success' => false, 'message' => 'Tenant not found.'];
        }

        $error = $this->validate($file);
        if ($error !== null) {
            return ['success' => false, 'message' => $error, 'errors' => ['logo' => $error]];
        }

        $extension = strtolower((string) pathinfo((string) $file['name'], PATHINFO_EXTENSION));

        if (!is_dir(self::UPLOAD_DIR) && !mkdir(self::UPLOAD_DIR, 0755, true) && !is_dir(self::UPLOAD_DIR)) {
            error_log('Tenant logo upload failed: unable to create upload directory.');
            return ['success' => false, 'message' => 'Logo upload failed due to a server error. Please try again.'];
        }

        // Filename is entirely server-generated (tenant id + random bytes +
        // whitelisted extension) — the client-supplied name is never used
        // as-is, which is what prevents collisions and directory traversal.
        $filename    = sprintf('tenant-%d-%s.%s', $tenantId, bin2hex(random_bytes(16)), $extension);
        $destination = self::UPLOAD_DIR . $filename;

        if (!is_uploaded_file($file['tmp_name']) || !move_uploaded_file($file['tmp_name'], $destination)) {
            return ['success' => false, 'message' => 'Failed to save the uploaded file. Please try again.'];
        }

        $publicPath   = self::PUBLIC_PATH_PREFIX . $filename;
        $previousLogo = $tenant['logo'] ?? null;

        $this->db->beginTransaction();
        try {
            $this->tenantModel->updateLogo($tenantId, $publicPath);
            $this->auditLog->record($tenantId, $userId, 'Branding Logo Updated', 'Workspace logo was replaced.');
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            @unlink($destination);
            error_log('Tenant logo update failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Logo update failed due to a server error. Please try again.'];
        }

        $this->deletePreviousLogo($previousLogo, $filename);

        return ['success' => true, 'message' => 'Logo uploaded successfully.', 'logo' => $publicPath];
    }

    /** @param array $file Raw $_FILES entry. Returns an error message, or null if valid. */
    private function validate(array $file): ?string
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            return $this->uploadErrorMessage((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE));
        }

        // Cheap, syntactic checks first (size, name, extension) before
        // touching the filesystem at all.
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0) {
            return 'The uploaded file is empty.';
        }
        if ($size > self::MAX_BYTES) {
            return 'Logo must be 2 MB or smaller.';
        }

        $originalName = (string) ($file['name'] ?? '');
        if ($originalName === '' || strpos($originalName, "\0") !== false) {
            return 'Invalid file name.';
        }

        // Reject the file outright if its name embeds any path segment —
        // belt-and-braces against directory traversal, even though the
        // stored filename is always server-generated and never derived
        // from this value.
        if (strpos($originalName, '/') !== false || strpos($originalName, '\\') !== false) {
            return 'Invalid file name.';
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return 'Only PNG, JPG, JPEG, and SVG files are allowed.';
        }

        // Only now touch the filesystem — and only ever a file PHP itself
        // confirms was just received via this HTTP upload, never an
        // arbitrary client-supplied path.
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return 'Invalid upload.';
        }

        if (in_array($extension, ['png', 'jpg', 'jpeg'], true)) {
            $imageInfo = @getimagesize($file['tmp_name']);
            if ($imageInfo === false) {
                return 'The file is not a valid image.';
            }
            $expectedMime = $extension === 'png' ? 'image/png' : 'image/jpeg';
            if (($imageInfo['mime'] ?? '') !== $expectedMime) {
                return 'The file content does not match its extension.';
            }
        } else {
            // SVG: content is XML/text, so getimagesize() doesn't apply.
            // Do a lightweight sanity + safety check instead of trusting
            // the extension alone.
            $contents = @file_get_contents($file['tmp_name'], false, null, 0, 8192);
            if ($contents === false || stripos($contents, '<svg') === false) {
                return 'The file is not a valid SVG.';
            }
            if (stripos($contents, '<script') !== false || stripos($contents, 'javascript:') !== false
                || stripos($contents, 'onload=') !== false || stripos($contents, 'onerror=') !== false
            ) {
                return 'This SVG file is not allowed for security reasons.';
            }
        }

        return null;
    }

    /**
     * Deletes the previously stored logo file, if any. Resolves the
     * real path first and only unlinks when it's actually inside the
     * logos directory, so a malformed/legacy DB value can never cause
     * a deletion outside the intended folder.
     */
    private function deletePreviousLogo(?string $previousLogo, string $newFilename): void
    {
        if (!$previousLogo) {
            return;
        }

        $previousFilename = basename($previousLogo);
        if ($previousFilename === '' || $previousFilename === $newFilename) {
            return;
        }

        $realUploadDir = realpath(self::UPLOAD_DIR);
        $realPath      = realpath(self::UPLOAD_DIR . $previousFilename);

        if ($realPath !== false && $realUploadDir !== false && strpos($realPath, $realUploadDir) === 0) {
            @unlink($realPath);
        }
    }

    private function uploadErrorMessage(int $errorCode): string
    {
        switch ($errorCode) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return 'Logo must be 2 MB or smaller.';
            case UPLOAD_ERR_NO_FILE:
                return 'Please choose a logo file to upload.';
            case UPLOAD_ERR_PARTIAL:
                return 'The upload was interrupted. Please try again.';
            default:
                return 'Failed to upload the logo. Please try again.';
        }
    }
}
