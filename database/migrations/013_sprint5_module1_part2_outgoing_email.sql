-- =========================================================
-- DevSpire CRM - Sprint 05, Module 1, Part 2
-- Helpdesk: Outgoing Email Integration
--
-- Idempotent migration for databases that already ran database.sql
-- + migrations 001-012. Safe to run once against an existing
-- devspire_crm database; column/index adds use IF NOT EXISTS guards
-- the same way migrations 003-012 do.
--
-- Scope:
--   1. ticket_messages — three new columns so a public reply's
--      email-delivery state is visible right on the message itself
--      (no join required to render "Sent to customer" / "Delivery
--      failed" in the conversation thread):
--        email_status     - not_applicable (internal notes, and the
--                            original inbound message) / sent / failed
--        email_message_id - the outgoing Message-ID assigned to this
--                            reply's email, for threading
--        email_sent_at    - when the email_log row was written
--   2. email_log — reused as-is (same stub mechanism already used by
--      TenantService/TenantSuspensionService/WorkspaceInitializationService/
--      ReminderService, see TenantBrandingService::applyBrandingToEmail).
--      Four columns added so a logged email can be traced back to the
--      exact ticket + reply it came from, and so threading headers
--      (Message-ID / In-Reply-To) are recorded instead of only the
--      rendered subject/body:
--        ticket_id, ticket_message_id (FK'd, ticket_message_id UNIQUE
--          so the database itself refuses a second logged email for
--          the same reply — belt-and-braces alongside the application
--          check in TicketService::addReply()), message_id, in_reply_to.
--      No new email table/provider introduced.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- ticket_messages: per-reply email delivery state
-- ---------------------------------------------------------
ALTER TABLE ticket_messages
    ADD COLUMN IF NOT EXISTS email_status ENUM('not_applicable', 'sent', 'failed') NOT NULL DEFAULT 'not_applicable' AFTER sender_email,
    ADD COLUMN IF NOT EXISTS email_message_id VARCHAR(255) DEFAULT NULL AFTER email_status,
    ADD COLUMN IF NOT EXISTS email_sent_at DATETIME DEFAULT NULL AFTER email_message_id;

-- ---------------------------------------------------------
-- email_log: trace an outgoing email back to its ticket/reply,
-- plus the threading identifiers used on the outgoing message.
-- ---------------------------------------------------------
ALTER TABLE email_log
    ADD COLUMN IF NOT EXISTS ticket_id INT UNSIGNED DEFAULT NULL AFTER tenant_id,
    ADD COLUMN IF NOT EXISTS ticket_message_id INT UNSIGNED DEFAULT NULL AFTER ticket_id,
    ADD COLUMN IF NOT EXISTS message_id VARCHAR(255) DEFAULT NULL AFTER body,
    ADD COLUMN IF NOT EXISTS in_reply_to VARCHAR(255) DEFAULT NULL AFTER message_id;

-- NOTE: MySQL/MariaDB do not support "ADD CONSTRAINT IF NOT EXISTS" —
-- same caveat as migration 006. These statements are safe to run once;
-- on a re-run, drop the constraints first (see rollback section) or
-- skip if they already exist (check with: SHOW CREATE TABLE email_log;).
ALTER TABLE email_log
    ADD CONSTRAINT fk_emaillog_ticket
        FOREIGN KEY (ticket_id) REFERENCES tickets(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    ADD CONSTRAINT fk_emaillog_ticketmessage
        FOREIGN KEY (ticket_message_id) REFERENCES ticket_messages(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE;

-- One logged email per reply, enforced at the database level — the
-- same "prevent duplicate emails" guarantee TicketService::addReply()
-- already checks for in the application before it ever attempts to
-- write this row.
ALTER TABLE email_log
    ADD UNIQUE INDEX IF NOT EXISTS uq_emaillog_ticket_message (ticket_message_id);

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- ALTER TABLE email_log
--     DROP FOREIGN KEY fk_emaillog_ticketmessage,
--     DROP FOREIGN KEY fk_emaillog_ticket;
--
-- ALTER TABLE email_log
--     DROP INDEX IF EXISTS uq_emaillog_ticket_message,
--     DROP COLUMN IF EXISTS in_reply_to,
--     DROP COLUMN IF EXISTS message_id,
--     DROP COLUMN IF EXISTS ticket_message_id,
--     DROP COLUMN IF EXISTS ticket_id;
--
-- ALTER TABLE ticket_messages
--     DROP COLUMN IF EXISTS email_sent_at,
--     DROP COLUMN IF EXISTS email_message_id,
--     DROP COLUMN IF EXISTS email_status;
