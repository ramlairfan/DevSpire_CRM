-- =========================================================
-- DevSpire CRM - Sprint 05, Module 2, Part 2
-- Helpdesk: Business Hours & SLA Countdown Engine
--
-- Idempotent migration, same IF NOT EXISTS convention as
-- 007/009/010/011/012/013/014. Safe to run once against an existing
-- devspire_crm database with migrations 001-014 already applied.
--
-- Scope:
--   1. business_hours_settings — one row per tenant: enable/disable
--      flag, opening/closing time, and an optional lunch break.
--      Interpreted in the tenant's existing tenants.timezone column
--      (migration 004) — no new timezone column needed.
--   2. business_working_days — which weekdays (0=Sunday..6=Saturday)
--      are working days for a tenant. Presence of a row = working day,
--      same "existence marks membership" convention as
--      ticket_routing_state's single row per tenant.
--   3. holidays — tenant-specific dates excluded from SLA calculation.
--   4. tickets — four new nullable/defaulted columns supporting the
--      SLA Countdown Engine: the two calculated deadlines, the
--      timestamp of the first agent reply (first response is already
--      implicit in the existing open->pending transition — see
--      services/TicketService.php — this just persists when it
--      happened), and the pause/resume bookkeeping pair used to keep
--      "pending" tickets from consuming resolution SLA time while
--      awaiting the requester.
--
--   No breach detection, badges, escalation, notifications, or
--   reporting columns are introduced here — those are later Module 2
--   parts (3-5).
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- Table: business_hours_settings (one row per tenant)
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_hours_settings` (
  `tenant_id` int(10) UNSIGNED NOT NULL,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `opening_time` time NOT NULL DEFAULT '09:00:00',
  `closing_time` time NOT NULL DEFAULT '18:00:00',
  `lunch_break_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `lunch_start_time` time DEFAULT NULL,
  `lunch_end_time` time DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `business_hours_settings`
    ADD CONSTRAINT `fk_bizhours_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- ---------------------------------------------------------
-- Table: business_working_days (tenant_id, day_of_week) pairs
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `business_working_days` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` int(10) UNSIGNED NOT NULL,
  `day_of_week` tinyint(1) UNSIGNED NOT NULL COMMENT '0=Sunday .. 6=Saturday, PHP DateTime::format(w) convention',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bizday_tenant_day` (`tenant_id`,`day_of_week`),
  KEY `idx_bizday_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `business_working_days`
    ADD CONSTRAINT `fk_bizday_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- Seed the conventional Monday-Friday working week for every existing
-- tenant that has no working-day rows yet, so the engine has a sane
-- default the moment this migration runs instead of treating every
-- day as a holiday until a tenant admin visits the settings page.
INSERT IGNORE INTO `business_working_days` (`tenant_id`, `day_of_week`)
SELECT t.id, d.day_of_week
FROM `tenants` t
JOIN (SELECT 1 AS day_of_week UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5) d;

-- Seed default business_hours_settings (09:00-18:00, enabled) for
-- every existing tenant, same idempotent INSERT IGNORE spirit.
INSERT IGNORE INTO `business_hours_settings` (`tenant_id`)
SELECT t.id FROM `tenants` t;

-- ---------------------------------------------------------
-- Table: holidays
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS `holidays` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` int(10) UNSIGNED NOT NULL,
  `holiday_name` varchar(150) NOT NULL,
  `holiday_date` date NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_holiday_tenant_date` (`tenant_id`,`holiday_date`),
  KEY `idx_holiday_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `holidays`
    ADD CONSTRAINT `fk_holiday_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- ---------------------------------------------------------
-- tickets: SLA countdown tracking columns
-- ---------------------------------------------------------
ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS first_response_deadline DATETIME DEFAULT NULL AFTER routed_by_rule_id,
    ADD COLUMN IF NOT EXISTS resolution_deadline DATETIME DEFAULT NULL AFTER first_response_deadline,
    ADD COLUMN IF NOT EXISTS first_responded_at DATETIME DEFAULT NULL AFTER resolution_deadline,
    ADD COLUMN IF NOT EXISTS sla_paused_at DATETIME DEFAULT NULL AFTER first_responded_at,
    ADD COLUMN IF NOT EXISTS sla_paused_minutes INT UNSIGNED NOT NULL DEFAULT 0 AFTER sla_paused_at;

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- ALTER TABLE tickets
--     DROP COLUMN sla_paused_minutes,
--     DROP COLUMN sla_paused_at,
--     DROP COLUMN first_responded_at,
--     DROP COLUMN resolution_deadline,
--     DROP COLUMN first_response_deadline;
-- DROP TABLE IF EXISTS holidays;
-- ALTER TABLE business_working_days DROP FOREIGN KEY fk_bizday_tenant;
-- DROP TABLE IF EXISTS business_working_days;
-- ALTER TABLE business_hours_settings DROP FOREIGN KEY fk_bizhours_tenant;
-- DROP TABLE IF EXISTS business_hours_settings;
