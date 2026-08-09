-- =========================================================
-- DevSpire CRM - Module 2 migration, synced against the live
-- devspire_crm.sql dump (phpMyAdmin export, MariaDB 10.4.32).
--
-- Differences from migrations/002_billing_management.sql that this
-- accounts for:
--   - plans has NO price column yet (002 assumed it needed adding -- still true)
--   - subscriptions.grace_until ALREADY EXISTS as DATETIME (not DATE) -- this
--     migration does not re-add it, and the app code is compatible with
--     either type since it only ever writes/reads 'Y-m-d'-formatted values.
--   - The seed subscription row (id=1) has invalid zero-dates
--     (renewal_date = '0000-00-00', grace_until = '0000-00-00 00:00:00')
--     left over from manual testing. This migration repairs that row so
--     GracePeriodService/BillingService don't choke on an unparseable date.
--
-- Every statement uses IF NOT EXISTS / IF EXISTS guards (supported by
-- MariaDB since 10.0.2) so this migration is safe to run more than once
-- and safe to run regardless of exactly which prior state a given
-- environment is in.
-- =========================================================

USE devspire_crm;

-- ---------------------------------------------------------
-- plans: add price (needed for the billing dashboard + proration).
-- ---------------------------------------------------------
ALTER TABLE plans
    ADD COLUMN IF NOT EXISTS price DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER plan_name;

UPDATE plans SET price = 10.00 WHERE plan_name = 'Basic' AND price = 0.00;
UPDATE plans SET price = 25.00 WHERE plan_name = 'Pro' AND price = 0.00;
UPDATE plans SET price = 60.00 WHERE plan_name = 'Enterprise' AND price = 0.00;

-- ---------------------------------------------------------
-- subscriptions: grace_until already exists in this dump (DATETIME).
-- This is a no-op here but keeps the migration portable to any
-- environment that doesn't have it yet.
-- ---------------------------------------------------------
ALTER TABLE subscriptions
    ADD COLUMN IF NOT EXISTS grace_until DATETIME NULL;

-- ---------------------------------------------------------
-- Data repair: the seed subscription (tenant_id=1) has invalid
-- zero-dates ('0000-00-00') from manual testing, which is not a valid
-- date PHP's DateTimeImmutable can parse. Reset it to a clean active
-- subscription with a fresh 30-day renewal cycle.
-- ---------------------------------------------------------
UPDATE subscriptions
SET status = 'active',
    renewal_date = DATE_ADD(CURDATE(), INTERVAL 30 DAY),
    grace_until = NULL
WHERE renewal_date = '0000-00-00' OR renewal_date IS NULL;

-- ---------------------------------------------------------
-- Table: invoices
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
    UNIQUE KEY uq_invoice_number (invoice_number),
    INDEX idx_invoices_tenant (tenant_id),
    INDEX idx_invoices_subscription (subscription_id),
    CONSTRAINT fk_invoice_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_invoice_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CONSTRAINT fk_invoice_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------
-- Table: payments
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
    UNIQUE KEY uq_payment_transaction (transaction_id),
    INDEX idx_payments_tenant (tenant_id),
    INDEX idx_payments_invoice (invoice_id),
    CONSTRAINT fk_payment_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_payment_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE,
    CONSTRAINT fk_payment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------
-- Table: proration_logs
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
    INDEX idx_proration_tenant (tenant_id),
    CONSTRAINT fk_proration_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_proration_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CONSTRAINT fk_proration_old_plan FOREIGN KEY (old_plan_id) REFERENCES plans(id),
    CONSTRAINT fk_proration_new_plan FOREIGN KEY (new_plan_id) REFERENCES plans(id),
    CONSTRAINT fk_proration_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------
-- Table: notifications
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
    INDEX idx_notifications_tenant (tenant_id),
    CONSTRAINT fk_notification_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_notification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------
-- Table: subscription_reminders
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS subscription_reminders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subscription_id INT UNSIGNED NOT NULL,
    reminder_type ENUM('7_day', '3_day', '1_day', 'expiry') NOT NULL,
    renewal_date DATE NOT NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_reminder_cycle (subscription_id, reminder_type, renewal_date),
    CONSTRAINT fk_reminder_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
