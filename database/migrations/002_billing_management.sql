-- =========================================================
-- DevSpire CRM - Sprint 01: Module 2 (CRM-11.2 / 11.3 / 11.4)
-- Billing Dashboard, Plan Upgrade/Downgrade, Proration,
-- Invoices, Payments, Grace Period, Reminder Notifications
--
-- Idempotent migration for databases that already ran the base
-- database.sql (plans/subscriptions already exist). Safe to run
-- once against an existing devspire_crm database.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- plans: add price (needed for the billing dashboard + proration;
-- was missing from Sprint 01 Phase 1 which only tracked modules/limits).
-- ---------------------------------------------------------
ALTER TABLE plans
    ADD COLUMN price DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER plan_name;

UPDATE plans SET price = 10.00 WHERE plan_name = 'Basic';
UPDATE plans SET price = 25.00 WHERE plan_name = 'Pro';
UPDATE plans SET price = 60.00 WHERE plan_name = 'Enterprise';

-- ---------------------------------------------------------
-- subscriptions: track the grace-period window separately from
-- renewal_date, so PlanMiddleware/GracePeriodService can tell
-- "expired but still in grace" apart from "hard suspended".
-- ---------------------------------------------------------
ALTER TABLE subscriptions
    ADD COLUMN grace_until DATETIME NULL AFTER renewal_date;

-- ---------------------------------------------------------
-- Table: invoices
-- One row per billing event (plan upgrade, renewal). Scoped by
-- tenant_id directly (in addition to subscription_id) to match this
-- project's existing tenant-isolation convention (see users, audit_log).
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS invoices (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    subscription_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    invoice_number VARCHAR(50) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    tax DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(10,2) NOT NULL,
    status ENUM('unpaid', 'paid', 'void') NOT NULL DEFAULT 'unpaid',
    invoice_date DATE NOT NULL,
    due_date DATE NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_invoice_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_invoice_subscription
        FOREIGN KEY (subscription_id) REFERENCES subscriptions(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_invoice_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,
    UNIQUE KEY uq_invoice_number (invoice_number),
    INDEX idx_invoices_tenant (tenant_id),
    INDEX idx_invoices_subscription (subscription_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: payments
-- One row per payment attempt against an invoice. No real payment
-- gateway exists in this project (same stub pattern as email_log for
-- SMTP), so payment_method/transaction_id are recorded as issued by
-- the internal billing flow rather than a third-party processor.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS payments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    invoice_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    payment_method VARCHAR(50) NOT NULL,
    transaction_id VARCHAR(100) NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    payment_status ENUM('success', 'failed', 'pending') NOT NULL DEFAULT 'success',
    payment_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_payment_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_payment_invoice
        FOREIGN KEY (invoice_id) REFERENCES invoices(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_payment_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,
    UNIQUE KEY uq_payment_transaction (transaction_id),
    INDEX idx_payments_tenant (tenant_id),
    INDEX idx_payments_invoice (invoice_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: proration_logs
-- Stores the calculation details behind every upgrade/downgrade,
-- per "Store calculation details in database" (proration system spec).
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS proration_logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    subscription_id INT UNSIGNED NOT NULL,
    old_plan_id INT UNSIGNED NOT NULL,
    new_plan_id INT UNSIGNED NOT NULL,
    change_type ENUM('upgrade', 'downgrade') NOT NULL,
    cycle_days INT UNSIGNED NOT NULL,
    remaining_days INT UNSIGNED NOT NULL,
    unused_credit DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    new_plan_charge DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    net_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    invoice_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_proration_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_proration_subscription
        FOREIGN KEY (subscription_id) REFERENCES subscriptions(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_proration_old_plan
        FOREIGN KEY (old_plan_id) REFERENCES plans(id),
    CONSTRAINT fk_proration_new_plan
        FOREIGN KEY (new_plan_id) REFERENCES plans(id),
    CONSTRAINT fk_proration_invoice
        FOREIGN KEY (invoice_id) REFERENCES invoices(id)
        ON DELETE SET NULL,
    INDEX idx_proration_tenant (tenant_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: notifications
-- Database notifications for the reminder system (7/3/1 day + expiry)
-- and grace/suspension events. Email delivery is stubbed the same way
-- email_log stubs the welcome email (no SMTP exists in this project).
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS notifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    type VARCHAR(50) NOT NULL,
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notification_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_notification_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,
    INDEX idx_notifications_tenant (tenant_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------
-- Table: subscription_reminders
-- Tracks which reminder milestones have already fired for a
-- subscription's current cycle, so ReminderService never double-sends.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS subscription_reminders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subscription_id INT UNSIGNED NOT NULL,
    reminder_type ENUM('7_day', '3_day', '1_day', 'expiry') NOT NULL,
    renewal_date DATE NOT NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reminder_subscription
        FOREIGN KEY (subscription_id) REFERENCES subscriptions(id)
        ON DELETE CASCADE,
    UNIQUE KEY uq_reminder_cycle (subscription_id, reminder_type, renewal_date)
) ENGINE=InnoDB;
