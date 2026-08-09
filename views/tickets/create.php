<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>New Ticket - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>New Ticket</p>
        <?php $activeNav = 'tickets'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>New Ticket</h2>
            <a href="index.php?route=tickets" class="btn-secondary">&larr; Back to Tickets</a>
        </div>
        <p class="subtitle">Tickets created here go through the same categorization &amp; routing rules as tickets captured from inbound email.</p>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="ticketForm" data-mode="create" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label for="subject">Subject *</label>
                    <input type="text" id="subject" name="subject" placeholder="e.g. Can't log into my account">
                    <span class="field-error" id="err_subject"></span>
                </div>

                <div class="form-group">
                    <label for="requester_name">Requester Name</label>
                    <input type="text" id="requester_name" name="requester_name" placeholder="e.g. Sara Khan">
                    <span class="field-error" id="err_requester_name"></span>
                </div>

                <div class="form-group">
                    <label for="requester_email">Requester Email</label>
                    <input type="text" id="requester_email" name="requester_email" placeholder="e.g. sara@acme.com">
                    <span class="field-error" id="err_requester_email"></span>
                </div>

                <div class="form-group">
                    <label for="category_id">Category</label>
                    <select id="category_id" name="category_id">
                        <option value="">Auto (let routing rules decide)</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="priority">Priority</label>
                    <select id="priority" name="priority">
                        <option value="">Auto (let routing rules decide)</option>
                        <option value="low">Low</option>
                        <option value="medium">Medium</option>
                        <option value="high">High</option>
                        <option value="urgent">Urgent</option>
                    </select>
                </div>

                <div class="form-group full-width">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" class="form-textarea"></textarea>
                    <span class="field-error" id="err_description"></span>
                </div>
            </div>

            <div class="card-toolbar">
                <a href="index.php?route=tickets" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" id="ticketSubmitBtn">Create Ticket</button>
            </div>
        </form>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/tickets.js"></script>
</body>
</html>
