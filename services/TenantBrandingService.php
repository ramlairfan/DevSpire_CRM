<?php
/**
 * services/TenantBrandingService.php
 *
 * Sprint 02, Module 2 (CRM-1.4) Part 1 — backend foundation for
 * tenant branding. Reuses the existing tenants table (already the
 * tenant's settings record — see Tenant::updateProfile) rather than a
 * separate branding table, since these fields are 1:1 with a tenant,
 * and the existing AuditLog model rather than a new logging mechanism.
 *
 * Part 1 scope only: workspace_name, support_email, reply_to_email.
 * Logo upload and UI pages were later parts (2). Part 3 adds
 * applyBrandingToEmail() below: the single place every outgoing
 * "email" (currently the project-wide email_log stub — see
 * TenantService::logWelcomeEmail) goes to get tenant branding applied,
 * so no controller/service duplicates the lookup or the fallback
 * logic itself.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/AuditLog.php';

class TenantBrandingService
{
    /**
     * Sprint 02, Module 2 (CRM-1.4) Part 3 — fallback identity used in
     * outgoing email branding when a tenant hasn't configured its own
     * workspace name / reply-to yet. No such application-wide default
     * existed before this part (the rest of the app hardcodes "DevSpire
     * CRM" directly in view titles); these constants give the email
     * path one equivalent default instead of duplicating that string.
     */
    private const DEFAULT_WORKSPACE_NAME = 'DevSpire CRM';
    private const DEFAULT_REPLY_TO_EMAIL = 'no-reply@devspire-crm.local';

    private PDO $db;
    private Tenant $tenantModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->db          = $db;
        $this->tenantModel = new Tenant($db);
        $this->auditLog    = new AuditLog($db);
    }

    /** @return array{success: bool, message?: string, branding?: array} */
    public function getBranding(int $tenantId): array
    {
        $branding = $this->tenantModel->getBranding($tenantId);
        if ($branding === null) {
            return ['success' => false, 'message' => 'Tenant not found.'];
        }

        return ['success' => true, 'branding' => $branding];
    }

    /**
     * @param array $data Validated input: workspace_name, support_email, reply_to_email
     * @return array{success: bool, message: string, branding?: array}
     */
    public function updateBranding(int $tenantId, ?int $userId, array $data): array
    {
        $tenant = $this->tenantModel->findById($tenantId);
        if ($tenant === null) {
            return ['success' => false, 'message' => 'Tenant not found.'];
        }

        $this->db->beginTransaction();

        try {
            $this->tenantModel->updateBranding(
                $tenantId,
                trim((string) $data['workspace_name']),
                trim((string) $data['support_email']),
                trim((string) $data['reply_to_email'])
            );

            $this->auditLog->record($tenantId, $userId, 'Branding Updated', 'Workspace branding settings updated.');

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Tenant branding update failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Branding update failed due to a server error. Please try again.'];
        }

        return [
            'success'  => true,
            'message'  => 'Branding settings updated successfully.',
            'branding' => $this->tenantModel->getBranding($tenantId),
        ];
    }

    /**
     * Sprint 02, Module 2 (CRM-1.4) Part 3 — applies this tenant's
     * branding (workspace name, support email, reply-to email) to an
     * outgoing email's subject/body, with graceful fallback to
     * DevSpire's own defaults when branding is missing or unreadable.
     *
     * This is the single integration point every email_log writer
     * (TenantService, TenantSuspensionService, WorkspaceInitializationService,
     * ReminderService) calls instead of each duplicating its own
     * branding lookup. No SMTP/mail-library integration is introduced —
     * this only shapes the content and reports the effective Reply-To
     * address the caller should record/use; sending remains exactly
     * the existing email_log stub mechanism.
     *
     * @return array{subject: string, body: string, reply_to: string}
     */
    public function applyBrandingToEmail(int $tenantId, string $subject, string $body): array
    {
        // Wrapped defensively: branding columns are part of the tenants
        // table added in Part 1's migration. If they're ever unreadable
        // for any reason, the email must still go out unbranded rather
        // than fail the whole calling transaction (Part 3 requirement:
        // "Do not throw errors. Do not break existing pages.").
        try {
            $branding = $this->tenantModel->getBranding($tenantId) ?? [];
        } catch (Throwable $e) {
            $branding = [];
        }

        $workspaceName = trim((string) ($branding['workspace_name'] ?? ''));
        $supportEmail  = trim((string) ($branding['support_email'] ?? ''));
        $replyToEmail  = trim((string) ($branding['reply_to_email'] ?? ''));

        $displayName = $workspaceName !== '' ? $workspaceName : self::DEFAULT_WORKSPACE_NAME;
        $replyTo     = $replyToEmail !== '' ? $replyToEmail : self::DEFAULT_REPLY_TO_EMAIL;

        // Subject: prefixed with the workspace name once branded, so a
        // tenant's recipients can recognise which workspace the message
        // is from. Falls back to the caller's original subject as-is.
        $brandedSubject = $workspaceName !== '' ? "[{$displayName}] {$subject}" : $subject;

        $footer = "-- \n{$displayName}";
        if ($supportEmail !== '') {
            $footer .= "\nSupport: {$supportEmail}";
        }
        $footer .= "\nReply-To: {$replyTo}";

        return [
            'subject'  => $brandedSubject,
            'body'     => $body . "\n\n" . $footer,
            'reply_to' => $replyTo,
        ];
    }
}
