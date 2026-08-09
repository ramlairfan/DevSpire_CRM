<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Task - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Edit Task</p>
        <?php $activeNav = 'tasks'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Edit Task</h2>
            <a href="index.php?route=tasks" class="btn-secondary">&larr; Back to Tasks</a>
        </div>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="taskForm" data-mode="edit"
              data-task-id="<?= (int) $task['id'] ?>"
              data-linked-contact-id="<?= htmlspecialchars((string) ($task['contact_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
              data-linked-deal-id="<?= htmlspecialchars((string) ($task['deal_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
              data-linked-ticket-id="<?= htmlspecialchars((string) ($task['ticket_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
              novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label for="title">Task Title *</label>
                    <input type="text" id="title" name="title" value="<?= htmlspecialchars($task['title'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_title"></span>
                </div>

                <div class="form-group full-width">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" class="form-textarea"><?= htmlspecialchars((string) ($task['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                    <span class="field-error" id="err_description"></span>
                </div>

                <div class="form-group">
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="open" <?= $task['status'] === 'open' ? 'selected' : '' ?>>Open</option>
                        <option value="completed" <?= $task['status'] === 'completed' ? 'selected' : '' ?>>Completed</option>
                    </select>
                    <span class="field-error" id="err_status"></span>
                </div>

                <div class="form-group">
                    <label for="priority">Priority</label>
                    <select id="priority" name="priority">
                        <option value="low" <?= $task['priority'] === 'low' ? 'selected' : '' ?>>Low</option>
                        <option value="medium" <?= $task['priority'] === 'medium' ? 'selected' : '' ?>>Medium</option>
                        <option value="high" <?= $task['priority'] === 'high' ? 'selected' : '' ?>>High</option>
                    </select>
                    <span class="field-error" id="err_priority"></span>
                </div>

                <div class="form-group">
                    <label for="due_date">Due Date</label>
                    <input type="date" id="due_date" name="due_date" value="<?= htmlspecialchars((string) ($task['due_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <?php if (!empty($task['is_overdue'])): ?>
                        <span class="status-badge status-suspended" style="margin-top:6px;display:inline-block;">Overdue</span>
                    <?php endif; ?>
                    <span class="field-error" id="err_due_date"></span>
                </div>

                <div class="form-group">
                    <label for="reminder_at">Reminder (optional)</label>
                    <?php
                        // reminder_at is stored 'Y-m-d H:i:s'; <input type="datetime-local">
                        // needs 'Y-m-d\TH:i'.
                        $reminderValue = '';
                        if (!empty($task['reminder_at'])) {
                            $reminderDt = DateTime::createFromFormat('Y-m-d H:i:s', $task['reminder_at']);
                            if ($reminderDt) {
                                $reminderValue = $reminderDt->format('Y-m-d\TH:i');
                            }
                        }
                    ?>
                    <input type="datetime-local" id="reminder_at" name="reminder_at" value="<?= htmlspecialchars($reminderValue, ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_reminder_at"></span>
                </div>

                <div class="form-group">
                    <label for="assigned_to">Assigned To</label>
                    <select id="assigned_to" name="assigned_to" data-selected="<?= htmlspecialchars((string) ($task['assigned_to'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <option value="">Unassigned</option>
                    </select>
                    <span class="field-error" id="err_assigned_to"></span>
                </div>

                <div class="form-group">
                    <label for="link_type">Link To</label>
                    <select id="link_type" name="link_type">
                        <option value="">None</option>
                        <option value="contact" <?= !empty($task['contact_id']) ? 'selected' : '' ?>>Contact</option>
                        <option value="deal" <?= !empty($task['deal_id']) ? 'selected' : '' ?>>Deal</option>
                        <option value="ticket" <?= !empty($task['ticket_id']) ? 'selected' : '' ?>>Ticket</option>
                    </select>
                </div>

                <div class="form-group full-width" id="linkRecordGroup" style="<?= (empty($task['contact_id']) && empty($task['deal_id']) && empty($task['ticket_id'])) ? 'display:none;' : '' ?>">
                    <label for="link_record_id">Select Record</label>
                    <select id="link_record_id" name="link_record_id"></select>
                    <span class="field-error" id="err_link_record_id"></span>
                </div>
            </div>

            <div class="card-toolbar">
                <button type="button" class="btn-danger" id="deleteTaskBtn" data-id="<?= (int) $task['id'] ?>" data-name="<?= htmlspecialchars($task['title'], ENT_QUOTES, 'UTF-8') ?>">Delete Task</button>
                <div>
                    <a href="index.php?route=tasks" class="btn-secondary">Cancel</a>
                    <button type="submit" class="btn-primary" id="taskSubmitBtn">Save Changes</button>
                </div>
            </div>
        </form>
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
