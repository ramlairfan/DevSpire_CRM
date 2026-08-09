-- =========================================================
-- DevSpire CRM - Sprint 05, Module 3, Part 3
-- Helpdesk: Ticket Resolution Workflow — Auto-Close & Customer
-- Reopen Window
--
-- Idempotent migration, same IF NOT EXISTS convention as
-- 007/009/010/011/012/013/014/015. Safe to run once against an
-- existing devspire_crm database with migrations 001-015 already
-- applied.
--
-- Scope:
--   1. ticket_resolution_settings — one row per tenant (same shape as
--      business_hours_settings, migration 015): whether auto-close is
--      enabled, how many days after resolution a ticket auto-closes,
--      and how many days after resolution a customer may still
--      reopen it. Seeded with sane defaults (enabled, 3 days,
--      7 days) for every existing tenant.
--   2. tickets — five new nullable/defaulted columns: who resolved it
--      and when, when it's due to auto-close, and who/when reopened
--      it (reopened_by is nullable because the one customer-facing
--      channel this project has — inbound email threading, see
--      TicketService::captureFromEmail() — has no customer user_id
--      to attribute a reopen to; NULL there means "reopened by the
--      requester via email/system", matching the existing
--      "actor NULL = system" convention audit_log already uses,
--      e.g. TicketService::captureFromEmail()'s own audit entries).
--
--   No dashboard, reporting, or analytics columns are introduced
--   here — out of scope for Part 3.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- Table: ticket_resolution_settings (one row per tenant)
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ticket_resolution_settings` (
  `tenant_id` int(10) UNSIGNED NOT NULL,
  `auto_close_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `auto_close_days` int(10) UNSIGNED NOT NULL DEFAULT 3,
  `reopen_window_days` int(10) UNSIGNED NOT NULL DEFAULT 7,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `ticket_resolution_settings`
    ADD CONSTRAINT `fk_ticketresolutionsettings_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- Seed default settings (enabled, 3-day auto-close, 7-day reopen
-- window) for every existing tenant, same idempotent INSERT IGNORE
-- spirit as migration 015's business_hours_settings/working_days seed.
INSERT IGNORE INTO `ticket_resolution_settings` (`tenant_id`)
SELECT t.id FROM `tenants` t;

-- ---------------------------------------------------------
-- tickets: resolution / auto-close / reopen tracking columns
-- ---------------------------------------------------------
ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS resolved_at DATETIME DEFAULT NULL AFTER sla_paused_minutes,
    ADD COLUMN IF NOT EXISTS resolved_by INT UNSIGNED DEFAULT NULL AFTER resolved_at,
    ADD COLUMN IF NOT EXISTS auto_close_at DATETIME DEFAULT NULL AFTER resolved_by,
    ADD COLUMN IF NOT EXISTS reopened_at DATETIME DEFAULT NULL AFTER auto_close_at,
    ADD COLUMN IF NOT EXISTS reopened_by INT UNSIGNED DEFAULT NULL AFTER reopened_at;

-- NOTE: MySQL/MariaDB do not support "ADD CONSTRAINT IF NOT EXISTS" —
-- same caveat as migrations 006/013/014. Safe to run once; on a
-- re-run, check first with: SHOW CREATE TABLE tickets;
ALTER TABLE tickets
    ADD CONSTRAINT `fk_ticket_resolved_by` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    ADD CONSTRAINT `fk_ticket_reopened_by` FOREIGN KEY (`reopened_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;

ALTER TABLE tickets
    ADD INDEX IF NOT EXISTS idx_tickets_tenant_autoclose (tenant_id, status, auto_close_at);

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- ALTER TABLE tickets DROP INDEX idx_tickets_tenant_autoclose;
-- ALTER TABLE tickets DROP FOREIGN KEY fk_ticket_reopened_by;
-- ALTER TABLE tickets DROP FOREIGN KEY fk_ticket_resolved_by;
-- ALTER TABLE tickets
--     DROP COLUMN reopened_by,
--     DROP COLUMN reopened_at,
--     DROP COLUMN auto_close_at,
--     DROP COLUMN resolved_by,
--     DROP COLUMN resolved_at;
-- ALTER TABLE ticket_resolution_settings DROP FOREIGN KEY fk_ticketresolutionsettings_tenant;
-- DROP TABLE IF EXISTS ticket_resolution_settings;
