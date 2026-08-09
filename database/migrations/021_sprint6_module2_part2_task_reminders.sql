-- =========================================================
-- DevSpire CRM - Sprint 06, Module 2, Part 2
-- Follow-up Task Management — Reminders & Overdue Task System
--
-- Idempotent migration for databases that already ran database.sql
-- + migrations 002-020. Uses ADD COLUMN/INDEX IF NOT EXISTS guards,
-- same convention as migrations 009/016/017. Safe to re-run.
--
-- Scope:
--   tasks.reminder_at — optional reminder date/time, application-
--   validated in TaskController/TaskService alongside the existing
--   due_date. A task without a reminder keeps reminder_at NULL and
--   behaves exactly as it did in Part 1.
--
--   tasks.reminder_sent_at — set once TaskReminderService has
--   delivered the reminder notification, so the scheduler/lazy check
--   never sends the same reminder twice. Mirrors the dedupe role
--   subscription_reminders plays for ReminderService, but kept as a
--   column here (one reminder per task, not a repeating cycle) rather
--   than a new tracking table.
--
--   No new "overdue" status/column — overdue is derived from
--   due_date + status in TaskService::isOverdue(), per the Part 2
--   spec's preference against duplicated state.
-- =========================================================

USE devspire_crm;

ALTER TABLE tasks
    ADD COLUMN IF NOT EXISTS reminder_at DATETIME NULL AFTER due_date,
    ADD COLUMN IF NOT EXISTS reminder_sent_at DATETIME NULL AFTER reminder_at;

ALTER TABLE tasks
    ADD INDEX IF NOT EXISTS idx_tasks_tenant_reminder_pending (tenant_id, reminder_at, reminder_sent_at);

-- =========================================================
-- Rollback (manual)
-- =========================================================
-- ALTER TABLE tasks DROP INDEX idx_tasks_tenant_reminder_pending;
-- ALTER TABLE tasks DROP COLUMN reminder_sent_at;
-- ALTER TABLE tasks DROP COLUMN reminder_at;
