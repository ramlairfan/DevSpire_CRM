<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($ticket['subject'], ENT_QUOTES, 'UTF-8') ?> - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Ticket Details</p>
        <?php $activeNav = 'tickets'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div id="formAlert" class="alert" style="display:none;"></div>

        <div class="card-toolbar">
            <h2>#<?= (int) $ticket['id'] ?> &mdash; <?= htmlspecialchars($ticket['subject'], ENT_QUOTES, 'UTF-8') ?></h2>
            <div class="action-links">
                <a href="index.php?route=tickets" class="btn-secondary">&larr; Back to Tickets</a>
                <button type="button" class="btn-secondary" id="reassignTicketBtn" data-id="<?= (int) $ticket['id'] ?>" data-current-assignee="<?= (int) ($ticket['assigned_to'] ?? 0) ?>">Reassign</button>
                <button type="button" class="btn-secondary" id="escalateTicketBtn" data-id="<?= (int) $ticket['id'] ?>" data-current-assignee="<?= (int) ($ticket['assigned_to'] ?? 0) ?>">Escalate</button>
                <?php if ($ticket['status'] === 'resolved'): ?>
                <!-- Sprint 05, Module 3, Part 3 — Customer Reopen Window.
                     Only shown while the ticket is actually resolved;
                     the server (TicketService::reopenTicket()) is the
                     real source of truth on window expiry — this is
                     just UI-level tidiness. -->
                <button type="button" class="btn-secondary" id="reopenTicketBtn" data-id="<?= (int) $ticket['id'] ?>">Reopen</button>
                <?php endif; ?>
                <a href="index.php?route=tickets/edit&id=<?= (int) $ticket['id'] ?>" class="btn-primary">Edit</a>
                <button type="button" class="btn-danger" id="deleteTicketBtn" data-id="<?= (int) $ticket['id'] ?>" data-name="<?= htmlspecialchars($ticket['subject'], ENT_QUOTES, 'UTF-8') ?>">Delete</button>
            </div>
        </div>

        <div class="detail-grid">
            <div class="detail-card">
                <h3>Ticket Information</h3>
                <div class="detail-row"><span class="label">Status</span><span class="value"><?= htmlspecialchars(ucfirst($ticket['status']), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Priority</span><span class="value"><span class="priority-badge priority-<?= htmlspecialchars($ticket['priority'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($ticket['priority']), ENT_QUOTES, 'UTF-8') ?></span></span></div>
                <div class="detail-row"><span class="label">Category</span><span class="value"><?= $ticket['category_name'] ? '<span class="category-pill">' . htmlspecialchars($ticket['category_name'], ENT_QUOTES, 'UTF-8') . '</span>' : 'Uncategorized' ?></span></div>
                <div class="detail-row"><span class="label">Source</span><span class="value"><?= htmlspecialchars(ucfirst($ticket['source']), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Requester</span><span class="value"><?= htmlspecialchars(trim(($ticket['requester_name'] ?? '') . ' ' . '<' . ($ticket['requester_email'] ?? '') . '>'), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Assigned To</span><span class="value"><?= htmlspecialchars($ticket['assigned_to_name'] ?? 'Unassigned', ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php if (!empty($ticket['resolved_at'])): ?>
                <!-- Sprint 05, Module 3, Part 3 — Ticket Resolution Workflow. -->
                <div class="detail-row"><span class="label">Resolved At</span><span class="value"><?= htmlspecialchars($ticket['resolved_at'], ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php if (!empty($ticket['auto_close_at'])): ?>
                <div class="detail-row"><span class="label">Auto-Closes At</span><span class="value"><?= htmlspecialchars($ticket['auto_close_at'], ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php endif; ?>
                <?php endif; ?>
                <?php if (!empty($ticket['reopened_at'])): ?>
                <div class="detail-row"><span class="label">Reopened At</span><span class="value"><?= htmlspecialchars($ticket['reopened_at'], ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php endif; ?>
            </div>

            <div class="detail-card">
                <h3>Record Info</h3>
                <div class="detail-row"><span class="label">Created</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($ticket['created_at'])), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Updated</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($ticket['updated_at'])), ENT_QUOTES, 'UTF-8') ?></span></div>
                <?php if ($ticket['routed_by_rule_id']): ?>
                <div class="detail-row"><span class="label">Routed By</span><span class="value">Rule #<?= (int) $ticket['routed_by_rule_id'] ?></span></div>
                <?php endif; ?>
            </div>

            <?php if (!empty($ticket['sla']) && ($ticket['sla']['first_response_deadline'] || $ticket['sla']['resolution_deadline'])):
                $sla = $ticket['sla'];
                $formatRemaining = function (?int $minutes): string {
                    if ($minutes === null) {
                        return "\u{2014}";
                    }
                    $overdue = $minutes < 0;
                    $abs = abs($minutes);
                    $hours = intdiv($abs, 60);
                    $mins  = $abs % 60;
                    $label = ($hours > 0 ? "{$hours}h " : '') . "{$mins}m";
                    return $overdue ? "Overdue by {$label}" : "{$label} remaining";
                };
                // Sprint 05, Module 2, Part 3 — SLA Warning Engine & Breach
                // Detection: renders the state SlaCalculationService::getRemainingTime()
                // already classified, using the same status-badge pattern
                // every other module's state pills already use (see
                // assets/js/tickets.js's priorityBadge() / crm.js's statusBadge()).
                $slaStateBadge = function (?string $state): string {
                    if ($state === null) {
                        return '';
                    }
                    $labels = ['healthy' => 'Healthy', 'warning' => 'Warning', 'breached' => 'Breached'];
                    $label = $labels[$state] ?? ucfirst($state);
                    return ' <span class="status-badge status-sla-' . htmlspecialchars($state, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
                };
            ?>
            <div class="detail-card">
                <h3>SLA<?= $sla['is_paused'] ? ' <span class="priority-badge priority-medium">Paused</span>' : '' ?></h3>
                <?php if ($sla['first_response_deadline']): ?>
                <div class="detail-row"><span class="label">First Response Due</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($sla['first_response_deadline'])), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Response Time</span><span class="value"><?= htmlspecialchars($formatRemaining($sla['remaining_response_minutes']), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Response SLA Status</span><span class="value"><?= $slaStateBadge($sla['response_state'] ?? null) ?></span></div>
                <?php endif; ?>
                <?php if ($sla['resolution_deadline']): ?>
                <div class="detail-row"><span class="label">Resolution Due</span><span class="value"><?= htmlspecialchars(date('d M Y, H:i', strtotime($sla['resolution_deadline'])), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Resolution Time</span><span class="value"><?= htmlspecialchars($formatRemaining($sla['remaining_resolution_minutes']), ENT_QUOTES, 'UTF-8') ?></span></div>
                <div class="detail-row"><span class="label">Resolution SLA Status</span><span class="value"><?= $slaStateBadge($sla['resolution_state'] ?? null) ?></span></div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

        <hr class="divider">

        <h2>Conversation</h2>
        <div id="ticketMessages">
            <?php if (empty($messages)): ?>
                <p class="empty-state">No messages yet.</p>
            <?php else: foreach ($messages as $message): ?>
                <div class="ticket-message <?= $message['is_internal'] ? 'is-internal' : '' ?>">
                    <div class="ticket-message-meta">
                        <?= $message['is_internal'] ? '&#128274; Internal note' : '&#9993; Message' ?>
                        &middot; <?= htmlspecialchars($message['author_name'] ?? $message['sender_email'] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?>
                        &middot; <?= htmlspecialchars(date('d M Y, H:i', strtotime($message['created_at'])), ENT_QUOTES, 'UTF-8') ?>
                        <?php if (!$message['is_internal']): ?>
                            <?php if (($message['email_status'] ?? null) === 'sent'): ?>
                                &middot; <span class="email-status email-status-sent" title="Emailed to the requester">&#9993; Sent to customer</span>
                            <?php elseif (($message['email_status'] ?? null) === 'failed'): ?>
                                &middot; <span class="email-status email-status-failed" title="The email to the requester failed to send">&#9888; Email failed</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <div class="ticket-message-body"><?= htmlspecialchars($message['body'], ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            <?php endforeach; endif; ?>
        </div>

        <h3>Add Reply</h3>
        <form id="replyForm" data-ticket-id="<?= (int) $ticket['id'] ?>">
            <div class="form-group">
                <textarea id="reply_body" class="form-textarea" placeholder="Write a reply&hellip;"></textarea>
            </div>
            <div class="form-group">
                <label><input type="checkbox" id="reply_is_internal"> Internal note only (not sent to requester)</label>
            </div>
            <button type="submit" class="btn-primary" id="replySubmitBtn">Send</button>
        </form>

        <hr class="divider">

        <h2>Ticket Timeline</h2>
        <div id="ticketActivityTimeline" data-ticket-id="<?= (int) $ticket['id'] ?>">
            <ul class="timeline" id="ticketTimelineList">
                <li class="empty-state">Loading activity&hellip;</li>
            </ul>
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

<!-- Sprint 05, Module 3, Part 1 — Ticket Reassignment Foundation.
     Minimum UI needed: pick a new assignee, require a reason, submit.
     Same modal-overlay/modal-box pattern as deleteConfirmModal above. -->
<div id="reassignModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>Reassign Ticket</h3>
        <form id="reassignForm">
            <div class="form-group">
                <label for="reassign_assigned_to">New Assignee</label>
                <select id="reassign_assigned_to" class="form-select" required>
                    <option value="">Select an agent&hellip;</option>
                </select>
            </div>
            <div class="form-group">
                <label for="reassign_reason">Reassignment Reason</label>
                <textarea id="reassign_reason" class="form-textarea" placeholder="Why is this ticket being reassigned?" required></textarea>
            </div>
        </form>
        <div class="modal-actions">
            <button class="btn-secondary" id="reassignModalCancelBtn" type="button">Cancel</button>
            <button class="btn-primary" id="reassignModalSubmitBtn" type="button">Reassign</button>
        </div>
    </div>
</div>

<!-- Sprint 05, Module 3, Part 2 — Ticket Escalation Foundation.
     Minimum UI needed: mandatory reason, optional reassignment target,
     submit. Same modal-overlay/modal-box pattern as reassignModal above. -->
<div id="escalateModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>Escalate Ticket</h3>
        <form id="escalateForm">
            <div class="form-group">
                <label for="escalate_reason">Escalation Reason</label>
                <textarea id="escalate_reason" class="form-textarea" placeholder="Why is this ticket being escalated?" required></textarea>
            </div>
            <div class="form-group">
                <label for="escalate_assigned_to">Escalate To (optional)</label>
                <select id="escalate_assigned_to" class="form-select">
                    <option value="">Keep current assignee</option>
                </select>
            </div>
        </form>
        <div class="modal-actions">
            <button class="btn-secondary" id="escalateModalCancelBtn" type="button">Cancel</button>
            <button class="btn-primary" id="escalateModalSubmitBtn" type="button">Escalate</button>
        </div>
    </div>
</div>

<!-- Sprint 05, Module 3, Part 3 — Customer Reopen Window.
     No fields to fill in — just a confirm/cancel, same modal-overlay
     pattern as reassign/escalate above. The server is the real
     authority on whether the reopen window has expired. -->
<div id="reopenModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>Reopen Ticket</h3>
        <p>This will reopen the ticket and set its status back to Open. Continue?</p>
        <div class="modal-actions">
            <button class="btn-secondary" id="reopenModalCancelBtn" type="button">Cancel</button>
            <button class="btn-primary" id="reopenModalSubmitBtn" type="button">Reopen</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/tickets.js"></script>
</body>
</html>
