<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Payment History - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Payment History</p>
        <?php $activeNav = 'payments'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <h2>Payments</h2>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Invoice</th>
                    <th>Method</th>
                    <th>Transaction ID</th>
                    <th>Amount</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($payments)): ?>
                    <tr><td colspan="6" class="empty-state">No payments yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($payments as $payment): ?>
                        <tr>
                            <td><?= htmlspecialchars(date('d M Y H:i', strtotime($payment['payment_date'])), ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <a class="btn-link" href="routes/billing.php?action=invoice-download&id=<?= (int) $payment['invoice_id'] ?>">
                                    <?= htmlspecialchars($payment['invoice_number'], ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            </td>
                            <td><?= htmlspecialchars($payment['payment_method'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($payment['transaction_id'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td>$<?= number_format((float) $payment['amount'], 2) ?></td>
                            <td><span class="status-badge status-<?= htmlspecialchars($payment['payment_status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($payment['payment_status'], ENT_QUOTES, 'UTF-8') ?></span></td>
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
