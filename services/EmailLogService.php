<?php
/**
 * services/EmailLogService.php
 *
 * Sprint 06, Module 1, Part 1 — Outbound Email Logging Foundation.
 *
 * Orchestrates outbound CRM email: validates the contact/deal it's
 * being logged against belongs to the caller's tenant, applies the
 * project's existing branding (TenantBrandingService::applyBrandingToEmail
 * — the same integration point TicketService::sendReplyEmail() and
 * every other email_log writer already uses), writes the email_log
 * row via the new EmailLog model, and attaches an "Email Sent" audit
 * event to the contact and/or deal's Activity Timeline (reusing
 * AuditLog exactly the way ContactService::getActivityTimeline() and
 * DealService::getDealTimeline() already project it — no new
 * timeline table or read path).
 *
 * No SMTP/mail library is introduced here — sending remains the
 * existing email_log stub mechanism every other module already uses.
 * This service is the single place that mechanism gets reused for
 * CRM-initiated (contact/deal) outbound email, so no future module
 * needs to duplicate the branding + logging + timeline sequence.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/EmailLog.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/Deal.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/TenantBrandingService.php';
require_once __DIR__ . '/EmailTrackingService.php';

class EmailLogService
{
    private PDO $db;
    private EmailLog $emailLogModel;
    private Contact $contactModel;
    private Deal $dealModel;
    private AuditLog $auditLog;
    private TenantBrandingService $brandingService;
    private EmailTrackingService $trackingService;

    public function __construct(PDO $db)
    {
        $this->db              = $db;
        $this->emailLogModel   = new EmailLog($db);
        $this->contactModel    = new Contact($db);
        $this->dealModel       = new Deal($db);
        $this->auditLog        = new AuditLog($db);
        $this->brandingService = new TenantBrandingService($db);
        // Sprint 06, Module 1, Part 3 — the single integration point
        // for optional open/click tracking, applied below strictly
        // after branding and before the email_log row is written.
        $this->trackingService = new EmailTrackingService($db);
    }

    /**
     * Logs one outbound email and attaches it to the relevant
     * contact/deal timeline(s).
     *
     * @param array $data {
     *   contact_id?: ?int, deal_id?: ?int, receiver: string,
     *   subject: string, body: string
     * }
     * @return array{success: bool, message?: string, email_log?: array}
     */
    public function sendEmail(int $tenantId, ?int $userId, array $data, ?string $ipAddress = null): array
    {
        $contactId = !empty($data['contact_id']) ? (int) $data['contact_id'] : null;
        $dealId    = !empty($data['deal_id']) ? (int) $data['deal_id'] : null;

        if ($contactId === null && $dealId === null) {
            return ['success' => false, 'message' => 'An email must be logged against a contact or a deal.'];
        }

        // --- Relationship validation -------------------------------
        // Same rule ContactService::createContact() applies to
        // account_id: a referenced record must belong to this exact
        // tenant, or it's treated as if it doesn't exist.
        $contact = null;
        if ($contactId !== null) {
            $contact = $this->contactModel->findByIdForTenant($contactId, $tenantId);
            if ($contact === null) {
                return ['success' => false, 'message' => 'The selected contact does not exist for this organization.'];
            }
        }

        $deal = null;
        if ($dealId !== null) {
            $deal = $this->dealModel->findByIdForTenant($dealId, $tenantId);
            if ($deal === null) {
                return ['success' => false, 'message' => 'The selected deal does not exist for this organization.'];
            }
        }

        $receiver = trim((string) ($data['receiver'] ?? ''));
        if ($receiver === '' || !filter_var($receiver, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'A valid receiver email address is required.'];
        }

        $subject = trim((string) ($data['subject'] ?? ''));
        if ($subject === '') {
            return ['success' => false, 'message' => 'Subject is required.'];
        }

        $body = trim((string) ($data['body'] ?? ''));
        if ($body === '') {
            return ['success' => false, 'message' => 'Email body is required.'];
        }

        $this->db->beginTransaction();

        try {
            // Reuses the exact same branding integration point every
            // other outgoing email in this project goes through.
            $branded = $this->brandingService->applyBrandingToEmail($tenantId, $subject, $body);

            // Sprint 06, Module 1, Part 3 — tracking is applied only
            // when the tenant has enabled it (EmailTrackingService
            // reads the toggles itself); when both are off this is a
            // no-op that returns the branded subject/body unchanged
            // and no tracking data is generated. Applied after
            // branding and before EmailLog::create() records the
            // final sent content, per the required send sequence.
            $tracked = $this->trackingService->applyTracking($tenantId, $branded['subject'], $branded['body']);

            $emailLogId = $this->emailLogModel->create($tenantId, [
                'contact_id'     => $contactId,
                'deal_id'        => $dealId,
                'receiver'       => $receiver,
                'sender'         => $branded['reply_to'],
                'subject'        => $tracked['subject'],
                'body'           => $tracked['body'],
                'status'         => 'sent',
                'sent_by'        => $userId,
                'tracking_token' => $tracked['tracking_token'],
            ]);

            // Click-tracking link tokens can only be persisted once
            // the email_log row (and therefore its id) exists.
            if (!empty($tracked['pending_links'])) {
                $this->trackingService->persistLinks($tenantId, $emailLogId, $tracked['pending_links']);
            }

            // --- Timeline integration -------------------------------
            // One audit event per linked entity so both the contact's
            // and the deal's Activity Timeline show this email, the
            // same way a duplicate contact/account "Relationship"
            // event is logged against both sides of a link elsewhere
            // in this project.
            $metadata = ['email_log_id' => $emailLogId, 'subject' => $subject, 'receiver' => $receiver, 'status' => 'sent'];

            if ($contactId !== null) {
                $contactName = trim(($contact['first_name'] ?? '') . ' ' . ($contact['last_name'] ?? ''));
                $this->auditLog->record(
                    $tenantId,
                    $userId,
                    'Email Sent',
                    "Emailed {$receiver} — \"{$subject}\" (sent)" . ($contactName !== '' ? " ({$contactName})" : ''),
                    'contact',
                    $contactId,
                    $ipAddress,
                    $metadata
                );
            }

            if ($dealId !== null) {
                $dealTitle = (string) ($deal['title'] ?? '');
                $this->auditLog->record(
                    $tenantId,
                    $userId,
                    'Email Sent',
                    "Emailed {$receiver} — \"{$subject}\" (sent)" . ($dealTitle !== '' ? " ({$dealTitle})" : ''),
                    'deal',
                    $dealId,
                    $ipAddress,
                    $metadata
                );
            }

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Outbound email logging failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to send this email due to a server error.'];
        }

        return [
            'success'   => true,
            'message'   => 'Email sent and logged successfully.',
            'email_log' => $this->emailLogModel->findByIdForTenant($emailLogId, $tenantId),
        ];
    }

    /** @return array{success: bool, message?: string, emails?: array} */
    public function getContactEmails(int $contactId, int $tenantId): array
    {
        if ($this->contactModel->findByIdForTenant($contactId, $tenantId) === null) {
            return ['success' => false, 'message' => 'Contact not found.'];
        }
        return ['success' => true, 'emails' => $this->emailLogModel->findByContact($tenantId, $contactId)];
    }

    /** @return array{success: bool, message?: string, emails?: array} */
    public function getDealEmails(int $dealId, int $tenantId): array
    {
        if ($this->dealModel->findByIdForTenant($dealId, $tenantId) === null) {
            return ['success' => false, 'message' => 'Deal not found.'];
        }
        return ['success' => true, 'emails' => $this->emailLogModel->findByDeal($tenantId, $dealId)];
    }
}
