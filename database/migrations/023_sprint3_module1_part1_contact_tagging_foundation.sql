-- =========================================================
-- DevSpire CRM - Sprint 03, Module 1 (CRM-2.4) - Part 1
-- Contact Tagging & Segmentation - Tag Foundation & Database
--
-- Idempotent migration for databases that already ran database.sql
-- + earlier migrations. CREATE TABLE uses IF NOT EXISTS, same
-- convention as migrations 008/017/020. Safe to re-run.
--
-- Scope: this is the foundational data layer for CRM-2.4 Part 1
-- only. Part 2 (tagging UI / multi-select / free-text creation) and
-- Part 3 (contact filtering / segmentation) build on top of this
-- unchanged — no UI, no filtering endpoints here.
--
--   tags — one row per tag, owned by exactly one tenant. Reuses the
--   tenant-scoped-unique-name convention (case-insensitive, enforced
--   in TagService::createTag() the same way ContactService checks
--   duplicates in the application layer rather than a DB-level
--   case-insensitive unique index, since collation varies between
--   the MySQL app database and the SQLite test suite).
--
--   contact_tags — many-to-many join between contacts and tags.
--   Composite primary key (contact_id, tag_id) is the duplicate-
--   relationship guard itself (INSERT IGNORE / catch-and-swallow at
--   the service layer, same "let the DB enforce the invariant"
--   posture as user_roles' own composite PK). Both FKs cascade on
--   delete: removing a contact or a tag should also remove the
--   relationship rows, not orphan them — unlike contacts.account_id
--   (SET NULL), there is no "keep the tag row but blank its contact"
--   concept for a pure join table.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- Table: tags
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS tags (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    name VARCHAR(50) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_tag_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    -- Tenant isolation index: every list/lookup query is scoped by
    -- tenant_id first (mirrors idx_accounts_tenant / idx_contacts_tenant).
    INDEX idx_tags_tenant (tenant_id),
    -- Composite index: tenant-scoped name lookup/sort — the duplicate-
    -- name check in TagService::createTag() and the tag list view.
    INDEX idx_tags_tenant_name (tenant_id, name),
    -- Enforces "unique tag name per tenant" at the database level as
    -- a hard backstop behind the application-layer check.
    UNIQUE KEY uq_tags_tenant_name (tenant_id, name)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: contact_tags
-- Many-to-many relationship between contacts and tags.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS contact_tags (
    contact_id INT UNSIGNED NOT NULL,
    tag_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (contact_id, tag_id),
    CONSTRAINT fk_contact_tag_contact
        FOREIGN KEY (contact_id) REFERENCES contacts(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT fk_contact_tag_tag
        FOREIGN KEY (tag_id) REFERENCES tags(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    -- Reverse lookup: "which contacts have this tag" (feeds Part 3
    -- segmentation without a new index later).
    INDEX idx_contact_tags_tag (tag_id)
) ENGINE=InnoDB;

-- =========================================================
-- Rollback (manual — run only if this migration must be reverted)
-- =========================================================
-- DROP TABLE IF EXISTS contact_tags;
-- DROP TABLE IF EXISTS tags;
