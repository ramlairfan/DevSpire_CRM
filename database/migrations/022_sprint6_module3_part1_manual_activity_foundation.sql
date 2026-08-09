-- =========================================================
-- DevSpire CRM - Sprint 06, Module 3, Part 1
-- Manual Call & Meeting Logging — Manual Activity Foundation & Database
--
-- Idempotent migration for databases that already ran database.sql
-- + migrations 002-021. Uses an IF NOT EXISTS guard, same convention
-- as migrations 007/010/017/019/020. Safe to re-run.
--
-- Scope:
--   activities — one row per manually-logged Call or Meeting against
--   an existing Contact. No suitable existing table covers this:
--   audit_log (models/AuditLog.php) is a free-text event trail with
--   no first-class type/outcome columns, and isn't reused here to
--   avoid overloading it with query-heavy CRM interaction data —
--   this table follows the same "one focused table per feature"
--   precedent as migration 020's tasks table rather than migration
--   009's "expand audit_log" precedent, because the requirement here
--   (typed, filterable, queryable interaction records) doesn't fit
--   audit_log's free-text description model.
--
--   activity_type is a MySQL ENUM restricted to 'call'/'meeting',
--   same enum-column convention tasks.status/tasks.priority already
--   use (migration 020) — application-layer validation still lives
--   in services/ActivityService.php (Validator::inEnum()), same split
--   as TaskService.
--
--   outcome is a plain nullable VARCHAR, not an ENUM: the SRS for
--   this Part explicitly leaves outcome values open-ended ("unless
--   the existing SRS/project specifically defines fixed outcome
--   values, DO NOT hard-code an unnecessary outcome enum"), so it's
--   stored as free text the same way contacts.notes/tasks.description
--   already are, rather than introducing an enum the SRS didn't ask
--   for.
--
--   No activity_log/history table: creation itself is the only Part 1
--   requirement, and it's preserved as data on the row (created_by,
--   tenant_id, contact_id, activity_type, notes, outcome, created_at)
--   — the same "the row itself is the audit trail" approach
--   tasks.created_by/updated_by already uses. Part 1 does not require
--   an update path, so there is no updated_at/updated_by column here
--   (nothing will ever update this row in this Part) — consistent
--   with only adding columns a Part genuinely needs, same discipline
--   migration 020's docblock used ("No reminder/notification columns
--   — those belong to Part 2").
-- =========================================================

USE devspire_crm;

CREATE TABLE IF NOT EXISTS activities (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    contact_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED DEFAULT NULL,
    activity_type ENUM('call', 'meeting') NOT NULL,
    notes TEXT,
    outcome VARCHAR(100) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_activity_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_activity_contact
        FOREIGN KEY (contact_id) REFERENCES contacts(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_activity_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    INDEX idx_activities_tenant (tenant_id),
    INDEX idx_activities_tenant_contact (tenant_id, contact_id),
    INDEX idx_activities_tenant_type (tenant_id, activity_type),
    INDEX idx_activities_tenant_created (tenant_id, created_at)
) ENGINE=InnoDB;

-- =========================================================
-- Rollback (manual)
-- =========================================================
-- DROP TABLE IF EXISTS activities;
