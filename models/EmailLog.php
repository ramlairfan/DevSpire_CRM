<?php
/**
 * models/EmailLog.php
 *
 * Sprint 06, Module 1, Part 1 — Outbound Email Logging Foundation.
 *
 * Data access for the (existing, now-extended — see migration 017)
 * email_log table. Sprint 05's TicketService wrote to email_log
 * directly with raw SQL because until now nothing else needed a
 * shared model; this is that model, so CRM outbound email logging
 * (and anything else that logs email in the future) reuses one data
 * access layer instead of duplicating INSERT/SELECT statements.
 *
 * Every method is tenant-scoped: tenant_id is always an explicit
 * parameter and always part of the WHERE clause, so a row can never
 * be read or written outside the caller's own tenant.
 */

declare(strict_types=1);

class EmailLog
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param array $data {
     *   contact_id?: ?int, deal_id?: ?int, receiver: string, sender?: ?string,
     *   subject: string, body: string, status?: string, sent_by?: ?int,
     *   tracking_token?: ?string
     * }
     */
    public function create(int $tenantId, array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO email_log
                (tenant_id, contact_id, deal_id, recipient_email, sender, subject, body, status, sent_by, sent_at, tracking_token)
             VALUES
                (:tenant_id, :contact_id, :deal_id, :recipient_email, :sender, :subject, :body, :status, :sent_by, :sent_at, :tracking_token)'
        );
        $stmt->execute([
            'tenant_id'       => $tenantId,
            'contact_id'      => $data['contact_id'] ?? null,
            'deal_id'         => $data['deal_id'] ?? null,
            'recipient_email' => $data['receiver'],
            'sender'          => $data['sender'] ?? null,
            'subject'         => $data['subject'],
            'body'            => $data['body'],
            'status'          => $data['status'] ?? 'sent',
            'sent_by'         => $data['sent_by'] ?? null,
            'sent_at'         => date('Y-m-d H:i:s'),
            // Sprint 06, Module 1, Part 3 — null unless the tenant has
            // open or click tracking enabled (see
            // EmailTrackingService::applyTracking()); this column is
            // the opaque identifier the public open-pixel endpoint
            // resolves, never an exposed internal id.
            'tracking_token'  => $data['tracking_token'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Sprint 06, Module 1, Part 3 — resolves the public open-tracking
     * pixel's opaque token back to its email_log row. Not tenant-scoped
     * by parameter (there's no session/tenant to scope by on this
     * public endpoint) — the returned row's own tenant_id is what the
     * caller must use for every subsequent tenant-scoped operation,
     * the same "identity comes from the token, not from client input"
     * rule Tenant::findByTicketApiKey() already follows.
     */
    public function findByTrackingToken(string $token): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM email_log WHERE tracking_token = :token LIMIT 1');
        $stmt->execute(['token' => $token]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** Sprint 06, Module 1, Part 3 — records one de-duplicated open event's aggregate counters. */
    public function incrementOpenCount(int $id, int $tenantId): void
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            'UPDATE email_log
             SET open_count = open_count + 1,
                 first_opened_at = COALESCE(first_opened_at, :now),
                 last_opened_at = :now
             WHERE id = :id AND tenant_id = :tenant_id'
        );
        $stmt->execute(['now' => $now, 'id' => $id, 'tenant_id' => $tenantId]);
    }

    /** Sprint 06, Module 1, Part 3 — records one de-duplicated click event's aggregate counters. */
    public function incrementClickCount(int $id, int $tenantId): void
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            'UPDATE email_log
             SET click_count = click_count + 1,
                 first_clicked_at = COALESCE(first_clicked_at, :now),
                 last_clicked_at = :now
             WHERE id = :id AND tenant_id = :tenant_id'
        );
        $stmt->execute(['now' => $now, 'id' => $id, 'tenant_id' => $tenantId]);
    }

    public function findByIdForTenant(int $id, int $tenantId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM email_log WHERE id = :id AND tenant_id = :tenant_id LIMIT 1');
        $stmt->execute(['id' => $id, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** Every logged email for one contact, most recent first. */
    public function findByContact(int $tenantId, int $contactId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM email_log
             WHERE tenant_id = :tenant_id AND contact_id = :contact_id
             ORDER BY created_at DESC'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'contact_id' => $contactId]);
        return $stmt->fetchAll();
    }

    /** Every logged email for one deal, most recent first. */
    public function findByDeal(int $tenantId, int $dealId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM email_log
             WHERE tenant_id = :tenant_id AND deal_id = :deal_id
             ORDER BY created_at DESC'
        );
        $stmt->execute(['tenant_id' => $tenantId, 'deal_id' => $dealId]);
        return $stmt->fetchAll();
    }

    /** Marks a previously-logged email failed (e.g. a future real SMTP integration reports a bounce). */
    public function markFailed(int $id, int $tenantId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE email_log SET status = 'failed' WHERE id = :id AND tenant_id = :tenant_id"
        );
        $stmt->execute(['id' => $id, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    public function delete(int $id, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM email_log WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $id, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }
}
