<?php
/**
 * services/ReminderService.php
 *
 * Sends (database + stubbed email) reminders as a subscription
 * approaches its renewal_date: 7 days before, 3 days before, 1 day
 * before, and on the expiry date itself. subscription_reminders
 * de-dupes so the same milestone never fires twice in one cycle.
 *
 * Same lazy-evaluation model as GracePeriodService — called from
 * BillingController::dashboard() and reusable from a cron script.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Subscription.php';
require_once __DIR__ . '/../models/SubscriptionReminder.php';
require_once __DIR__ . '/../models/Notification.php';
require_once __DIR__ . '/TenantBrandingService.php';

class ReminderService
{
    /** @var array<int, string> days-before => reminder_type */
    private const MILESTONES = [
        7 => '7_day',
        3 => '3_day',
        1 => '1_day',
        0 => 'expiry',
    ];

    private PDO $db;
    private Subscription $subscriptionModel;
    private SubscriptionReminder $reminderModel;
    private Notification $notificationModel;
    private TenantBrandingService $brandingService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->subscriptionModel = new Subscription($db);
        $this->reminderModel = new SubscriptionReminder($db);
        $this->notificationModel = new Notification($db);
        // Sprint 02, Module 2 (CRM-1.4) Part 3 — applies tenant branding
        // to the stubbed reminder email below.
        $this->brandingService = new TenantBrandingService($db);
    }

    public function checkAndSendReminders(int $tenantId): void
    {
        $subscription = $this->subscriptionModel->findByTenantId($tenantId);
        if ($subscription === null || $subscription['status'] !== 'active') {
            return; // Already expired/grace/suspended — grace-period notice covers that instead.
        }

        $today = new DateTimeImmutable('today');
        $renewalDate = new DateTimeImmutable($subscription['renewal_date']);
        $daysUntil = (int) $today->diff($renewalDate)->format('%r%a');

        if (!array_key_exists($daysUntil, self::MILESTONES)) {
            return;
        }

        $reminderType = self::MILESTONES[$daysUntil];
        if ($this->reminderModel->alreadySent((int) $subscription['id'], $reminderType, $subscription['renewal_date'])) {
            return;
        }

        $title = $daysUntil > 0
            ? "Subscription renews in {$daysUntil} day" . ($daysUntil > 1 ? 's' : '')
            : 'Subscription renews today';
        $message = $daysUntil > 0
            ? "Your subscription is due for renewal on {$renewalDate->format('d F Y')}. Renew to avoid interruption."
            : "Your subscription renews today ({$renewalDate->format('d F Y')}). If payment is not completed, a grace period will begin.";

        $this->notificationModel->create($tenantId, null, 'subscription_reminder', $title, $message);
        $this->stubEmailReminder($tenantId, $title, $message);
        $this->reminderModel->record((int) $subscription['id'], $reminderType, $subscription['renewal_date']);
    }

    /**
     * Email notification structure — no SMTP exists in this project
     * (see TenantService::logWelcomeEmail), so this reuses the same
     * email_log table as a stand-in delivery record.
     */
    private function stubEmailReminder(int $tenantId, string $subject, string $body): void
    {
        // Sprint 02, Module 2 (CRM-1.4) Part 3 — centralized branding lookup.
        $branded = $this->brandingService->applyBrandingToEmail($tenantId, $subject, $body);

        $stmt = $this->db->prepare(
            'INSERT INTO email_log (tenant_id, recipient_email, subject, body) VALUES (:tenant_id, :email, :subject, :body)'
        );
        $stmt->execute([
            'tenant_id' => $tenantId,
            'email'     => '(tenant billing contact)',
            'subject'   => $branded['subject'],
            'body'      => $branded['body'],
        ]);
    }
}
