<?php
/**
 * services/InvoicePdfService.php
 *
 * Lays out a single invoice as a PDF using core/SimplePdf.php. Kept
 * separate from InvoiceService so PDF presentation logic never mixes
 * with invoice data access / persistence.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/SimplePdf.php';

class InvoicePdfService
{
    /**
     * @param array $invoice  Row from invoices
     * @param array $tenant   Row from tenants
     * @param array $plan     Row from plans (the plan this invoice was billed for)
     * @param array $user     Row from users (billed-to contact)
     */
    public function render(array $invoice, array $tenant, array $plan, array $user): string
    {
        $pdf = new SimplePdf();

        // Header band
        $pdf->filledRect(0, 780, 595, 62, 0.94);
        $pdf->text(50, 815, 'DevSpire CRM', 20, true);
        $pdf->text(50, 798, '123 Market Street, Suite 400, San Francisco, CA', 9);
        $pdf->text(50, 786, 'billing@devspirecrm.com', 9);

        $pdf->text(400, 815, 'INVOICE', 16, true);
        $pdf->text(400, 798, $invoice['invoice_number'], 10, true);

        // Customer / invoice meta
        $pdf->text(50, 745, 'Billed To', 11, true);
        $pdf->text(50, 730, $tenant['organization_name'], 10);
        $pdf->text(50, 716, $user['name'] . ' <' . $user['email'] . '>', 10);

        $pdf->text(400, 745, 'Invoice Date', 10, true);
        $pdf->text(400, 731, date('d F Y', strtotime($invoice['invoice_date'])), 10);
        $pdf->text(400, 715, 'Due Date', 10, true);
        $pdf->text(400, 701, date('d F Y', strtotime($invoice['due_date'])), 10);
        $pdf->text(400, 685, 'Status', 10, true);
        $pdf->text(400, 671, strtoupper($invoice['status']), 10);

        $pdf->line(50, 655, 545, 655);

        // Line item table header
        $pdf->text(50, 635, 'Description', 10, true);
        $pdf->text(400, 635, 'Amount', 10, true);
        $pdf->line(50, 625, 545, 625);

        // Line item
        $pdf->text(50, 605, $plan['plan_name'] . ' Plan Subscription', 10);
        $pdf->text(400, 605, '$' . number_format((float) $invoice['amount'], 2), 10);
        $pdf->line(50, 590, 545, 590);

        // Totals
        $pdf->text(350, 565, 'Subtotal', 10);
        $pdf->text(480, 565, '$' . number_format((float) $invoice['amount'], 2), 10);

        $pdf->text(350, 548, 'Tax', 10);
        $pdf->text(480, 548, '$' . number_format((float) $invoice['tax'], 2), 10);

        $pdf->line(350, 536, 545, 536);

        $pdf->text(350, 516, 'Total Due', 12, true);
        $pdf->text(480, 516, '$' . number_format((float) $invoice['total_amount'], 2), 12, true);

        $pdf->line(50, 480, 545, 480);
        $pdf->text(50, 460, 'Thank you for your business.', 9);
        $pdf->text(50, 446, 'This is a system-generated invoice from DevSpire CRM billing.', 9);

        return $pdf->output();
    }
}
