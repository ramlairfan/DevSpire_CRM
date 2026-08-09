<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Invoices - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Invoice History</p>
        <?php $activeNav = 'invoices'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <h2>Invoices</h2>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Invoice #</th>
                    <th>Date</th>
                    <th>Due</th>
                    <th>Amount</th>
                    <th>Tax</th>
                    <th>Total</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($invoices)): ?>
                    <tr><td colspan="8" class="empty-state">No invoices yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($invoices as $invoice): ?>
                        <tr>
                            <td><?= htmlspecialchars($invoice['invoice_number'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars(date('d M Y', strtotime($invoice['invoice_date'])), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars(date('d M Y', strtotime($invoice['due_date'])), ENT_QUOTES, 'UTF-8') ?></td>
                            <td>$<?= number_format((float) $invoice['amount'], 2) ?></td>
                            <td>$<?= number_format((float) $invoice['tax'], 2) ?></td>
                            <td>$<?= number_format((float) $invoice['total_amount'], 2) ?></td>
                            <td><span class="status-badge status-<?= htmlspecialchars($invoice['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($invoice['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td class="text-right">
                                <a class="btn-link" href="routes/billing.php?action=invoice-download&id=<?= (int) $invoice['id'] ?>">Download PDF</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </main>
</div>

<script src="assets/js/app.js"></script>
</body>
</html>
