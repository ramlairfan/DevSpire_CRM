<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Team Tasks - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Team Tasks</p>
        <?php $activeNav = 'tasks-team'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="card-toolbar">
            <h2>Team Tasks</h2>
            <a href="index.php?route=tasks" class="btn-secondary">&larr; My Tasks</a>
        </div>

        <ul class="summary-list" id="teamTaskSummary">
            <li><strong>Total:</strong> <span id="teamSummaryTotal">&mdash;</span></li>
            <li><strong>Open:</strong> <span id="teamSummaryOpen">&mdash;</span></li>
            <li><strong>Completed:</strong> <span id="teamSummaryCompleted">&mdash;</span></li>
            <li><strong>Overdue:</strong> <span id="teamSummaryOverdue">&mdash;</span></li>
        </ul>

        <div class="list-toolbar">
            <div class="search-bar">
                <input type="text" id="teamTaskSearchInput" placeholder="Search by title or description">
                <select id="teamTaskAgentFilter">
                    <option value="">All agents</option>
                </select>
                <select id="teamTaskStatusFilter">
                    <option value="">All statuses</option>
                    <option value="open">Open</option>
                    <option value="completed">Completed</option>
                </select>
                <select id="teamTaskPriorityFilter">
                    <option value="">All priorities</option>
                    <option value="low">Low</option>
                    <option value="medium">Medium</option>
                    <option value="high">High</option>
                </select>
                <select id="teamTaskDueFilter">
                    <option value="">All due dates</option>
                    <option value="overdue">Overdue</option>
                    <option value="today">Due today</option>
                    <option value="upcoming">Upcoming</option>
                </select>
            </div>
        </div>

        <table class="data-table">
            <thead>
                <tr>
                    <th>Title</th>
                    <th>Status</th>
                    <th>Priority</th>
                    <th>Due Date</th>
                    <th>Reminder</th>
                    <th>Assigned To</th>
                    <th>Linked To</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="teamTasksTableBody">
                <tr><td colspan="9" class="empty-state">Loading tasks&hellip;</td></tr>
            </tbody>
        </table>

        <div class="pagination-bar">
            <span id="teamTasksPaginationSummary"></span>
            <div class="pagination-controls" id="teamTasksPaginationControls"></div>
        </div>
    </main>
</div>

<div id="deleteConfirmModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3 id="deleteModalTitle">Confirm Delete</h3>
        <div id="deleteModalBody"><p>Are you sure you want to delete this task? This action cannot be undone.</p></div>
        <div class="modal-actions">
            <button class="btn-secondary" id="deleteModalCancelBtn" type="button">Cancel</button>
            <button class="btn-danger" id="deleteModalConfirmBtn" type="button">Delete</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/tasks.js"></script>
</body>
</html>
