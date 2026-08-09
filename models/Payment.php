<?php
/**
 * models/Payment.php
 *
 * Data access for the payments table. Tenant-scoped the same way as
 * Invoice — no query here ever reads across tenant_id boundaries.
 */

declare(strict_types=1);

class Payment
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function create(
        int $tenantId,
        int $invoiceId,
        int $userId,
        string $paymentMethod,
        string $transactionId,
        float $amount,
        string $paymentStatus
    ): int {
        $stmt = $this->db->prepare(
            'INSERT INTO payments
                (tenant_id, invoice_id, user_id, payment_method, transaction_id, amount, payment_status)
             VALUES
                (:tenant_id, :invoice_id, :user_id, :payment_method, :transaction_id, :amount, :payment_status)'
        );
        $stmt->execute([
            'tenant_id'      => $tenantId,
            'invoice_id'     => $invoiceId,
            'user_id'        => $userId,
            'payment_method' => $paymentMethod,
            'transaction_id' => $transactionId,
            'amount'         => $amount,
            'payment_status' => $paymentStatus,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Payment history joined with the invoice number, for the payment history page. */
    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT p.*, i.invoice_number
             FROM payments p
             INNER JOIN invoices i ON i.id = p.invoice_id
             WHERE p.tenant_id = :tenant_id
             ORDER BY p.payment_date DESC, p.id DESC'
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }
}
