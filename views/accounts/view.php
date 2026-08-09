<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($account['company_name'], ENT_QUOTES, 'UTF-8') ?> - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Account Details</p>
        <?php $activeNav = 'accounts'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="card-toolbar">
            <h2><?= htmlspecialchars($account['company_name'], ENT_QUOTES, 'UTF-8') ?>
                <span class="status-badge status-<?= htmlspecialchars($account['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($account['status'], ENT_QUOTES, 'UTF-8') ?></span>
                <span class="status-badge" style="background:var(--color-bg); color:var(--color-muted);"><?= (int) $stats['contacts_count'] ?> contact<?= $stats['contacts_count'] === 1 ? '' : 's' ?></span>
            </h2>
            <div class="action-links">
                <a href="index.php?route=accounts" class="btn-secondary">&larr; Back to Accounts</a>
                <a href="index.php?route=accounts/edit&id=<?= (int) $account['id'] ?>" class="btn-primary">Edit</a>
                <button type="button" class="btn-danger"
                    id="deleteAccountBtn"
                    data-type="account"
                    data-id="<?= (int) $account['id'] ?>"
                    data-name="<?= htmlspecialchars($account['company_name'], ENT_QUOTES, 'UTF-8') ?>"
                    data-redirect="index.php?route=accounts"
                >Delete</button>
            </div>
        </div>

        <div class="detail-grid">
            <div class="detail-card">
                <h3>Company Information</h3>
                <div class="detail-row"><span class="label">Industry</span><span class="value"><?= htmlspecialchars($account['industry'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Phone</span><span class="value"><?= htmlspecialchars($account['phone'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Email</span><span class="value"><?= htmlspecialchars($account['email'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Website</span><span class="value"><?= htmlspecialchars($account['website'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Billing Address</span><span class="value"><?= htmlspecialchars($account['billing_address'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Shipping Address</span><span class="value"><?= htmlspecialchars($account['shipping_address'] ?? '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php
                    $cityState = trim(trim(($account['city'] ?? '') . ', ' . ($account['state'] ?? '')), ', ');
                    $countryPostal = trim(($account['country'] ?? '') . ' ' . ($account['postal_code'] ?? ''));
                ?>
                <div class="detail-row"><span class="label">City / State</span><span class="value"><?= htmlspecialchars($cityState !== '' ? $cityState : '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Country / Postal Code</span><span class="value"><?= htmlspecialchars($countryPostal !== '' ? $countryPostal : '—', ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php if (!empty($account['notes'])): ?>
                <div class="detail-row"><span class="label">Notes</span><span class="value"><?= nl2br(htmlspecialchars($account['notes'], ENT_QUOTES, 'UTF-8')) ?></span></div>
                <?php endif; ?>
            </div>

            <div class="detail-card">
                <h3>Record Info</h3>
                <div class="detail-row"><span class="label">Created By</span><span class="value"><?= htmlspecialchars($createdBy['name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Created Date</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($account['created_at'])), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Updated By</span><span class="value"><?= htmlspecialchars($updatedBy['name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Updated Date</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($account['updated_at'])), ENT_QUOTES, 'UTF-8') ?></span></div>

                <hr class="divider">

                <h3>Quick Actions</h3>
                <div class="action-links" style="flex-direction:column; align-items:flex-start; gap:8px;">
                    <a href="index.php?route=contacts/create&account_id=<?= (int) $account['id'] ?>">+ Add Contact for this Account</a>
                    <a href="index.php?route=accounts/edit&id=<?= (int) $account['id'] ?>">Edit Account</a>
                </div>
            </div>
        </div>

        <hr class="divider">

        <div class="list-toolbar">
            <h2>Related Contacts</h2>
            <div class="search-bar" style="max-width:320px;">
                <input type="text" id="accountContactsSearchInput" placeholder="Search related contacts&hellip;">
            </div>
        </div>

        <div id="accountRelatedContacts" data-account-id="<?= (int) $account['id'] ?>">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Full Name</th>
                        <th>Job Title</th>
                        <th>Email</th>
                        <th>Phone</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody id="accountContactsTableBody">
                    <tr><td colspan="6" class="empty-state">Loading contacts&hellip;</td></tr>
                </tbody>
            </table>

            <div class="pagination-bar">
                <span id="accountContactsPaginationSummary"></span>
                <div class="pagination-controls" id="accountContactsPaginationControls"></div>
            </div>
        </div>

        <div class="placeholder-section">
            <h2>Coming Soon</h2>
            <p class="subtitle">These panels are reserved for future CRM modules and are not yet functional.</p>
            <div class="placeholder-grid">
                <div class="placeholder-card">
                    <h4>Leads</h4>
                    Inbound leads associated with this account will appear here in a future module.
                </div>
                <div class="placeholder-card">
                    <h4>Opportunities</h4>
                    Open and closed deals for this account will appear here in a future module.
                </div>
                <div class="placeholder-card">
                    <h4>Activities</h4>
                    Calls, meetings, and status changes for this account will appear here in a future module.
                </div>
                <div class="placeholder-card">
                    <h4>Tasks</h4>
                    Follow-ups and to-dos assigned against this account will appear here in a future module.
                </div>
                <div class="placeholder-card">
                    <h4>Notes</h4>
                    A running log of freeform notes for this account will appear here in a future module.
                </div>
                <div class="placeholder-card">
                    <h4>Tickets</h4>
                    Helpdesk tickets raised by this account will appear here in a future module.
                </div>
            </div>
        </div>
    </main>
</div>

<?php require __DIR__ . '/../partials/delete_modal.php'; ?>

<script src="assets/js/app.js"></script>
<script src="assets/js/crm.js"></script>
</body>
</html>
