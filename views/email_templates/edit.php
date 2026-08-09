<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Email Template - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Edit Email Template</p>
        <?php $activeNav = 'email-templates'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Edit Email Template</h2>
            <a href="index.php?route=email-templates" class="btn-secondary">&larr; Back to Email Templates</a>
        </div>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <form id="emailTemplateForm" data-mode="edit" data-template-id="<?= (int) $template['id'] ?>" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-grid">
                <div class="form-group full-width">
                    <label for="template_name">Template Name *</label>
                    <input type="text" id="template_name" name="template_name" value="<?= htmlspecialchars((string) $template['template_name'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_template_name"></span>
                </div>

                <div class="form-group full-width">
                    <label for="email_subject">Subject *</label>
                    <input type="text" id="email_subject" name="email_subject" maxlength="200" value="<?= htmlspecialchars((string) $template['email_subject'], ENT_QUOTES, 'UTF-8') ?>">
                    <span class="field-error" id="err_email_subject"></span>
                </div>

                <div class="form-group full-width">
                    <label for="email_body">Body *</label>
                    <textarea id="email_body" name="email_body" class="form-textarea" rows="8"><?= htmlspecialchars((string) $template['email_body'], ENT_QUOTES, 'UTF-8') ?></textarea>
                    <span class="field-error" id="err_email_body"></span>
                    <small>Available placeholders: <code>{{contact_name}}</code>, <code>{{company_name}}</code>. Left blank when unavailable for a given send.</small>
                </div>

                <div class="form-group">
                    <label for="is_active">Status</label>
                    <select id="is_active" name="is_active">
                        <option value="1" <?= ((int) $template['is_active'] === 1) ? 'selected' : '' ?>>Active</option>
                        <option value="0" <?= ((int) $template['is_active'] === 0) ? 'selected' : '' ?>>Inactive</option>
                    </select>
                    <span class="field-error" id="err_is_active"></span>
                </div>
            </div>

            <div class="card-toolbar">
                <a href="index.php?route=email-templates" class="btn-secondary">Cancel</a>
                <button type="submit" class="btn-primary" id="emailTemplateSubmitBtn">Save Changes</button>
            </div>
        </form>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/email_templates.js"></script>
</body>
</html>
