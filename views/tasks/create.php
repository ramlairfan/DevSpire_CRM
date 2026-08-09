<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>New Task - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>New Task</p>
        <?php $activeNav = 'tasks'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>New Task</h2>
            <a href="index.php?route=tasks" class="btn-secondary">&larr; Back to Tasks</a>
        </div>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="taskForm" data-mode="create" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label for="title">Task Title *</label>
                    <input type="text" id="title" name="title" placeholder="e.g. Follow up on proposal">
                    <span class="field-error" id="err_title"></span>
                </div>

                <div class="form-group full-width">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" class="form-textarea"></textarea>
                    <span class="field-error" id="err_description"></span>
                </div>

                <div class="form-group">
                    <label for="priority">Priority</label>
                    <select id="priority" name="priority">
                        <option value="low">Low</option>
                        <option value="medium" selected>Medium</option>
                        <option value="high">High</option>
                    </select>
                    <span class="field-error" id="err_priority"></span>
                </div>

                <div class="form-group">
                    <label for="due_date">Due Date</label>
                    <input type="date" id="due_date" name="due_date">
                    <span class="field-error" id="err_due_date"></span>
                </div>

                <div class="form-group">
                    <label for="reminder_at">Reminder (optional)</label>
                    <input type="datetime-local" id="reminder_at" name="reminder_at">
                    <span class="field-error" id="err_reminder_at"></span>
                </div>

                <div class="form-group">
                    <label for="assigned_to">Assigned To</label>
                    <select id="assigned_to" name="assigned_to">
                        <option value="">Unassigned</option>
                    </select>
                    <span class="field-error" id="err_assigned_to"></span>
                </div>

                <div class="form-group">
                    <label for="link_type">Link To</label>
                    <select id="link_type" name="link_type">
                        <option value="">None</option>
                        <option value="contact">Contact</option>
                        <option value="deal">Deal</option>
                        <option value="ticket">Ticket</option>
                    </select>
                </div>

                <div class="form-group full-width" id="linkRecordGroup" style="display:none;">
                    <label for="link_record_id">Select Record</label>
                    <select id="link_record_id" name="link_record_id"></select>
                    <span class="field-error" id="err_link_record_id"></span>
                </div>
            </div>

            <div class="card-toolbar">
                <a href="index.php?route=tasks" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" id="taskSubmitBtn">Create Task</button>
            </div>
        </form>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/tasks.js"></script>
</body>
</html>
