-- =========================================================
-- DevSpire CRM - Sprint 06, Module 1, Part 1
-- Outbound Email Logging Foundation
--
-- Idempotent migration for databases that already ran database.sql
-- + migrations 001-016. Safe to run once against an existing
-- devspire_crm database; column/index/constraint adds use IF NOT
-- EXISTS guards the same way migration 013 does.
--
-- Scope:
--   email_log already exists (Sprint 01 stub, extended in migration
--   013 for helpdesk ticket-reply emails). This project has no other
--   email table, and Part 1's requirement is to reuse it rather than
--   create a parallel one — so this migration only ADDs the columns
--   CRM outbound email logging needs and were not already present:
--     contact_id  - the contact this email was logged against (nullable;
--                    an email can be logged for a deal only)
--     deal_id     - the deal this email was logged against (nullable;
--                    an email can be logged for a contact only)
--     sender      - the effective From/Reply-To address the email was
--                    sent as (branding-resolved; see
--                    TenantBrandingService::applyBrandingToEmail)
--     status      - 'sent' / 'failed', mirrors the pattern already
--                    used by ticket_messages.email_status
--     sent_by     - the user who triggered the send (nullable —
--                    system-generated emails have no acting user)
--     sent_at     - when the send was attempted (kept distinct from
--                    created_at so a future scheduled-send feature has
--                    somewhere to record actual send time)
--     updated_at  - standard audit column, present on every other CRM
--                    table (contacts, deals, accounts, ...)
--   recipient_email / subject / body / tenant_id already exist and
--   are reused as-is for "receiver" / subject / body / tenant scoping.
--   No new email table or provider is introduced.
-- =========================================================

USE devspire_crm;

ALTER TABLE email_log
    ADD COLUMN IF NOT EXISTS contact_id INT UNSIGNED DEFAULT NULL AFTER tenant_id,
    ADD COLUMN IF NOT EXISTS deal_id INT UNSIGNED DEFAULT NULL AFTER contact_id,
    ADD COLUMN IF NOT EXISTS sender VARCHAR(150) DEFAULT NULL AFTER recipient_email,
    ADD COLUMN IF NOT EXISTS status ENUM('sent', 'failed') NOT NULL DEFAULT 'sent' AFTER body,
    ADD COLUMN IF NOT EXISTS sent_by INT UNSIGNED DEFAULT NULL AFTER status,
    ADD COLUMN IF NOT EXISTS sent_at DATETIME DEFAULT NULL AFTER sent_by,
    ADD COLUMN IF NOT EXISTS updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at;

-- NOTE: MySQL/MariaDB do not support "ADD CONSTRAINT IF NOT EXISTS" —
-- same caveat as migration 013. These statements are safe to run once;
-- on a re-run, drop the constraints first (see rollback section) or
-- skip if they already exist (check with: SHOW CREATE TABLE email_log;).
ALTER TABLE email_log
    ADD CONSTRAINT fk_emaillog_contact
        FOREIGN KEY (contact_id) REFERENCES contacts(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    ADD CONSTRAINT fk_emaillog_deal
        FOREIGN KEY (deal_id) REFERENCES deals(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    ADD CONSTRAINT fk_emaillog_sentby
        FOREIGN KEY (sent_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE;

ALTER TABLE email_log
    ADD INDEX IF NOT EXISTS idx_emaillog_contact (contact_id),
    ADD INDEX IF NOT EXISTS idx_emaillog_deal (deal_id),
    ADD INDEX IF NOT EXISTS idx_emaillog_tenant_created (tenant_id, created_at);

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- ALTER TABLE email_log
--     DROP FOREIGN KEY fk_emaillog_sentby,
--     DROP FOREIGN KEY fk_emaillog_deal,
--     DROP FOREIGN KEY fk_emaillog_contact;
--
-- ALTER TABLE email_log
--     DROP INDEX IF EXISTS idx_emaillog_tenant_created,
--     DROP INDEX IF EXISTS idx_emaillog_deal,
--     DROP INDEX IF EXISTS idx_emaillog_contact,
--     DROP COLUMN IF EXISTS updated_at,
--     DROP COLUMN IF EXISTS sent_at,
--     DROP COLUMN IF EXISTS sent_by,
--     DROP COLUMN IF EXISTS status,
--     DROP COLUMN IF EXISTS sender,
--     DROP COLUMN IF EXISTS deal_id,
--     DROP COLUMN IF EXISTS contact_id;
