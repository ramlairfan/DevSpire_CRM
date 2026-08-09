<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars(trim($contact['first_name'] . ' ' . $contact['last_name']), ENT_QUOTES, 'UTF-8') ?> - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Contact Details</p>
        <?php $activeNav = 'contacts'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="card-toolbar">
            <h2><?= htmlspecialchars(trim($contact['first_name'] . ' ' . $contact['last_name']), ENT_QUOTES, 'UTF-8') ?>
                <span class="status-badge status-<?= htmlspecialchars($contact['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($contact['status'], ENT_QUOTES, 'UTF-8') ?></span>
            </h2>
            <div class="action-links">
                <a href="index.php?route=contacts" class="btn-secondary">&larr; Back to Contacts</a>
                <button type="button" class="btn-primary"
                    id="sendEmailBtn"
                    data-contact-id="<?= (int) $contact['id'] ?>"
                    data-default-receiver="<?= htmlspecialchars($contact['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                >Send Email</button>
                <button type="button" class="btn-primary"
                    id="logActivityBtn"
                    data-contact-id="<?= (int) $contact['id'] ?>"
                >Log Activity</button>
                <a href="index.php?route=contacts/edit&id=<?= (int) $contact['id'] ?>" class="btn-primary">Edit</a>
                <button type="button" class="btn-danger"
                    id="deleteContactBtn"
                    data-type="contact"
                    data-id="<?= (int) $contact['id'] ?>"
                    data-name="<?= htmlspecialchars(trim($contact['first_name'] . ' ' . $contact['last_name']), ENT_QUOTES, 'UTF-8') ?>"
                    data-redirect="index.php?route=contacts"
                >Delete</button>
            </div>
        </div>

        <div class="detail-grid">
            <div class="detail-card">
                <h3>Personal Information</h3>
                <div class="detail-row"><span class="label">Job Title</span><span class="value"><?= htmlspecialchars($contact['job_title'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Email</span><span class="value"><?= htmlspecialchars($contact['email'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Phone</span><span class="value"><?= htmlspecialchars($contact['phone'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Mobile</span><span class="value"><?= htmlspecialchars($contact['mobile'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php if (!empty($contact['notes'])): ?>
                <div class="detail-row"><span class="label">Notes</span><span class="value"><?= nl2br(htmlspecialchars($contact['notes'], ENT_QUOTES, 'UTF-8')) ?></span></div>
                <?php endif; ?>
            </div>

            <div class="detail-card">
                <h3>Linked Company</h3>
                <?php if ($contact['account']): ?>
                    <div class="detail-row"><span class="label">Company</span><span class="value"><a href="index.php?route=accounts/view&id=<?= (int) $contact['account']['id'] ?>"><?= htmlspecialchars($contact['account']['company_name'], ENT_QUOTES, 'UTF-8') ?></a></span></div>
                    <div class="detail-row"><span class="label">Industry</span><span class="value"><?= htmlspecialchars($contact['account']['industry'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                    <div class="detail-row"><span class="label">Company Phone</span><span class="value"><?= htmlspecialchars($contact['account']['phone'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php else: ?>
                    <p class="empty-state">This contact is not linked to a company yet.</p>
                <?php endif; ?>

                <hr class="divider">

                <h3>Record Info</h3>
                <div class="detail-row"><span class="label">Created By</span><span class="value"><?= htmlspecialchars($createdBy['name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Created Date</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($contact['created_at'])), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Updated By</span><span class="value"><?= htmlspecialchars($updatedBy['name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Updated Date</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($contact['updated_at'])), ENT_QUOTES, 'UTF-8') ?></span></div>
            </div>
        </div>

        <hr class="divider">

        <div class="detail-card" id="contactTagsSection" data-contact-id="<?= (int) $contact['id'] ?>">
            <div class="card-toolbar">
                <h3>Tags</h3>
                <button type="button" class="btn-secondary" id="manageTagsBtn">Manage Tags</button>
            </div>
            <div id="contactTagAlert" class="alert" style="display:none;"></div>
            <div class="tag-chip-list" id="contactTagList">
                <span class="empty-state">Loading tags&hellip;</span>
            </div>
        </div>

        <hr class="divider">

        <h2>Activity Timeline</h2>
        <div id="contactActivityTimeline" data-contact-id="<?= (int) $contact['id'] ?>">
            <ul class="timeline" id="contactTimelineList">
                <li class="empty-state">Loading activity&hellip;</li>
            </ul>
        </div>

        <div class="placeholder-section">
            <h2>Coming Soon</h2>
            <p class="subtitle">These panels are reserved for future CRM modules and are not yet functional.</p>
            <div class="placeholder-grid">
                <div class="placeholder-card">
                    <h4>Tasks</h4>
                    Follow-ups and to-dos assigned against this contact will appear here in a future module.
                </div>
                <div class="placeholder-card">
                    <h4>Notes</h4>
                    A running log of freeform notes for this contact will appear here in a future module.
                </div>
                <div class="placeholder-card">
                    <h4>Opportunities</h4>
                    Open and closed deals involving this contact will appear here in a future module.
                </div>
                <div class="placeholder-card">
                    <h4>Tickets</h4>
                    Helpdesk tickets raised by this contact will appear here in a future module.
                </div>
            </div>
        </div>
    </main>
</div>

<?php require __DIR__ . '/../partials/delete_modal.php'; ?>
<?php require __DIR__ . '/../partials/send_email_modal.php'; ?>
<?php require __DIR__ . '/../partials/log_activity_modal.php'; ?>
<?php require __DIR__ . '/../partials/manage_tags_modal.php'; ?>

<script src="assets/js/app.js"></script>
<script src="assets/js/crm.js"></script>
</body>
</html>
