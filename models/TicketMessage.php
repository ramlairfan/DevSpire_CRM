<?php
/**
 * models/TicketMessage.php
 *
 * Data access for ticket_messages — the conversation thread on a
 * ticket. Sprint 04. The inbound email's body becomes the ticket's
 * first message (source='email', sender_email set, author_user_id
 * null); agents add public replies or internal-only notes after
 * that (author_user_id set, sender_email null).
 *
 * Sprint 05, Module 1, Part 2 — Outgoing Email Integration adds three
 * columns (migration 013) tracking each reply's own email-delivery
 * state: email_status ('not_applicable' for internal notes and the
 * original inbound message / 'sent' / 'failed'), email_message_id
 * (the outgoing Message-ID used for threading), and email_sent_at.
 * See TicketService::addReply() and ::sendReplyEmail().
 */

declare(strict_types=1);

class TicketMessage
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function findByTicketId(int $ticketId, int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT tm.*, users.name AS author_name
             FROM ticket_messages tm
             LEFT JOIN users ON users.id = tm.author_user_id AND users.tenant_id = tm.tenant_id
             WHERE tm.ticket_id = :ticket_id AND tm.tenant_id = :tenant_id
             ORDER BY tm.created_at ASC'
        );
        $stmt->execute(['ticket_id' => $ticketId, 'tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function create(int $tenantId, int $ticketId, array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO ticket_messages (tenant_id, ticket_id, body, is_internal, author_user_id, sender_email)
             VALUES (:tenant_id, :ticket_id, :body, :is_internal, :author_user_id, :sender_email)'
        );
        $stmt->execute([
            'tenant_id'      => $tenantId,
            'ticket_id'      => $ticketId,
            'body'           => $data['body'],
            'is_internal'    => !empty($data['is_internal']) ? 1 : 0,
            'author_user_id' => $data['author_user_id'] ?? null,
            'sender_email'   => $data['sender_email'] ?? null,
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Sprint 05, Module 1, Part 2 — records that this reply's email
     * was written to email_log successfully, and the Message-ID it
     * was sent under (so a later reply on the same ticket can thread
     * off of it via In-Reply-To).
     */
    public function markEmailSent(int $messageId, int $tenantId, string $emailMessageId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE ticket_messages
             SET email_status = 'sent', email_message_id = :email_message_id, email_sent_at = NOW()
             WHERE id = :id AND tenant_id = :tenant_id"
        );
        $stmt->execute([
            'email_message_id' => $emailMessageId,
            'id'               => $messageId,
            'tenant_id'        => $tenantId,
        ]);
    }

    /**
     * Sprint 05, Module 1, Part 2 — records that this reply's email
     * attempt failed. The reply itself stays saved either way (this
     * is called after the message row already exists) — a failed
     * send must never lose the agent's reply.
     */
    public function markEmailFailed(int $messageId, int $tenantId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE ticket_messages
             SET email_status = 'failed'
             WHERE id = :id AND tenant_id = :tenant_id"
        );
        $stmt->execute(['id' => $messageId, 'tenant_id' => $tenantId]);
    }
}
