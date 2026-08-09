<?php
/**
 * services/TenantSuspensionService.php
 *
 * Sprint 02, Module 1 (CRM-1.3) — Tenant Suspension & Access Locking.
 *
 * Single place that suspends/reactivates a tenant, so the write-lock
 * check in core/TenantMiddleware.php, the Super-Admin-driven
 * controller action, and the billing-triggered path (GracePeriodService)
 * all go through the same logic instead of three separate
 * implementations. Reuses the existing `tenants.status` column, the
 * existing AuditLog/Notification models, and the existing email_log
 * stub mechanism — no new isolation, logging, or email system.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Notification.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/TenantBrandingService.php';

class TenantSuspensionService
{
    private PDO $db;
    private Tenant $tenantModel;
    private User $userModel;
    private Notification $notificationModel;
    private AuditLog $auditLog;
    private TenantBrandingService $brandingService;

    public function __construct(PDO $db)
    {
        $this->db                = $db;
        $this->tenantModel       = new Tenant($db);
        $this->userModel         = new User($db);
        $this->notificationModel = new Notification($db);
        $this->auditLog          = new AuditLog($db);
        // Sprint 02, Module 2 (CRM-1.4) Part 3 — applies tenant branding
        // to the suspension/reactivation email notices below.
        $this->brandingService   = new TenantBrandingService($db);
    }

    /**
     * Suspends a tenant, locking it to read-only access. Idempotent —
     * an already-suspended tenant is reported back rather than
     * re-suspended or double-notified.
     *
     * @param int|null $suspendedByUserId The acting Super Admin's user
     *                  id, or null when triggered automatically by the
     *                  billing/subscription lifecycle.
     */
    public function suspend(int $tenantId, ?int $suspendedByUserId, ?string $reason = null): array
    {
        $tenant = $this->tenantModel->findById($tenantId);
        if ($tenant === null) {
            return ['success' => false, 'message' => 'Tenant not found.'];
        }
        if ($tenant['status'] === 'suspended') {
            return ['success' => false, 'message' => 'Tenant is already suspended.'];
        }

        $reason = $reason !== null ? trim($reason) : null;
        if ($reason === '') {
            $reason = null;
        }

        $this->db->beginTransaction();
        try {
            $this->tenantModel->suspend($tenantId, $suspendedByUserId, $reason);
            $this->auditLog->record(
                $tenantId,
                $suspendedByUserId,
                'Tenant Suspended',
                $reason ?? 'No reason provided.'
            );
            $this->notifyTenantAdmins($tenantId, $reason);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Tenant suspension failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Suspension failed due to a server error. Please try again.'];
        }

        return ['success' => true, 'message' => 'Tenant suspended successfully.'];
    }

    /**
     * Reactivates a suspended tenant, restoring normal read/write
     * access. All existing tenant data is preserved — this only
     * flips the status flag back.
     */
    public function reactivate(int $tenantId, int $reactivatedByUserId): array
    {
        $tenant = $this->tenantModel->findById($tenantId);
        if ($tenant === null) {
            return ['success' => false, 'message' => 'Tenant not found.'];
        }
        if ($tenant['status'] !== 'suspended') {
            return ['success' => false, 'message' => 'Tenant is not currently suspended.'];
        }

        $this->db->beginTransaction();
        try {
            $this->tenantModel->reactivate($tenantId);
            $this->auditLog->record($tenantId, $reactivatedByUserId, 'Tenant Reactivated', 'Read/write access restored.');
            $this->notifyReactivation($tenantId);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Tenant reactivation failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Reactivation failed due to a server error. Please try again.'];
        }

        return ['success' => true, 'message' => 'Tenant reactivated successfully.'];
    }

    /**
     * Notifies every Tenant Admin for the tenant — reuses the existing
     * email_log stub (same pattern as TenantService's welcome email)
     * plus the existing Notification model (same pattern as
     * GracePeriodService's grace/suspension notices).
     */
    private function notifyTenantAdmins(int $tenantId, ?string $reason): void
    {
        $admins = $this->userModel->findByTenantIdAndRole($tenantId, 'Tenant Admin');
        if (empty($admins)) {
            return;
        }

        $suspendedAt = (new DateTimeImmutable('now'))->format('d F Y H:i');
        $reasonText  = $reason ?? 'No reason provided.';

        $subject = 'Your DevSpire workspace has been suspended';
        $body    = "Suspension Notice\n\n"
                 . "Reason: {$reasonText}\n"
                 . "Suspended on: {$suspendedAt}\n\n"
                 . "Your organization's account has been placed into read-only mode: "
                 . "creating, editing, and deleting records is temporarily disabled. "
                 . "Your dashboard, billing information, subscription details, invoice "
                 . "history, and payment history all remain viewable.\n\n"
                 . "To request reactivation, please contact your account representative "
                 . "or DevSpire support and reference the reason above.";

        foreach ($admins as $admin) {
            $this->logEmail($tenantId, (string) $admin['email'], $subject, $body);
            $this->notificationModel->create(
                $tenantId,
                (int) $admin['id'],
                'tenant_suspended',
                'Your organization has been suspended',
                $body
            );
        }
    }

    private function notifyReactivation(int $tenantId): void
    {
        $admins = $this->userModel->findByTenantIdAndRole($tenantId, 'Tenant Admin');
        if (empty($admins)) {
            return;
        }

        $subject = 'Your DevSpire workspace has been reactivated';
        $body    = "Reactivation Notice\n\n"
                 . "Your organization's account has been reactivated. Full read and write "
                 . "access has been restored, and all of your existing data is intact.";

        foreach ($admins as $admin) {
            $this->logEmail($tenantId, (string) $admin['email'], $subject, $body);
            $this->notificationModel->create(
                $tenantId,
                (int) $admin['id'],
                'tenant_reactivated',
                'Your organization has been reactivated',
                $body
            );
        }
    }

    /**
     * Same email_log stub mechanism already used by TenantService — no
     * new email provider. Sprint 02, Module 2 (CRM-1.4) Part 3 — routes
     * subject/body through TenantBrandingService first so both callers
     * above pick up the tenant's branding automatically.
     */
    private function logEmail(int $tenantId, string $recipientEmail, string $subject, string $body): void
    {
        $branded = $this->brandingService->applyBrandingToEmail($tenantId, $subject, $body);

        $stmt = $this->db->prepare(
            'INSERT INTO email_log (tenant_id, recipient_email, subject, body) VALUES (:tenant_id, :email, :subject, :body)'
        );
        $stmt->execute([
            'tenant_id' => $tenantId,
            'email'     => $recipientEmail,
            'subject'   => $branded['subject'],
            'body'      => $branded['body'],
        ]);
    }
}
