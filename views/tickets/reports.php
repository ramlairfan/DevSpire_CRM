<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>SLA Reports - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>SLA Compliance Reports</p>
        <?php $activeNav = 'tickets'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="list-toolbar">
            <div class="search-bar">
                <select id="reportPeriodFilter">
                    <option value="today">Today</option>
                    <option value="this_week">This Week</option>
                    <option value="this_month" selected>This Month</option>
                    <option value="custom">Custom Range</option>
                </select>
                <input type="date" id="reportFromDate" style="display:none;">
                <input type="date" id="reportToDate" style="display:none;">
            </div>
            <div class="action-links">
                <a href="index.php?route=tickets" class="btn-secondary">&larr; Back to Tickets</a>
                <a href="#" id="reportExportBtn" class="btn-primary">Export CSV</a>
            </div>
        </div>

        <div class="report-summary-grid" id="reportSummaryGrid">
            <div class="detail-card"><h3>Total Tickets</h3><p class="report-stat" id="statTotalTickets">&hellip;</p></div>
            <div class="detail-card"><h3>SLA Compliance</h3><p class="report-stat" id="statCompliance">&hellip;</p></div>
            <div class="detail-card"><h3>SLA Breached</h3><p class="report-stat" id="statBreach">&hellip;</p></div>
            <div class="detail-card"><h3>Avg. First Response</h3><p class="report-stat" id="statAvgResponse">&hellip;</p></div>
            <div class="detail-card"><h3>Avg. Resolution</h3><p class="report-stat" id="statAvgResolution">&hellip;</p></div>
        </div>

        <h2>SLA Compliance Breakdown</h2>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Total Tickets</th>
                    <th>Evaluated (has SLA)</th>
                    <th>Within SLA</th>
                    <th>Outside SLA</th>
                    <th>Compliance %</th>
                    <th>Breach %</th>
                </tr>
            </thead>
            <tbody id="complianceTableBody">
                <tr><td colspan="6" class="empty-state">Loading&hellip;</td></tr>
            </tbody>
        </table>

        <hr class="divider">

        <h2>Agent Performance</h2>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Agent</th>
                    <th>Assigned</th>
                    <th>Resolved</th>
                    <th>SLA Met</th>
                    <th>SLA Breached</th>
                    <th>Avg. First Response</th>
                    <th>Avg. Resolution</th>
                </tr>
            </thead>
            <tbody id="agentPerformanceTableBody">
                <tr><td colspan="7" class="empty-state">Loading&hellip;</td></tr>
            </tbody>
        </table>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/tickets.js"></script>
</body>
</html>
