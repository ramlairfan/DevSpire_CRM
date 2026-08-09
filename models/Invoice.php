<?php
/**
 * models/Invoice.php
 *
 * Data access for the invoices table. Every read is scoped by
 * tenant_id (mirrors User::findByTenantId / AuditLog::findByTenantId)
 * so one tenant can never load another tenant's billing records.
 */

declare(strict_types=1);

class Invoice
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function create(
        int $tenantId,
        int $subscriptionId,
        int $userId,
        float $amount,
        float $tax,
        float $totalAmount,
        string $status,
        string $invoiceDate,
        string $dueDate
    ): int {
        // Insert with a temporary placeholder, then stamp the human-readable
        // invoice number using the generated id (INV-<year>-<id>) so numbers
        // are guaranteed unique without a separate counter table.
        $stmt = $this->db->prepare(
            'INSERT INTO invoices
                (tenant_id, subscription_id, user_id, invoice_number, amount, tax, total_amount, status, invoice_date, due_date)
             VALUES
                (:tenant_id, :subscription_id, :user_id, :invoice_number, :amount, :tax, :total_amount, :status, :invoice_date, :due_date)'
        );
        $placeholder = 'PENDING-' . bin2hex(random_bytes(8));
        $stmt->execute([
            'tenant_id'       => $tenantId,
            'subscription_id' => $subscriptionId,
            'user_id'         => $userId,
            'invoice_number'  => $placeholder,
            'amount'          => $amount,
            'tax'             => $tax,
            'total_amount'    => $totalAmount,
            'status'          => $status,
            'invoice_date'    => $invoiceDate,
            'due_date'        => $dueDate,
        ]);

        $invoiceId = (int) $this->db->lastInsertId();

        $invoiceNumber = sprintf('INV-%s-%05d', date('Y', strtotime($invoiceDate)), $invoiceId);
        $update = $this->db->prepare('UPDATE invoices SET invoice_number = :number WHERE id = :id');
        $update->execute(['number' => $invoiceNumber, 'id' => $invoiceId]);

        return $invoiceId;
    }

    public function findByIdForTenant(int $invoiceId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM invoices WHERE id = :id AND tenant_id = :tenant_id LIMIT 1');
        $stmt->execute(['id' => $invoiceId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByTenantId(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM invoices WHERE tenant_id = :tenant_id ORDER BY invoice_date DESC, id DESC');
        $stmt->execute(['tenant_id' => $tenantId]);
        return $stmt->fetchAll();
    }

    public function markPaid(int $invoiceId): void
    {
        $stmt = $this->db->prepare("UPDATE invoices SET status = 'paid' WHERE id = :id");
        $stmt->execute(['id' => $invoiceId]);
    }
}
