-- =========================================================
-- DevSpire CRM - Sprint 06, Module 2, Part 1
-- Follow-up Task Management — Task Foundation & CRUD
--
-- Idempotent migration for databases that already ran database.sql
-- + migrations 002-019. Uses IF NOT EXISTS guards, same convention
-- as migrations 007/010/017/019. Safe to re-run.
--
-- Scope:
--   tasks — one row per follow-up task. Optionally linked to exactly
--   one of Contact / Deal / Ticket (all three nullable, enforced
--   mutually exclusive in TaskService::validateRelations() — the
--   application layer, same place Deal's account/contact/owner/stage
--   tenant-ownership checks live, rather than a DB CHECK constraint),
--   optionally assigned to a tenant user. Status/priority use the
--   same ENUM + application-layer Validator::inEnum() convention as
--   deals.status. No reminder/notification columns — those belong to
--   Part 2, per the SRS scope for this Part.
--
--   Task Movement/history is NOT a separate table — completeTask()/
--   updateTask() log to the existing audit_log (entity_type='task'),
--   the same pattern already established for Contacts (Sprint 03,
--   Module 1) and Deals (Sprint 03, Module 3), so a Task Activity
--   Timeline can reuse AuditLog::findByEntity() for free later if
--   ever needed — no new history table.
-- =========================================================

USE devspire_crm;

CREATE TABLE IF NOT EXISTS tasks (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    title VARCHAR(150) NOT NULL,
    description TEXT,
    status ENUM('open', 'completed') NOT NULL DEFAULT 'open',
    priority ENUM('low', 'medium', 'high') NOT NULL DEFAULT 'medium',
    due_date DATE DEFAULT NULL,
    assigned_to INT UNSIGNED DEFAULT NULL,
    contact_id INT UNSIGNED DEFAULT NULL,
    deal_id INT UNSIGNED DEFAULT NULL,
    ticket_id INT UNSIGNED DEFAULT NULL,
    completed_at DATETIME DEFAULT NULL,
    created_by INT UNSIGNED DEFAULT NULL,
    updated_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_task_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_task_assigned_to
        FOREIGN KEY (assigned_to) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_task_contact
        FOREIGN KEY (contact_id) REFERENCES contacts(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_task_deal
        FOREIGN KEY (deal_id) REFERENCES deals(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_task_ticket
        FOREIGN KEY (ticket_id) REFERENCES tickets(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_task_created_by
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    CONSTRAINT fk_task_updated_by
        FOREIGN KEY (updated_by) REFERENCES users(id)
        ON DELETE SET NULL
        ON UPDATE CASCADE,
    INDEX idx_tasks_tenant (tenant_id),
    INDEX idx_tasks_tenant_status (tenant_id, status),
    INDEX idx_tasks_tenant_priority (tenant_id, priority),
    INDEX idx_tasks_tenant_due (tenant_id, due_date),
    INDEX idx_tasks_tenant_assigned (tenant_id, assigned_to),
    INDEX idx_tasks_tenant_contact (tenant_id, contact_id),
    INDEX idx_tasks_tenant_deal (tenant_id, deal_id),
    INDEX idx_tasks_tenant_ticket (tenant_id, ticket_id)
) ENGINE=InnoDB;

-- =========================================================
-- Rollback (manual)
-- =========================================================
-- DROP TABLE IF EXISTS tasks;
