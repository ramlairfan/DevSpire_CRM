<?php
/**
 * views/tenant/branding.php
 *
 * Sprint 02, Module 2 (CRM-1.4) Part 2 — Workspace Branding settings
 * page. Reuses the project's existing layout (.page/.card/.form-group),
 * shared nav partial, CSRF pattern, and client-side validation/alert
 * conventions from views/tenant/create.php and views/billing/plans.php.
 *
 * Expects (set by TenantController::brandingSettings()):
 *   $branding  array{workspace_name, logo, support_email, reply_to_email}
 *   $csrfToken string
 */
$workspaceName = (string) ($branding['workspace_name'] ?? '');
$supportEmail  = (string) ($branding['support_email'] ?? '');
$replyToEmail  = (string) ($branding['reply_to_email'] ?? '');
$logo          = $branding['logo'] ?? null;
$pageTitle     = $workspaceName !== '' ? $workspaceName . ' - Branding' : 'Branding - DevSpire CRM';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Workspace Branding</p>
        <?php $activeNav = 'branding'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <h2>Workspace Branding</h2>
        <p class="subtitle">Manage how your workspace appears across the app.</p>

        <div id="formAlert" class="alert" hidden></div>

        <div class="branding-grid">
            <div>
                <form id="brandingForm" novalidate>
                    <!-- Preserves Part 1's existing reply_to_email field (out of this
                         part's UI scope) so its already-shipped required-field
                         validation keeps working; mirrored from Support Email by
                         JS below rather than exposed as its own control. -->
                    <input type="hidden" id="reply_to_email" name="reply_to_email" value="<?= htmlspecialchars($replyToEmail, ENT_QUOTES, 'UTF-8') ?>">

                    <div class="form-group">
                        <label for="logo_file">Company Logo</label>
                        <div class="logo-upload-row">
                            <div class="logo-preview-box" id="logoPreviewBox">
                                <?php if ($logo): ?>
                                    <img src="<?= htmlspecialchars($logo, ENT_QUOTES, 'UTF-8') ?>" alt="Current workspace logo" id="logoPreviewImg">
                                <?php else: ?>
                                    <img src="" alt="" id="logoPreviewImg" hidden>
                                    <span class="logo-placeholder-text" id="logoPlaceholderText">No logo uploaded</span>
                                <?php endif; ?>
                            </div>
                            <div class="logo-upload-actions">
                                <input type="file" id="logo_file" name="logo" accept=".png,.jpg,.jpeg,.svg,image/png,image/jpeg,image/svg+xml">
                                <button type="button" id="uploadLogoBtn" class="btn-secondary">Upload Logo</button>
                            </div>
                        </div>
                        <span class="field-error" id="err_logo"></span>
                    </div>

                    <hr class="divider">

                    <div class="form-group">
                        <label for="workspace_name">Workspace Name</label>
                        <input type="text" id="workspace_name" name="workspace_name" placeholder="e.g. Acme Support" value="<?= htmlspecialchars($workspaceName, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="field-error" id="err_workspace_name"></span>
                    </div>

                    <div class="form-group">
                        <label for="support_email">Support Email</label>
                        <input type="email" id="support_email" name="support_email" placeholder="support@company.com" value="<?= htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="field-error" id="err_support_email"></span>
                    </div>

                    <button type="submit" id="saveBrandingBtn" class="btn-primary">Save</button>
                </form>
            </div>

            <div class="preview-panel">
                <h3>Live Preview</h3>
                <div class="preview-card">
                    <div class="logo-preview-box">
                        <?php if ($logo): ?>
                            <img src="<?= htmlspecialchars($logo, ENT_QUOTES, 'UTF-8') ?>" alt="" id="previewLogoImg">
                        <?php else: ?>
                            <img src="" alt="" id="previewLogoImg" hidden>
                            <span class="logo-placeholder-text" id="previewPlaceholderText">No logo</span>
                        <?php endif; ?>
                    </div>
                    <div class="preview-workspace-name" id="previewWorkspaceName"><?= htmlspecialchars($workspaceName !== '' ? $workspaceName : 'Your Workspace Name', ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="preview-support-email" id="previewSupportEmail"><?= htmlspecialchars($supportEmail !== '' ? $supportEmail : 'support@yourcompany.com', ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            </div>
        </div>
    </main>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/branding.js"></script>
</body>
</html>
