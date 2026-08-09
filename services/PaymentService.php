<?php
/**
 * services/PaymentService.php
 *
 * Records payments against invoices and lists payment history.
 * No real payment gateway exists in this project — recordPayment()
 * is the same kind of stub as TenantService::logWelcomeEmail(), it
 * writes a system-issued transaction rather than calling out to a
 * processor, but every other layer (invoice, dashboard, history page)
 * works against the payments table exactly as it would with a real one.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Payment.php';

class PaymentService
{
    private Payment $paymentModel;

    public function __construct(PDO $db)
    {
        $this->paymentModel = new Payment($db);
    }

    public function recordPayment(int $tenantId, int $invoiceId, int $userId, float $amount, string $method = 'system-billing'): array
    {
        $transactionId = 'TXN-' . strtoupper(bin2hex(random_bytes(6)));

        $paymentId = $this->paymentModel->create(
            $tenantId,
            $invoiceId,
            $userId,
            $method,
            $transactionId,
            round($amount, 2),
            'success'
        );

        return [
            'id'             => $paymentId,
            'transaction_id' => $transactionId,
        ];
    }

    public function listByTenant(int $tenantId): array
    {
        return $this->paymentModel->findByTenantId($tenantId);
    }
}
