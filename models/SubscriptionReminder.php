<?php
/**
 * models/SubscriptionReminder.php
 *
 * Tracks which reminder milestones (7/3/1 day, expiry) have already
 * fired for a subscription's current billing cycle, keyed on
 * (subscription_id, reminder_type, renewal_date) so a renewal
 * automatically opens up a fresh set of reminders next cycle.
 */

declare(strict_types=1);

class SubscriptionReminder
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function alreadySent(int $subscriptionId, string $reminderType, string $renewalDate): bool
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM subscription_reminders
             WHERE subscription_id = :subscription_id AND reminder_type = :type AND renewal_date = :renewal_date
             LIMIT 1'
        );
        $stmt->execute([
            'subscription_id' => $subscriptionId,
            'type'            => $reminderType,
            'renewal_date'    => $renewalDate,
        ]);
        return (bool) $stmt->fetch();
    }

    public function record(int $subscriptionId, string $reminderType, string $renewalDate): void
    {
        $stmt = $this->db->prepare(
            'INSERT IGNORE INTO subscription_reminders (subscription_id, reminder_type, renewal_date)
             VALUES (:subscription_id, :type, :renewal_date)'
        );
        $stmt->execute([
            'subscription_id' => $subscriptionId,
            'type'            => $reminderType,
            'renewal_date'    => $renewalDate,
        ]);
    }
}
