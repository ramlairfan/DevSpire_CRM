<?php
/**
 * models/EmailTracking.php
 *
 * Sprint 06, Module 1, Part 3 — Email Open/Click Tracking & Final
 * Integration.
 *
 * Data access for the two tables migration 019 adds:
 *   email_tracking_links  - opaque link_token -> real destination_url
 *                            mapping for click tracking (see
 *                            EmailTrackingService::applyTracking()).
 *   email_tracking_events - minimal open/click event log, also used
 *                            to de-duplicate rapid repeat requests
 *                            (see EmailTrackingService::DEDUP_WINDOW_SECONDS).
 *
 * Every method that resolves a tracking identifier back to data
 * reads tenant_id from the row itself rather than trusting a
 * caller-supplied value, the same "resolve identity from the opaque
 * token, never from client input" convention Tenant::findByTicketApiKey()
 * / Tenant::findByLeadApiKey() already use for their own public,
 * session-less endpoints.
 */

declare(strict_types=1);

class EmailTracking
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /** Persists one rewritten link's real destination, keyed by the opaque token placed in the outbound email. */
    public function createLink(int $tenantId, int $emailLogId, string $linkToken, string $destinationUrl): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO email_tracking_links (tenant_id, email_log_id, link_token, destination_url)
             VALUES (:tenant_id, :email_log_id, :link_token, :destination_url)'
        );
        $stmt->execute([
            'tenant_id'       => $tenantId,
            'email_log_id'    => $emailLogId,
            'link_token'      => $linkToken,
            'destination_url' => $destinationUrl,
        ]);
    }

    /**
     * Resolves a click-tracking URL's token back to its tenant,
     * email_log_id, and real destination. Returns null for an
     * unknown/invalid token rather than throwing — the public click
     * endpoint must never surface a PHP error to a recipient's inbox.
     */
    public function findLinkByToken(string $linkToken): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM email_tracking_links WHERE link_token = :token LIMIT 1');
        $stmt->execute(['token' => $linkToken]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function incrementLinkClickCount(int $linkId): void
    {
        $stmt = $this->db->prepare('UPDATE email_tracking_links SET click_count = click_count + 1 WHERE id = :id');
        $stmt->execute(['id' => $linkId]);
    }

    /**
     * @param string      $eventType       'open' or 'click'
     * @param string|null $destinationUrl  Only set for 'click' events.
     */
    public function recordEvent(int $tenantId, int $emailLogId, string $eventType, ?string $destinationUrl = null): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO email_tracking_events (tenant_id, email_log_id, event_type, destination_url)
             VALUES (:tenant_id, :email_log_id, :event_type, :destination_url)'
        );
        $stmt->execute([
            'tenant_id'       => $tenantId,
            'email_log_id'    => $emailLogId,
            'event_type'      => $eventType,
            'destination_url' => $destinationUrl,
        ]);
    }

    /**
     * Sprint 06, Module 1, Part 3 — Duplicate Event Handling. True if
     * an event of this type was already recorded for this email
     * within the last $windowSeconds, so an email client re-requesting
     * the open pixel (or a recipient double-clicking a link) doesn't
     * inflate open_count/click_count or spam the Activity Timeline.
     */
    public function hasRecentEvent(int $emailLogId, string $eventType, int $windowSeconds): bool
    {
        // Cutoff computed in PHP (not SQL NOW()/DATE_SUB()) — same
        // portability convention EmailLog::create() already uses for
        // sent_at, so this runs unchanged against both MySQL and the
        // SQLite database tests/email_tracking_test.php uses.
        $cutoff = date('Y-m-d H:i:s', time() - $windowSeconds);

        $stmt = $this->db->prepare(
            'SELECT id FROM email_tracking_events
             WHERE email_log_id = :email_log_id
               AND event_type = :event_type
               AND created_at >= :cutoff
             LIMIT 1'
        );
        $stmt->execute([
            'email_log_id' => $emailLogId,
            'event_type'   => $eventType,
            'cutoff'       => $cutoff,
        ]);
        return (bool) $stmt->fetch();
    }
}
