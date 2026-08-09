<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>SLA Dashboard - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>SLA Dashboard &amp; Monitoring</p>
        <?php $activeNav = 'tickets'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="list-toolbar">
            <div class="search-bar">
                <select id="dashAgentFilter">
                    <option value="">All agents</option>
                </select>
                <select id="dashPriorityFilter">
                    <option value="">All priorities</option>
                    <option value="urgent">Urgent</option>
                    <option value="high">High</option>
                    <option value="medium">Medium</option>
                    <option value="low">Low</option>
                </select>
                <select id="dashCategoryFilter">
                    <option value="">All categories</option>
                </select>
                <input type="date" id="dashFromDate" title="From date">
                <input type="date" id="dashToDate" title="To date">
            </div>
            <div class="action-links">
                <a href="index.php?route=tickets" class="btn-secondary">&larr; Back to Tickets</a>
                <a href="index.php?route=tickets/reports" class="btn-secondary">SLA Reports</a>
                <a href="#" id="dashRefreshBtn" class="btn-primary">Refresh</a>
            </div>
        </div>
        <p class="subtitle" id="dashLastUpdated"></p>

        <div class="report-summary-grid" id="dashSummaryGrid">
            <div class="detail-card"><h3>Total Open Tickets</h3><p class="report-stat" id="statOpenTickets">&hellip;</p></div>
            <div class="detail-card"><h3>Active SLA Policies</h3><p class="report-stat" id="statActivePolicies">&hellip;</p></div>
            <div class="detail-card"><h3>Healthy</h3><p class="report-stat" id="statHealthy">&hellip;</p></div>
            <div class="detail-card"><h3>Warning</h3><p class="report-stat" id="statWarning">&hellip;</p></div>
            <div class="detail-card"><h3>Breached</h3><p class="report-stat" id="statBreached">&hellip;</p></div>
            <div class="detail-card"><h3>Today's SLA Compliance</h3><p class="report-stat" id="statTodayCompliance">&hellip;</p></div>
            <div class="detail-card"><h3>Avg. First Response</h3><p class="report-stat" id="statAvgResponse">&hellip;</p></div>
            <div class="detail-card"><h3>Avg. Resolution</h3><p class="report-stat" id="statAvgResolution">&hellip;</p></div>
        </div>

        <h2>Near-Breach Monitoring</h2>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Ticket #</th>
                    <th>Subject</th>
                    <th>Priority</th>
                    <th>Assigned Agent</th>
                    <th>Remaining Response Time</th>
                    <th>Remaining Resolution Time</th>
                    <th>Current SLA Status</th>
                </tr>
            </thead>
            <tbody id="nearBreachTableBody">
                <tr><td colspan="7" class="empty-state">Loading&hellip;</td></tr>
            </tbody>
        </table>

        <hr class="divider">

        <h2>Breached Tickets</h2>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Ticket #</th>
                    <th>Subject</th>
                    <th>Response Breached</th>
                    <th>Resolution Breached</th>
                    <th>Assigned Agent</th>
                    <th>Priority</th>
                    <th>Time Since Breach</th>
                </tr>
            </thead>
            <tbody id="breachedTableBody">
                <tr><td colspan="7" class="empty-state">Loading&hellip;</td></tr>
            </tbody>
        </table>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/tickets.js"></script>
</body>
</html>
