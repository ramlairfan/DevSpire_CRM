<?php
/**
 * services/InvoiceService.php
 *
 * Generates and retrieves invoices. Every lookup takes tenant_id
 * explicitly and is passed straight through to Invoice's tenant-scoped
 * queries — mirrors how SubscriptionService/TenantService are used
 * from controllers (never trusts a client-supplied tenant_id).
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Invoice.php';

class InvoiceService
{
    private const TAX_RATE = 0.05; // 5% flat tax, applied uniformly to every invoice

    private Invoice $invoiceModel;

    public function __construct(PDO $db)
    {
        $this->invoiceModel = new Invoice($db);
    }

    /** Generates an invoice for a billable amount (e.g. the net proration charge on an upgrade). */
    public function generateInvoice(int $tenantId, int $subscriptionId, int $userId, float $amount): array
    {
        $amount = max(0.0, round($amount, 2));
        $tax = round($amount * self::TAX_RATE, 2);
        $totalAmount = round($amount + $tax, 2);

        $invoiceDate = date('Y-m-d');
        $dueDate = date('Y-m-d', strtotime('+7 days'));

        // Zero-amount invoices (e.g. a credit fully covers the new plan) are
        // recorded as paid immediately — there is nothing left to collect.
        $status = $totalAmount > 0 ? 'unpaid' : 'paid';

        $invoiceId = $this->invoiceModel->create(
            $tenantId,
            $subscriptionId,
            $userId,
            $amount,
            $tax,
            $totalAmount,
            $status,
            $invoiceDate,
            $dueDate
        );

        return $this->invoiceModel->findByIdForTenant($invoiceId, $tenantId) ?? [];
    }

    public function markPaid(int $invoiceId): void
    {
        $this->invoiceModel->markPaid($invoiceId);
    }

    public function findByIdForTenant(int $invoiceId, int $tenantId): ?array
    {
        return $this->invoiceModel->findByIdForTenant($invoiceId, $tenantId);
    }

    public function listByTenant(int $tenantId): array
    {
        return $this->invoiceModel->findByTenantId($tenantId);
    }
}
