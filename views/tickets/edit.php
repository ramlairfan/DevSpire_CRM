<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Ticket - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Edit Ticket</p>
        <?php $activeNav = 'tickets'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Edit Ticket</h2>
            <a href="index.php?route=tickets/view&id=<?= (int) $ticket['id'] ?>" class="btn-secondary">&larr; Back to Ticket</a>
        </div>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="ticketForm" data-mode="edit" data-ticket-id="<?= (int) $ticket['id'] ?>" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label for="subject">Subject *</label>
                    <input type="text" id="subject" name="subject" value="<?= htmlspecialchars($ticket['subject'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_subject"></span>
                </div>

                <div class="form-group">
                    <label for="requester_name">Requester Name</label>
                    <input type="text" id="requester_name" name="requester_name" value="<?= htmlspecialchars((string) ($ticket['requester_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_requester_name"></span>
                </div>

                <div class="form-group">
                    <label for="requester_email">Requester Email</label>
                    <input type="text" id="requester_email" name="requester_email" value="<?= htmlspecialchars((string) ($ticket['requester_email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_requester_email"></span>
                </div>

                <div class="form-group">
                    <label for="category_id">Category</label>
                    <select id="category_id" name="category_id" data-selected="<?= htmlspecialchars((string) ($ticket['category_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <option value="">Uncategorized</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="priority">Priority</label>
                    <select id="priority" name="priority">
                        <?php foreach (['low', 'medium', 'high', 'urgent'] as $p): ?>
                            <option value="<?= $p ?>" <?= $ticket['priority'] === $p ? 'selected' : '' ?>><?= ucfirst($p) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <?php foreach (['open', 'pending', 'resolved', 'closed'] as $s): ?>
                            <option value="<?= $s ?>" <?= $ticket['status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="assigned_to">Assigned To</label>
                    <select id="assigned_to" name="assigned_to" data-selected="<?= htmlspecialchars((string) ($ticket['assigned_to'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <option value="">Unassigned</option>
                    </select>
                </div>

                <div class="form-group full-width">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" class="form-textarea"><?= htmlspecialchars((string) ($ticket['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                    <span class="field-error" id="err_description"></span>
                </div>
            </div>

            <div class="card-toolbar">
                <a href="index.php?route=tickets/view&id=<?= (int) $ticket['id'] ?>" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" id="ticketSubmitBtn">Save Changes</button>
            </div>
        </form>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/tickets.js"></script>
</body>
</html>
