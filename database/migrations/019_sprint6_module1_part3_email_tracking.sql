-- =========================================================
-- DevSpire CRM - Sprint 06, Module 1, Part 3
-- Email Open/Click Tracking & Final Integration
--
-- Idempotent migration for databases that already ran database.sql
-- + migrations 001-018. Safe to run once against an existing
-- devspire_crm database; column/table adds use IF NOT EXISTS guards
-- the same way migrations 007/013/017/018 do.
--
-- Scope:
--   1. tenants: two tracking-toggle columns. Reuses the existing
--      tenants table as the tenant's settings record (exact same
--      reasoning migration 007 documented for the branding columns)
--      rather than a new settings table.
--   2. email_log: one nullable opaque `tracking_token` column plus
--      lightweight aggregate columns (open_count/click_count/
--      first_opened_at/first_clicked_at/last_opened_at/
--      last_clicked_at) so the existing EmailLog::findByContact() /
--      findByDeal() `SELECT *` queries already used by the Contact/
--      Deal pages can show tracking status with zero new joins or
--      query methods.
--   3. email_tracking_links: one new table. Maps an opaque,
--      per-link token (put in the outbound tracking URL) to the
--      real destination URL, so the click-redirect endpoint never
--      has to trust a client-supplied destination — it only trusts
--      a token it minted and stored itself at send time.
--   4. email_tracking_events: one new table. The minimal open/click
--      event log described in Part 3's spec (email_log_id, tenant_id,
--      event_type, timestamp, destination_url for clicks). Also used
--      to de-duplicate rapid repeat requests from the same open/click.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- tenants: tracking toggles (default OFF — tracking is opt-in).
-- ---------------------------------------------------------
ALTER TABLE tenants
    ADD COLUMN IF NOT EXISTS track_email_opens TINYINT(1) NOT NULL DEFAULT 0 AFTER reply_to_email,
    ADD COLUMN IF NOT EXISTS track_email_clicks TINYINT(1) NOT NULL DEFAULT 0 AFTER track_email_opens;

-- ---------------------------------------------------------
-- email_log: opaque per-email tracking token + lightweight
-- aggregate counters used for display only (the authoritative
-- event history lives in email_tracking_events below).
-- ---------------------------------------------------------
ALTER TABLE email_log
    ADD COLUMN IF NOT EXISTS tracking_token CHAR(40) DEFAULT NULL AFTER updated_at,
    ADD COLUMN IF NOT EXISTS open_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER tracking_token,
    ADD COLUMN IF NOT EXISTS first_opened_at DATETIME DEFAULT NULL AFTER open_count,
    ADD COLUMN IF NOT EXISTS last_opened_at DATETIME DEFAULT NULL AFTER first_opened_at,
    ADD COLUMN IF NOT EXISTS click_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER last_opened_at,
    ADD COLUMN IF NOT EXISTS first_clicked_at DATETIME DEFAULT NULL AFTER click_count,
    ADD COLUMN IF NOT EXISTS last_clicked_at DATETIME DEFAULT NULL AFTER first_clicked_at;

ALTER TABLE email_log
    ADD UNIQUE INDEX IF NOT EXISTS uq_emaillog_tracking_token (tracking_token);

-- ---------------------------------------------------------
-- email_tracking_links: one row per trackable link rewritten into
-- an outbound email's body. link_token is what actually travels in
-- the tracking URL; destination_url is resolved server-side only.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS email_tracking_links (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    email_log_id INT UNSIGNED NOT NULL,
    link_token CHAR(40) NOT NULL,
    destination_url VARCHAR(1000) NOT NULL,
    click_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_emailtrackinglinks_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_emailtrackinglinks_emaillog
        FOREIGN KEY (email_log_id) REFERENCES email_log(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    UNIQUE INDEX uq_emailtrackinglinks_token (link_token),
    INDEX idx_emailtrackinglinks_emaillog (email_log_id),
    INDEX idx_emailtrackinglinks_tenant (tenant_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- email_tracking_events: minimal open/click event log.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS email_tracking_events (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    email_log_id INT UNSIGNED NOT NULL,
    event_type ENUM('open', 'click') NOT NULL,
    destination_url VARCHAR(1000) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_emailtrackingevents_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_emailtrackingevents_emaillog
        FOREIGN KEY (email_log_id) REFERENCES email_log(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    -- Supports both "history for this email" reads and the
    -- duplicate-event-suppression lookup (email_log_id + event_type,
    -- most recent first).
    INDEX idx_emailtrackingevents_emaillog_type_created (email_log_id, event_type, created_at),
    INDEX idx_emailtrackingevents_tenant (tenant_id)
) ENGINE=InnoDB;

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- DROP TABLE IF EXISTS email_tracking_events;
-- DROP TABLE IF EXISTS email_tracking_links;
--
-- ALTER TABLE email_log
--     DROP INDEX IF EXISTS uq_emaillog_tracking_token,
--     DROP COLUMN IF EXISTS last_clicked_at,
--     DROP COLUMN IF EXISTS first_clicked_at,
--     DROP COLUMN IF EXISTS click_count,
--     DROP COLUMN IF EXISTS last_opened_at,
--     DROP COLUMN IF EXISTS first_opened_at,
--     DROP COLUMN IF EXISTS open_count,
--     DROP COLUMN IF EXISTS tracking_token;
--
-- ALTER TABLE tenants
--     DROP COLUMN IF EXISTS track_email_clicks,
--     DROP COLUMN IF EXISTS track_email_opens;
