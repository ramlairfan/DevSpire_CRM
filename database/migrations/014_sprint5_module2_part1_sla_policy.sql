-- =========================================================
-- DevSpire CRM - Sprint 05, Module 2, Part 1
-- Helpdesk: SLA Policy Foundation
--
-- Idempotent migration for databases that already ran database.sql
-- + migrations 001-013. Safe to run once against an existing
-- devspire_crm database; uses IF NOT EXISTS the same way migrations
-- 003-013 do.
--
-- Scope:
--   sla_policies — one row per tenant + ticket priority + (optional)
--   ticket category, holding the First Response Time Target and
--   Resolution Time Target (in minutes) for that combination, plus
--   an Active/Inactive flag. Tenant-scoped like every other table.
--   category_id is nullable — a policy with no category applies to
--   every category for that priority, same optional-FK convention
--   already used by tickets.category_id / ticket_routing_rules.set_category_id
--   (ON DELETE SET NULL: deleting a category never deletes an SLA
--   policy, it just widens it back to "all categories").
--
--   No countdown timer, business-hours/holiday calculation, breach
--   detection, reporting, notification, escalation, or background-job
--   columns are introduced here — those are later Module 2 parts.
-- =========================================================

USE devspire_crm;

CREATE TABLE IF NOT EXISTS `sla_policies` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` int(10) UNSIGNED NOT NULL,
  `priority` enum('low','medium','high','urgent') NOT NULL,
  `category_id` int(10) UNSIGNED DEFAULT NULL,
  `first_response_time_minutes` int(10) UNSIGNED NOT NULL,
  `resolution_time_minutes` int(10) UNSIGNED NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sla_policy_tenant_priority_category` (`tenant_id`,`priority`,`category_id`),
  KEY `idx_sla_policies_tenant` (`tenant_id`),
  KEY `fk_slapolicy_category` (`category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- NOTE: MySQL/MariaDB do not support "ADD CONSTRAINT IF NOT EXISTS" —
-- same caveat as migrations 006/013. Safe to run once; on a re-run,
-- check first with: SHOW CREATE TABLE sla_policies;
ALTER TABLE `sla_policies`
    ADD CONSTRAINT `fk_slapolicy_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
    ADD CONSTRAINT `fk_slapolicy_category` FOREIGN KEY (`category_id`) REFERENCES `ticket_categories` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- ALTER TABLE sla_policies
--     DROP FOREIGN KEY fk_slapolicy_category,
--     DROP FOREIGN KEY fk_slapolicy_tenant;
--
-- DROP TABLE IF EXISTS sla_policies;
