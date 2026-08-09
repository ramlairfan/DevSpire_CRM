<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Tickets - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Tickets</p>
        <?php $activeNav = 'tickets'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="list-toolbar">
            <div class="search-bar">
                <input type="text" id="ticketSearchInput" placeholder="Search by subject, requester name, or email">
                <select id="ticketStatusFilter">
                    <option value="">All statuses</option>
                    <option value="open">Open</option>
                    <option value="pending">Pending</option>
                    <option value="resolved">Resolved</option>
                    <option value="closed">Closed</option>
                </select>
                <select id="ticketPriorityFilter">
                    <option value="">All priorities</option>
                    <option value="urgent">Urgent</option>
                    <option value="high">High</option>
                    <option value="medium">Medium</option>
                    <option value="low">Low</option>
                </select>
            </div>
            <div class="action-links">
                <a href="index.php?route=tickets/routing" class="btn-secondary">Categorization &amp; Routing</a>
                <a href="index.php?route=tickets/sla-dashboard" class="btn-secondary">SLA Dashboard</a>
                <a href="index.php?route=tickets/reports" class="btn-secondary">SLA Reports</a>
                <a href="index.php?route=tickets/create" class="btn-primary">+ New Ticket</a>
            </div>
        </div>

        <p class="subtitle" id="ticketStatusCounts"></p>

        <table class="data-table">
            <thead>
                <tr>
                    <th>Subject</th>
                    <th>Requester</th>
                    <th>Category</th>
                    <th>Priority</th>
                    <th>Status</th>
                    <th>Assigned To</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="ticketsTableBody">
                <tr><td colspan="7" class="empty-state">Loading tickets&hellip;</td></tr>
            </tbody>
        </table>

        <div class="pagination-bar">
            <span id="ticketsPaginationSummary"></span>
            <div class="pagination-controls" id="ticketsPaginationControls"></div>
        </div>
    </main>
</div>

<div id="deleteConfirmModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3 id="deleteModalTitle">Confirm Delete</h3>
        <div id="deleteModalBody"><p>Are you sure you want to delete this ticket? This action cannot be undone.</p></div>
        <div class="modal-actions">
            <button class="btn-secondary" id="deleteModalCancelBtn" type="button">Cancel</button>
            <button class="btn-danger" id="deleteModalConfirmBtn" type="button">Delete</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/tickets.js"></script>
</body>
</html>
