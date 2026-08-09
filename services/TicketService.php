<?php
/**
 * services/TicketService.php
 *
 * Sprint 04 — Inbound Email-to-Ticket Engine & Ticket Categorization/
 * Priority System.
 *
 * captureFromEmail() is the engine's entry point: given a normalized
 * inbound-email payload (from TicketController::inboundEmail(), which
 * adapts whichever provider's webhook shape — Postmark/Mailgun/
 * SendGrid — into this common shape), it either threads the message
 * onto an existing open/pending ticket from the same requester+subject
 * or opens a new ticket, running new tickets through
 * TicketRoutingService::categorize() for category/priority/assignee.
 *
 * createManual() is the same pipeline for tickets an agent opens by
 * hand inside the app, so both paths get identical categorization.
 *
 * Sprint 05, Module 1, Part 2 — Outgoing Email Integration.
 * addReply() now sends a public reply's email the moment it's saved,
 * via sendReplyEmail() below. This reuses the same email_log stub
 * mechanism (and TenantBrandingService for branding) already used by
 * TenantService/TenantSuspensionService/WorkspaceInitializationService/
 * ReminderService — no new mail provider or SMTP library introduced.
 * Internal notes never reach sendReplyEmail() at all (see the
 * `!$isInternal` gate in addReply()). A failed email is caught and
 * recorded on the message itself (ticket_messages.email_status) —
 * the reply stays saved in the thread regardless of whether its email
 * succeeded.
 *
 * Sprint 05, Module 1, Part 3 — Inbound Email-to-Thread Append.
 * captureFromEmail() now tries Message-ID/In-Reply-To/References
 * threading (findTicketIdByThreadingHeaders(), matched against the
 * email_log rows Part 2 already writes) before falling back to the
 * pre-existing subject+sender match. An email that identifies itself
 * as a reply (In-Reply-To/References present) but matches neither
 * strategy is rejected/logged rather than creating a ticket — a reply
 * must NEVER create a new ticket. createTicket() is reached only for
 * emails with no reply headers at all, i.e. Sprint 4's original,
 * unchanged "genuinely new email" path.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Ticket.php';
require_once __DIR__ . '/../models/TicketMessage.php';
require_once __DIR__ . '/../models/TicketCategory.php';
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../models/Notification.php';
require_once __DIR__ . '/../models/TicketResolutionSetting.php';
require_once __DIR__ . '/TicketRoutingService.php';
require_once __DIR__ . '/TenantBrandingService.php';
require_once __DIR__ . '/SlaCalculationService.php';

class TicketService
{
    /**
     * Sprint 05, Module 1, Part 2 — domain suffix for synthetic
     * threading identifiers (Message-ID / In-Reply-To), same fallback
     * spirit as TenantBrandingService::DEFAULT_REPLY_TO_EMAIL's
     * "devspire-crm.local" — no real mail domain is being asserted,
     * this only needs to be a stable, unique-enough token per tenant.
     */
    private const THREADING_DOMAIN = 'devspire-crm.local';

    private PDO $db;
    private Ticket $ticketModel;
    private TicketMessage $messageModel;
    private TicketCategory $categoryModel;
    private Account $accountModel;
    private Contact $contactModel;
    private User $userModel;
    private AuditLog $auditLog;
    private Notification $notificationModel;
    private TicketRoutingService $routingService;
    private TenantBrandingService $brandingService;
    private SlaCalculationService $slaCalculationService;
    // Sprint 05, Module 3, Part 3 — Ticket Resolution Workflow.
    private TicketResolutionSetting $resolutionSettingModel;

    public function __construct(PDO $db)
    {
        $this->db              = $db;
        $this->ticketModel     = new Ticket($db);
        $this->messageModel    = new TicketMessage($db);
        $this->categoryModel   = new TicketCategory($db);
        $this->accountModel    = new Account($db);
        $this->contactModel    = new Contact($db);
        $this->userModel       = new User($db);
        $this->auditLog        = new AuditLog($db);
        // Sprint 05, Module 3, Part 1 — Ticket Reassignment Foundation.
        // Reuses the existing database-notification channel (models/
        // Notification.php) already used by GracePeriodService/
        // TenantSuspensionService/ReminderService — no new
        // notification framework introduced.
        $this->notificationModel = new Notification($db);
        $this->routingService  = new TicketRoutingService($db);
        // Sprint 05, Module 1, Part 2 — same branding helper every
        // other outgoing-email path already uses (see class doc above).
        $this->brandingService = new TenantBrandingService($db);
        // Sprint 05, Module 2, Part 2 — Business Hours & SLA Countdown Engine.
        $this->slaCalculationService = new SlaCalculationService($db);
        // Sprint 05, Module 3, Part 3 — Ticket Resolution Workflow.
        $this->resolutionSettingModel = new TicketResolutionSetting($db);
    }

    /**
     * The Inbound Email-to-Ticket Engine's core. $email is a
     * normalized shape: from_email, from_name, subject, body, plus the
     * optional threading headers added in Sprint 05, Module 1, Part 3
     * (message_id, in_reply_to, references).
     *
     * Threading — two mechanisms, tried in order:
     *
     *   1. Sprint 05, Module 1, Part 3 — Message-ID threading. If the
     *      inbound email carries an In-Reply-To/References value that
     *      matches a Message-ID this system generated for an earlier
     *      reply on this tenant (email_log.message_id / .in_reply_to,
     *      written by sendReplyEmail() in Part 2), the email is
     *      appended straight onto that exact ticket. This is precise
     *      even if the customer changed the subject line.
     *
     *   2. Sprint 04 (pre-existing) — subject+sender threading. A
     *      follow-up email with the same subject from the same
     *      address, while the original ticket is still open/pending,
     *      is appended as a new message on that ticket rather than
     *      opening a duplicate.
     *
     * Only if neither matches is a new ticket opened.
     */
    public function captureFromEmail(int $tenantId, array $email, ?string $ip): array
    {
        $error = $this->validateEmail($email);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $fromEmail = trim($email['from_email']);
        $subject   = trim($email['subject']);
        $body      = trim($email['body']);

        // Sprint 05, Module 1, Part 3 — Message-ID / In-Reply-To /
        // References threading, tried before the subject+sender match
        // below since it can identify the ticket even across a
        // changed subject line. Cross-tenant safe: the lookup is
        // scoped to $tenantId end to end.
        $threadedTicketId = $this->findTicketIdByThreadingHeaders($tenantId, $email);
        if ($threadedTicketId !== null) {
            $threaded = $this->ticketModel->findByIdForTenant($threadedTicketId, $tenantId);
            if ($threaded !== null) {
                $this->messageModel->create($tenantId, (int) $threaded['id'], [
                    'body'         => $body,
                    'is_internal'  => false,
                    'sender_email' => $fromEmail,
                ]);

                $this->auditLog->record(
                    $tenantId,
                    null,
                    'Ticket Reply Received',
                    "New email from {$fromEmail} appended to ticket #{$threaded['id']} (matched via Message-ID threading).",
                    'ticket',
                    (int) $threaded['id'],
                    $ip
                );

                // Sprint 05, Module 3, Part 3 — Customer Reopen Window.
                // A reply threaded onto a resolved ticket is this
                // project's one customer-facing reopen path (no
                // customer login exists) — reuses reopenTicket()'s
                // exact window-validated logic rather than a second
                // implementation. Outside the window it's a no-op:
                // the message above is still appended, the ticket
                // simply stays resolved (reopenTicket() logs the
                // blocked attempt itself).
                if ($threaded['status'] === 'resolved') {
                    $this->reopenTicket((int) $threaded['id'], $tenantId, null, $ip);
                }

                return ['success' => true, 'ticket' => $this->ticketModel->findByIdForTenant((int) $threaded['id'], $tenantId), 'threaded' => true];
            }
        }

        $existing = $this->ticketModel->findOpenBySubjectAndEmail($tenantId, $subject, $fromEmail);
        if ($existing !== null) {
            $this->messageModel->create($tenantId, (int) $existing['id'], [
                'body'         => $body,
                'is_internal'  => false,
                'sender_email' => $fromEmail,
            ]);

            $this->auditLog->record(
                $tenantId,
                null,
                'Ticket Reply Received',
                "New email from {$fromEmail} appended to ticket #{$existing['id']}.",
                'ticket',
                (int) $existing['id'],
                $ip
            );

            return ['success' => true, 'ticket' => $this->ticketModel->findByIdForTenant((int) $existing['id'], $tenantId), 'threaded' => true];
        }

        // Sprint 05, Module 1, Part 3 — an email carrying In-Reply-To or
        // References is asserting, per RFC 5322, that it IS a reply —
        // regardless of whether either threading strategy above could
        // resolve it (e.g. the original ticket was since closed, the
        // subject line changed, or a relay stripped the Message-ID we
        // originally sent). A reply must never spawn a new ticket, so
        // this is rejected/logged here rather than falling through to
        // createTicket() below. Only a genuinely new email — one with
        // no reply headers at all — reaches Sprint 4's original
        // create-or-thread path.
        if (trim((string) ($email['in_reply_to'] ?? '')) !== '' || trim((string) ($email['references'] ?? '')) !== '') {
            $this->auditLog->record(
                $tenantId,
                null,
                'Unthreaded Reply Rejected',
                "Email from {$fromEmail} carried reply headers (In-Reply-To/References) that did not match any ticket on this tenant. Safely logged; no ticket was created.",
                'ticket',
                null,
                $ip
            );

            return ['success' => false, 'message' => 'This reply could not be matched to an existing ticket thread.'];
        }

        return $this->createTicket($tenantId, [
            'subject'         => $subject,
            'description'     => $body,
            'source'          => 'email',
            'requester_name'  => $email['from_name'] ?? null,
            'requester_email' => $fromEmail,
        ], null, $ip, $body);
    }

    /** Manual "Create Ticket" from inside the app — same categorization pipeline as inbound email. */
    public function createManual(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $error = $this->validateManual($data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $data['source'] = 'manual';

        return $this->createTicket($tenantId, $data, $actorId, $ip, $data['description'] ?? null);
    }

    private function createTicket(int $tenantId, array $data, ?int $actorId, ?string $ip, ?string $firstMessageBody): array
    {
        $routing = $this->routingService->categorize($tenantId, [
            'requester_email' => $data['requester_email'] ?? null,
            'subject'         => $data['subject'],
        ]);

        $data['category_id']       = $data['category_id'] ?? $routing['category_id'];
        $data['priority']          = $data['priority'] ?? $routing['priority'] ?? 'medium';
        $data['assigned_to']       = $data['assigned_to'] ?? $routing['user_id'];
        $data['routed_by_rule_id'] = $routing['rule_id'];

        $ticketId = $this->ticketModel->create($tenantId, $data, $actorId);

        // Sprint 05, Module 2, Part 2 — Business Hours & SLA Countdown
        // Engine. Calculates and persists the First Response and
        // Resolution deadlines from the moment the ticket was created,
        // using whichever SLA policy applies to this priority/category.
        // A ticket with no matching policy simply gets no deadlines.
        $deadlines = $this->slaCalculationService->calculateDeadlinesForTicket(
            $tenantId,
            $data['priority'],
            $data['category_id'],
            new DateTimeImmutable('now')
        );
        if ($deadlines['first_response_deadline'] !== null || $deadlines['resolution_deadline'] !== null) {
            $this->ticketModel->update($ticketId, $tenantId, [
                'first_response_deadline' => $deadlines['first_response_deadline']?->format('Y-m-d H:i:s'),
                'resolution_deadline'     => $deadlines['resolution_deadline']?->format('Y-m-d H:i:s'),
            ]);
        }

        if ($firstMessageBody !== null && trim($firstMessageBody) !== '') {
            $this->messageModel->create($tenantId, $ticketId, [
                'body'           => $firstMessageBody,
                'is_internal'    => false,
                'author_user_id' => $data['source'] === 'manual' ? $actorId : null,
                'sender_email'   => $data['source'] === 'email' ? ($data['requester_email'] ?? null) : null,
            ]);
        }

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Ticket Created',
            "Ticket \"{$data['subject']}\" created via {$data['source']}.",
            'ticket',
            $ticketId,
            $ip,
            ['source' => $data['source']]
        );

        if ($routing['rule_id'] !== null || $routing['user_id'] !== null) {
            $this->auditLog->record($tenantId, $actorId, 'Ticket Auto-Categorized', $routing['reason'], 'ticket', $ticketId, $ip, $routing);
        }

        return ['success' => true, 'ticket' => $this->ticketModel->findByIdForTenant($ticketId, $tenantId)];
    }

    public function listTickets(int $tenantId, int $page, int $perPage, ?string $search, ?string $status, ?string $priority, ?int $categoryId, ?int $assignedTo): array
    {
        $page    = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $offset  = ($page - 1) * $perPage;

        $result = $this->ticketModel->findByTenantId($tenantId, $perPage, $offset, $search, $status, $priority, $categoryId, $assignedTo);
        $counts = $this->ticketModel->countByStatus($tenantId);

        return ['success' => true, 'tickets' => $result['rows'], 'total' => $result['total'], 'page' => $page, 'per_page' => $perPage, 'status_counts' => $counts];
    }

    public function getTicket(int $ticketId, int $tenantId): array
    {
        $ticket = $this->ticketModel->findByIdForTenant($ticketId, $tenantId);
        if ($ticket === null) {
            return ['success' => false, 'message' => 'Ticket not found.'];
        }
        $messages = $this->messageModel->findByTicketId($ticketId, $tenantId);

        // Sprint 05, Module 2, Part 2 — attach the Remaining Time
        // Engine's live countdown alongside the ticket record.
        $ticket['sla'] = $this->slaCalculationService->getRemainingTime($tenantId, $ticket);

        return ['success' => true, 'ticket' => $ticket, 'messages' => $messages];
    }

    public function getTicketTimeline(int $ticketId, int $tenantId): array
    {
        $ticket = $this->ticketModel->findByIdForTenant($ticketId, $tenantId);
        if ($ticket === null) {
            return ['success' => false, 'message' => 'Ticket not found.'];
        }

        $events  = $this->auditLog->findByEntity($tenantId, 'ticket', $ticketId);
        $userIds = array_unique(array_filter(array_column($events, 'user_id')));
        $actors  = [];
        foreach ($userIds as $userId) {
            $user = $this->userModel->findById($tenantId, (int) $userId);
            $actors[(int) $userId] = $user['name'] ?? 'Unknown user';
        }

        $timeline = array_map(function (array $event) use ($actors): array {
            return [
                'action'      => $event['action'],
                'description' => $event['description'],
                'actor_name'  => $event['user_id'] ? ($actors[(int) $event['user_id']] ?? 'Unknown user') : 'System',
                'created_at'  => $event['created_at'],
            ];
        }, $events);

        return ['success' => true, 'timeline' => $timeline];
    }

    public function updateTicket(int $ticketId, int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $existing = $this->ticketModel->findByIdForTenant($ticketId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Ticket not found.'];
        }

        if (isset($data['status']) && !in_array($data['status'], ['open', 'pending', 'resolved', 'closed'], true)) {
            return ['success' => false, 'message' => 'Invalid status.'];
        }
        if (isset($data['priority']) && !in_array($data['priority'], ['low', 'medium', 'high', 'urgent'], true)) {
            return ['success' => false, 'message' => 'Invalid priority.'];
        }
        if (!empty($data['category_id']) && $this->categoryModel->findByIdForTenant((int) $data['category_id'], $tenantId) === null) {
            return ['success' => false, 'message' => 'Category not found.'];
        }
        if (!empty($data['assigned_to']) && $this->userModel->findById($tenantId, (int) $data['assigned_to']) === null) {
            return ['success' => false, 'message' => 'Selected assignee not found.'];
        }

        // Sprint 05, Module 2, Part 2 — settle any SLA pause/resume
        // bookkeeping *before* the ticket row is overwritten, so it
        // reads $existing's still-current sla_paused_at.
        if (isset($data['status']) && $data['status'] !== $existing['status']) {
            $this->applySlaStatusTransition($ticketId, $tenantId, $existing, $data['status']);
            // Sprint 05, Module 3, Part 3 — resolved_at/resolved_by/
            // auto_close_at bookkeeping for the same status change,
            // folded into the same $data the update below already
            // writes rather than a second update() call.
            $data = $this->applyResolutionWorkflowTransition($tenantId, $existing, $data, $actorId);
        }

        // Sprint 05, Module 2, Part 3 — Automatic Recalculation. A
        // priority or category change can move a ticket onto a
        // different SLA policy entirely, so its deadlines (and thus
        // its warning/breach state on the next read) need to reflect
        // that new policy rather than the one that applied when it
        // was created. Also reads $existing, so this runs before the
        // row is overwritten, same as the pause/resume step above.
        if ($this->slaPolicyChanged($existing, $data)) {
            $this->recalculateSlaForPolicyChange($ticketId, $tenantId, $existing, $data);
        }

        $updated = $this->ticketModel->update($ticketId, $tenantId, $data);
        if (!$updated) {
            return ['success' => false, 'message' => 'No changes were made.'];
        }

        $changeNotes = [];
        if (isset($data['status']) && $data['status'] !== $existing['status']) {
            $changeNotes[] = "status: {$existing['status']} \u{2192} {$data['status']}";
        }
        if (isset($data['priority']) && $data['priority'] !== $existing['priority']) {
            $changeNotes[] = "priority: {$existing['priority']} \u{2192} {$data['priority']}";
        }

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Ticket Updated',
            $changeNotes ? implode(', ', $changeNotes) : 'Ticket details updated.',
            'ticket',
            $ticketId,
            $ip
        );

        return ['success' => true, 'ticket' => $this->ticketModel->findByIdForTenant($ticketId, $tenantId)];
    }

    /**
     * Sprint 05, Module 3, Part 1 — Ticket Reassignment Foundation.
     *
     * Deliberately a separate method from updateTicket() rather than
     * folding "assigned_to" changes into that generic path: a
     * reassignment always requires a reason, always records a
     * dedicated previous->new assignee history entry (via the same
     * AuditLog::record()/entity_type='ticket' mechanism
     * getTicketTimeline() already reads — no new history table is
     * introduced for the same reason), and always notifies the new
     * assignee — none of which apply to the general edit form's other
     * fields (subject, status, priority, ...).
     *
     * Tenant isolation: both the ticket lookup and the new-assignee
     * lookup are tenant-scoped, so a caller can neither reassign a
     * ticket belonging to another tenant nor assign it to a user from
     * another tenant. RBAC is enforced by the route guard (Part 1's
     * "authorized users" — any authenticated CRM user, the same level
     * update-ticket already requires) rather than re-checked here.
     */
    public function reassignTicket(int $ticketId, int $tenantId, int $newAssignedTo, string $reason, int $actorId, ?string $ip): array
    {
        $existing = $this->ticketModel->findByIdForTenant($ticketId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Ticket not found.'];
        }

        $reason = trim($reason);
        if ($reason === '') {
            return ['success' => false, 'message' => 'A reassignment reason is required.'];
        }

        $previousAssignedTo = $existing['assigned_to'] !== null ? (int) $existing['assigned_to'] : null;

        // "Eligible agent" = an active user of this same tenant — the
        // same set list-users already exposes for every other
        // Assigned To dropdown in this app (TeamController::index()).
        // Shared with escalateTicket()'s optional reassignment step
        // below, so the eligibility rule lives in exactly one place.
        $targetCheck = $this->validateReassignmentTarget($tenantId, $newAssignedTo, $previousAssignedTo);
        if (!$targetCheck['success']) {
            return $targetCheck;
        }
        $newAgent = $targetCheck['agent'];

        $updated = $this->ticketModel->update($ticketId, $tenantId, ['assigned_to' => $newAssignedTo]);
        if (!$updated) {
            return ['success' => false, 'message' => 'Reassignment failed.'];
        }

        $previousAgentName = $previousAssignedTo !== null
            ? ($this->userModel->findById($tenantId, $previousAssignedTo)['name'] ?? 'Unknown agent')
            : 'Unassigned';

        // Reassignment History (spec: Ticket ID, Tenant ID, Previous
        // Assignee, New Assignee, Reason, Changed By, Timestamp) —
        // every one of those fields already has a column on
        // audit_log (entity_id, tenant_id, user_id, created_at) or
        // fits its existing metadata/description columns. Reusing
        // this table means the reassignment automatically shows up in
        // the ticket detail page's existing timeline
        // (getTicketTimeline(), unchanged) with no new UI to build.
        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Ticket Reassigned',
            "Reassigned from {$previousAgentName} to {$newAgent['name']}: {$reason}",
            'ticket',
            $ticketId,
            $ip,
            [
                'previous_assigned_to' => $previousAssignedTo,
                'new_assigned_to'      => $newAssignedTo,
                'reason'               => $reason,
            ]
        );

        // Notify the newly assigned agent immediately — the existing
        // database-notification channel (Notification::create()),
        // same one GracePeriodService/TenantSuspensionService/
        // ReminderService already use. No new notification framework.
        $this->notificationModel->create(
            $tenantId,
            $newAssignedTo,
            'ticket_reassigned',
            'Ticket assigned to you',
            "Ticket #{$ticketId} ({$existing['subject']}) has been reassigned to you. Reason: {$reason}"
        );

        return ['success' => true, 'ticket' => $this->ticketModel->findByIdForTenant($ticketId, $tenantId)];
    }

    /**
     * Shared "eligible reassignment target" check — an active user of
     * this same tenant, different from whoever the ticket is
     * currently assigned to. Extracted from reassignTicket() so
     * escalateTicket()'s optional reassignment step reuses this exact
     * rule instead of re-implementing it (Part 2 spec: "reuse the
     * reassignment logic from Part 1 instead of duplicating it").
     */
    private function validateReassignmentTarget(int $tenantId, int $newAssignedTo, ?int $previousAssignedTo): array
    {
        if ($previousAssignedTo === $newAssignedTo) {
            return ['success' => false, 'message' => 'Ticket is already assigned to this agent.'];
        }

        $agent = $this->userModel->findById($tenantId, $newAssignedTo);
        if ($agent === null || $agent['status'] !== 'active') {
            return ['success' => false, 'message' => 'Selected assignee not found.'];
        }

        return ['success' => true, 'agent' => $agent];
    }

    /**
     * Sprint 05, Module 3, Part 2 — Ticket Escalation Foundation.
     *
     * "Level" reuses the ticket's existing `priority` column
     * (low -> medium -> high -> urgent) rather than adding a new
     * escalation-level column — the spec's Previous/New Level maps
     * directly onto it. Escalating steps the ticket one level up; a
     * ticket already at 'urgent' has no higher level, so the level is
     * left unchanged (New Level is null — "if applicable", per spec)
     * while the reason/history/notification still go through.
     *
     * Optional reassignment reuses reassignTicket()'s exact
     * eligibility check (active user of this tenant) instead of
     * duplicating it — see the inline call below.
     *
     * History reuses the same audit_log table as reassignTicket()
     * (entity_type='ticket'), so escalations automatically appear in
     * the existing Ticket Timeline (getTicketTimeline()) with no new
     * table or endpoint.
     */
    private const ESCALATION_LEVELS = ['low', 'medium', 'high', 'urgent'];

    public function escalateTicket(int $ticketId, int $tenantId, string $reason, int $actorId, ?string $ip, ?int $newAssignedTo = null): array
    {
        $existing = $this->ticketModel->findByIdForTenant($ticketId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Ticket not found.'];
        }

        $reason = trim($reason);
        if ($reason === '') {
            return ['success' => false, 'message' => 'An escalation reason is required.'];
        }

        $previousLevel = $existing['priority'];
        $levelIndex    = array_search($previousLevel, self::ESCALATION_LEVELS, true);
        $newLevel      = ($levelIndex !== false && $levelIndex < count(self::ESCALATION_LEVELS) - 1)
            ? self::ESCALATION_LEVELS[$levelIndex + 1]
            : null;

        $previousAssignedTo = $existing['assigned_to'] !== null ? (int) $existing['assigned_to'] : null;

        // Optional reassignment — reuses reassignTicket()'s exact
        // eligibility rule via the shared helper above, rather than
        // duplicating it.
        $newAgent = null;
        if ($newAssignedTo !== null) {
            $targetCheck = $this->validateReassignmentTarget($tenantId, $newAssignedTo, $previousAssignedTo);
            if (!$targetCheck['success']) {
                return $targetCheck;
            }
            $newAgent = $targetCheck['agent'];
        }

        $updateData = [];
        if ($newLevel !== null) {
            $updateData['priority'] = $newLevel;
        }
        if ($newAssignedTo !== null) {
            $updateData['assigned_to'] = $newAssignedTo;
        }
        if (!empty($updateData)) {
            $updated = $this->ticketModel->update($ticketId, $tenantId, $updateData);
            if (!$updated) {
                return ['success' => false, 'message' => 'Escalation failed.'];
            }
        }

        $previousAgentName = $previousAssignedTo !== null
            ? ($this->userModel->findById($tenantId, $previousAssignedTo)['name'] ?? 'Unknown agent')
            : 'Unassigned';

        $summary = "Escalated" . ($newLevel !== null ? " from {$previousLevel} to {$newLevel}" : '')
            . ($newAgent !== null ? " and reassigned from {$previousAgentName} to {$newAgent['name']}" : '')
            . ": {$reason}";

        // Escalation History (spec: Ticket ID, Tenant ID, Escalation
        // Reason, Previous/New Assignee, Escalated By, Timestamp) —
        // same reusable audit_log table/columns as reassignTicket()'s
        // history above; previous/new level travel in metadata.
        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Ticket Escalated',
            $summary,
            'ticket',
            $ticketId,
            $ip,
            [
                'previous_level'       => $previousLevel,
                'new_level'            => $newLevel,
                'previous_assigned_to' => $previousAssignedTo,
                'new_assigned_to'      => $newAssignedTo,
                'reason'               => $reason,
            ]
        );

        // Notifications — same database-notification channel as
        // reassignTicket(). If reassigned, notify the newly assigned
        // agent; otherwise notify the ticket's current assignee (the
        // "escalated user" the spec refers to) that it's been
        // escalated. No new notification framework.
        $notifyUserId = $newAssignedTo ?? $previousAssignedTo;
        if ($notifyUserId !== null) {
            $this->notificationModel->create(
                $tenantId,
                $notifyUserId,
                'ticket_escalated',
                'Ticket escalated',
                "Ticket #{$ticketId} ({$existing['subject']}) has been escalated"
                    . ($newLevel !== null ? " to {$newLevel} priority" : '')
                    . ". Reason: {$reason}"
            );
        }

        return ['success' => true, 'ticket' => $this->ticketModel->findByIdForTenant($ticketId, $tenantId)];
    }

    /**
     * Sprint 05, Module 2, Part 2 — Business Hours & SLA Countdown
     * Engine's pause/resume bookkeeping, shared by updateTicket() and
     * addReply() (both are places a ticket's status can change).
     * Reuses the app's existing open<->pending semantics as the SLA
     * pause boundary — see this file's class doc — rather than adding
     * a new status. Persists via the same generic Ticket::update().
     */
    private function applySlaStatusTransition(int $ticketId, int $tenantId, array $existing, string $newStatus): void
    {
        $oldStatus = $existing['status'];

        if ($oldStatus === 'open' && $newStatus === 'pending') {
            // Entering "pending" (awaiting requester) pauses the
            // resolution SLA clock right now.
            if (empty($existing['sla_paused_at'])) {
                $this->ticketModel->update($ticketId, $tenantId, ['sla_paused_at' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s')]);
            }
            return;
        }

        if ($oldStatus === 'pending' && $newStatus === 'open' && !empty($existing['sla_paused_at'])) {
            // Resumed — extend the resolution deadline by exactly the
            // business time that was frozen while paused, then clear
            // the pause marker and record how much was paused.
            $now = new DateTimeImmutable('now');
            $pausedAt = new DateTimeImmutable($existing['sla_paused_at']);

            $update = ['sla_paused_at' => null];

            if (!empty($existing['resolution_deadline'])) {
                $newDeadline = $this->slaCalculationService->extendDeadlineForResume(
                    $tenantId,
                    new DateTimeImmutable($existing['resolution_deadline']),
                    $pausedAt,
                    $now
                );
                $update['resolution_deadline'] = $newDeadline->format('Y-m-d H:i:s');
            }

            $pausedMinutes = max(0, $this->slaCalculationService->businessMinutesBetween($tenantId, $pausedAt, $now));
            $this->ticketModel->update($ticketId, $tenantId, $update);
            $this->db->prepare('UPDATE tickets SET sla_paused_minutes = sla_paused_minutes + :minutes WHERE id = :id AND tenant_id = :tenant_id')
                ->execute(['minutes' => $pausedMinutes, 'id' => $ticketId, 'tenant_id' => $tenantId]);
            return;
        }

        // Sprint 05, Module 2, Part 3 — Automatic Recalculation:
        // "Ticket reopened". A resolved/closed ticket's resolution SLA
        // is read as frozen at its updated_at (see
        // SlaCalculationService::getRemainingTime()'s resolved/closed
        // branch). Reopening it back to open/pending must credit that
        // frozen stretch back onto the deadline — the exact same
        // "give back the business time that wasn't consumed" move
        // extendDeadlineForResume() already does for a pending pause,
        // just anchored at updated_at instead of sla_paused_at.
        if (in_array($oldStatus, ['resolved', 'closed'], true) && in_array($newStatus, ['open', 'pending'], true)) {
            if (!empty($existing['resolution_deadline']) && !empty($existing['updated_at'])) {
                $frozenAt = new DateTimeImmutable($existing['updated_at']);
                $now      = new DateTimeImmutable('now');
                $newDeadline = $this->slaCalculationService->extendDeadlineForResume(
                    $tenantId,
                    new DateTimeImmutable($existing['resolution_deadline']),
                    $frozenAt,
                    $now
                );
                $this->ticketModel->update($ticketId, $tenantId, ['resolution_deadline' => $newDeadline->format('Y-m-d H:i:s')]);
            }

            // Reopened straight into "pending" (e.g. requester follow-up
            // reply reopened it) pauses the resolution clock again immediately.
            if ($newStatus === 'pending') {
                $this->ticketModel->update($ticketId, $tenantId, ['sla_paused_at' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s')]);
            }
        }
    }

    /**
     * Sprint 05, Module 3, Part 3 — Ticket Resolution Workflow.
     * Folds resolved_at/resolved_by/auto_close_at into the same
     * status-change $data the caller (updateTicket()) is about to
     * persist, so no second UPDATE is needed:
     *
     *   - entering 'resolved' from any other status stamps who/when
     *     it was resolved and computes the auto-close deadline from
     *     the tenant's ticket_resolution_settings (auto_close_at is
     *     left null when auto-close is disabled for the tenant, so
     *     the Auto-Close sweep — findResolvedDueForAutoClose() —
     *     simply never selects it).
     *   - leaving 'resolved' for any other status (manually reopened
     *     via this same generic edit path, or closed outright) clears
     *     auto_close_at so a stale deadline can never later fire
     *     against a ticket that has since moved on.
     */
    private function applyResolutionWorkflowTransition(int $tenantId, array $existing, array $data, ?int $actorId): array
    {
        $oldStatus = $existing['status'];
        $newStatus = $data['status'];

        if ($newStatus === 'resolved' && $oldStatus !== 'resolved') {
            $now = new DateTimeImmutable('now');
            $settings = $this->resolutionSettingModel->getSettings($tenantId);

            $data['resolved_at'] = $now->format('Y-m-d H:i:s');
            $data['resolved_by'] = $actorId;
            $data['auto_close_at'] = !empty($settings['auto_close_enabled'])
                ? $now->modify('+' . (int) $settings['auto_close_days'] . ' days')->format('Y-m-d H:i:s')
                : null;
        } elseif ($oldStatus === 'resolved' && $newStatus !== 'resolved') {
            $data['auto_close_at'] = null;
        }

        return $data;
    }

    /**
     * Sprint 05, Module 3, Part 3 — Customer Reopen Window.
     *
     * The only genuinely customer-facing channel this project has is
     * inbound email threading (see captureFromEmail() below, which
     * calls this when a reply threads onto a resolved ticket) — there
     * is no customer login/portal to build a "reopen" button into, so
     * a second, in-app entry point is exposed too (reopen-ticket,
     * TicketController::reopen()) for an agent to reopen on a
     * customer's behalf (e.g. a phone call). Both entry points share
     * this exact method — no duplicate reopen logic.
     *
     * $actorId is the acting user for an in-app reopen, or null for
     * an email-threaded reopen (no customer user_id exists to
     * attribute it to) — same "actor NULL = system/requester"
     * convention captureFromEmail()'s own audit entries already use.
     */
    public function reopenTicket(int $ticketId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->ticketModel->findByIdForTenant($ticketId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Ticket not found.'];
        }

        if ($existing['status'] !== 'resolved') {
            return ['success' => false, 'message' => 'Only resolved tickets can be reopened.'];
        }

        if (empty($existing['resolved_at'])) {
            return ['success' => false, 'message' => 'This ticket has no recorded resolution time and cannot be reopened.'];
        }

        $settings = $this->resolutionSettingModel->getSettings($tenantId);
        $reopenWindowDays = (int) $settings['reopen_window_days'];

        $resolvedAt = new DateTimeImmutable($existing['resolved_at']);
        $deadline   = $resolvedAt->modify("+{$reopenWindowDays} days");
        $now        = new DateTimeImmutable('now');

        if ($now > $deadline) {
            // Blocked — logged too (System/requester attempt still
            // matters for the audit trail), ticket state untouched.
            $this->auditLog->record(
                $tenantId,
                $actorId,
                'Ticket Reopen Blocked',
                "Reopen attempt rejected: the {$reopenWindowDays}-day reopen window expired on {$deadline->format('Y-m-d')}.",
                'ticket',
                $ticketId,
                $ip
            );
            return ['success' => false, 'message' => "The reopen window ({$reopenWindowDays} day(s) after resolution) has expired. This ticket can no longer be reopened."];
        }

        $newStatus = 'open';

        // Reuses the exact same resolved/closed -> open/pending SLA
        // credit-back logic updateTicket() already calls for any
        // status change — no duplicate SLA bookkeeping here.
        $this->applySlaStatusTransition($ticketId, $tenantId, $existing, $newStatus);

        $this->ticketModel->update($ticketId, $tenantId, [
            'status'        => $newStatus,
            'reopened_at'   => $now->format('Y-m-d H:i:s'),
            'reopened_by'   => $actorId,
            'resolved_at'   => null,
            'auto_close_at' => null,
        ]);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Ticket Reopened',
            $actorId !== null ? 'Ticket reopened.' : 'Ticket reopened by the requester via email.',
            'ticket',
            $ticketId,
            $ip,
            ['previous_status' => $existing['status'], 'new_status' => $newStatus]
        );

        // Notify the assigned agent immediately — same database-
        // notification channel every other ticket action here uses.
        if ($existing['assigned_to'] !== null) {
            $this->notificationModel->create(
                $tenantId,
                (int) $existing['assigned_to'],
                'ticket_reopened',
                'Ticket reopened',
                "Ticket #{$ticketId} ({$existing['subject']}) has been reopened."
            );
        }

        return ['success' => true, 'ticket' => $this->ticketModel->findByIdForTenant($ticketId, $tenantId)];
    }

    /**
     * Sprint 05, Module 3, Part 3 — Configurable Auto-Close Workflow.
     *
     * No cron/queue exists in this project (see
     * scripts/run_subscription_checks.php's doc comment for the same
     * situation with billing) — state transitions are evaluated
     * lazily, same "lazy evaluation" model as
     * GracePeriodService::checkAndApply(): called once per request
     * (TicketController::index(), the ticket list page) and equally
     * callable from a scheduled script
     * (scripts/run_ticket_auto_close.php), tenant-scoped either way so
     * a sweep can never touch another tenant's tickets.
     *
     * @return int number of tickets closed
     */
    public function processAutoCloseForTenant(int $tenantId, ?DateTimeImmutable $now = null): int
    {
        $now = $now ?? new DateTimeImmutable('now');
        $due = $this->ticketModel->findResolvedDueForAutoClose($tenantId, $now->format('Y-m-d H:i:s'));

        $closedCount = 0;
        foreach ($due as $ticket) {
            $ticketId = (int) $ticket['id'];

            $updated = $this->ticketModel->update($ticketId, $tenantId, ['status' => 'closed']);
            if (!$updated) {
                continue;
            }

            $this->auditLog->record(
                $tenantId,
                null,
                'Ticket Auto-Closed',
                'Ticket automatically closed after the configured auto-close period elapsed.',
                'ticket',
                $ticketId,
                null,
                ['previous_status' => $ticket['status'], 'new_status' => 'closed']
            );

            if ($ticket['assigned_to'] !== null) {
                $this->notificationModel->create(
                    $tenantId,
                    (int) $ticket['assigned_to'],
                    'ticket_auto_closed',
                    'Ticket auto-closed',
                    "Ticket #{$ticketId} ({$ticket['subject']}) was automatically closed after the resolution period elapsed."
                );
            }

            $closedCount++;
        }

        return $closedCount;
    }

    /**
     * Sprint 05, Module 3, Part 3 — resolution-workflow settings CRUD.
     * Same get-with-defaults / validate-then-save / audit shape as
     * BusinessHoursService::getBusinessHours()/saveBusinessHours() —
     * kept here rather than a new service class since it's ticket
     * workflow configuration, same as everything else in this file.
     */
    public function getResolutionSettings(int $tenantId): array
    {
        return ['success' => true, 'settings' => $this->resolutionSettingModel->getSettings($tenantId)];
    }

    /** @param array $data auto_close_enabled, auto_close_days, reopen_window_days */
    public function saveResolutionSettings(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $autoCloseDays = filter_var($data['auto_close_days'] ?? null, FILTER_VALIDATE_INT);
        if ($autoCloseDays === false || $autoCloseDays < 1) {
            return ['success' => false, 'message' => 'Auto-close period must be at least 1 day.'];
        }

        $reopenWindowDays = filter_var($data['reopen_window_days'] ?? null, FILTER_VALIDATE_INT);
        if ($reopenWindowDays === false || $reopenWindowDays < 0) {
            return ['success' => false, 'message' => 'Reopen window must be zero or more days.'];
        }

        $this->resolutionSettingModel->saveSettings($tenantId, [
            'auto_close_enabled' => !empty($data['auto_close_enabled']),
            'auto_close_days'    => $autoCloseDays,
            'reopen_window_days' => $reopenWindowDays,
        ]);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Ticket Resolution Settings Updated',
            'Auto-close: ' . (!empty($data['auto_close_enabled']) ? "enabled, {$autoCloseDays} day(s)" : 'disabled') . "; Reopen window: {$reopenWindowDays} day(s).",
            'ticket_resolution_settings',
            $tenantId,
            $ip
        );

        return $this->getResolutionSettings($tenantId);
    }

    /**
     * Sprint 05, Module 2, Part 3 — true when $data actually changes
     * the priority or category_id that findApplicablePolicy() keys
     * on, i.e. this update could move the ticket onto a different SLA
     * policy. Category is compared loosely (== ) since one side may
     * arrive as a numeric string from form input and the other as an
     * int/null from the DB row.
     */
    private function slaPolicyChanged(array $existing, array $data): bool
    {
        if (isset($data['priority']) && $data['priority'] !== $existing['priority']) {
            return true;
        }
        if (array_key_exists('category_id', $data) && $data['category_id'] != $existing['category_id']) {
            return true;
        }
        return false;
    }

    /**
     * Sprint 05, Module 2, Part 3 — Automatic Recalculation for a
     * priority/category change. Re-derives deadlines from the
     * ticket's original created_at against whichever SLA policy now
     * applies (same lookup calculateDeadlinesForTicket() already
     * uses), so a ticket escalated to "urgent" immediately gets
     * urgent's tighter deadlines instead of keeping the ones its
     * original priority produced.
     *
     * A ticket that has already finished its lifecycle (resolved/
     * closed) has historical deadlines, not active ones — left alone.
     * The Response deadline is likewise left alone once
     * first_responded_at is set, since that SLA was already satisfied
     * and moving its goalposts after the fact would be misleading.
     * Any business time already spent paused (sla_paused_minutes) is
     * credited back onto the recalculated resolution deadline, the
     * same way a resume already credits it back — otherwise a policy
     * change would silently erase time the ticket earned while
     * waiting on the requester.
     */
    private function recalculateSlaForPolicyChange(int $ticketId, int $tenantId, array $existing, array $data): void
    {
        if (in_array($existing['status'], ['resolved', 'closed'], true)) {
            return;
        }

        $priority   = $data['priority'] ?? $existing['priority'];
        $categoryId = array_key_exists('category_id', $data) ? $data['category_id'] : $existing['category_id'];
        $categoryId = $categoryId !== null ? (int) $categoryId : null;

        $deadlines = $this->slaCalculationService->calculateDeadlinesForTicket(
            $tenantId,
            $priority,
            $categoryId,
            new DateTimeImmutable($existing['created_at'])
        );

        $update = [];

        if (empty($existing['first_responded_at'])) {
            $update['first_response_deadline'] = $deadlines['first_response_deadline']?->format('Y-m-d H:i:s');
        }

        $resolutionDeadline = $deadlines['resolution_deadline'];
        $pausedMinutes = (int) ($existing['sla_paused_minutes'] ?? 0);
        if ($resolutionDeadline !== null && $pausedMinutes > 0) {
            $resolutionDeadline = $this->slaCalculationService->addBusinessMinutes($tenantId, $resolutionDeadline, $pausedMinutes);
        }
        $update['resolution_deadline'] = $resolutionDeadline?->format('Y-m-d H:i:s');

        $this->ticketModel->update($ticketId, $tenantId, $update);
    }

    public function addReply(int $ticketId, int $tenantId, string $body, bool $isInternal, int $actorId, ?string $ip): array
    {
        $ticket = $this->ticketModel->findByIdForTenant($ticketId, $tenantId);
        if ($ticket === null) {
            return ['success' => false, 'message' => 'Ticket not found.'];
        }
        if (trim($body) === '') {
            return ['success' => false, 'message' => 'Reply cannot be empty.'];
        }

        $messageId = $this->messageModel->create($tenantId, $ticketId, [
            'body'           => $body,
            'is_internal'    => $isInternal,
            'author_user_id' => $actorId,
        ]);

        // A public reply from an agent implicitly moves a ticket out of "open" into "pending" (awaiting requester),
        // matching standard helpdesk behavior — an internal note does not change status.
        if (!$isInternal && $ticket['status'] === 'open') {
            // Sprint 05, Module 2, Part 2 — this reply is also the
            // ticket's first response: satisfy the Response SLA and
            // pause the Resolution SLA in the same step (see
            // applySlaStatusTransition() and this file's class doc).
            $slaUpdate = [];
            if (empty($ticket['first_responded_at'])) {
                $slaUpdate['first_responded_at'] = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
            }
            if (!empty($slaUpdate)) {
                $this->ticketModel->update($ticketId, $tenantId, $slaUpdate);
            }
            $this->applySlaStatusTransition($ticketId, $tenantId, $ticket, 'pending');
            $this->ticketModel->update($ticketId, $tenantId, ['status' => 'pending']);
        }

        $this->auditLog->record(
            $tenantId,
            $actorId,
            $isInternal ? 'Internal Note Added' : 'Reply Sent',
            '',
            'ticket',
            $ticketId,
            $ip
        );

        // Sprint 05, Module 1, Part 2 — Outgoing Email Integration.
        // Internal notes never reach this — the gate is right here,
        // not buried inside sendReplyEmail(), so it's obvious from
        // reading addReply() alone that internal notes cannot email.
        if (!$isInternal) {
            $this->sendReplyEmail($tenantId, $ticket, $messageId, $body, $ip);
        }

        return ['success' => true, 'ticket' => $this->ticketModel->findByIdForTenant($ticketId, $tenantId), 'messages' => $this->messageModel->findByTicketId($ticketId, $tenantId)];
    }

    /**
     * Sprint 05, Module 1, Part 2 — sends a public reply to the
     * ticket's requester_email. Reuses the project's existing
     * "outgoing email" mechanism end to end: TenantBrandingService for
     * subject/body branding + reply-to, and an email_log insert —
     * exactly the same two steps TenantSuspensionService::logEmail()
     * and the other email_log writers already use. No SMTP/mail
     * library is introduced.
     *
     * Failure handling: the reply itself was already committed by the
     * caller before this runs, so any failure here (missing requester
     * email, a DB error writing email_log, branding lookup throwing)
     * is caught and recorded on the message via markEmailFailed()
     * rather than bubbling up — a reply must never be lost because its
     * email didn't go out.
     *
     * Duplicate prevention: $messageId is a brand-new row from
     * create() above, so it cannot already have an email_log entry —
     * this check only matters if addReply() is ever called again for
     * an existing message id in the future; email_log.ticket_message_id
     * is additionally UNIQUE at the database level (migration 013) as
     * a second line of defense.
     */
    private function sendReplyEmail(int $tenantId, array $ticket, int $messageId, string $body, ?string $ip): void
    {
        $recipientEmail = trim((string) ($ticket['requester_email'] ?? ''));
        if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            // Nothing to send to (e.g. a manually-created ticket with no
            // requester email on file). Not an error — just not
            // applicable — so the message keeps its default status.
            $this->auditLog->record(
                $tenantId,
                null,
                'Reply Email Skipped',
                'No valid requester email on file; the reply was saved but no email was sent.',
                'ticket',
                (int) $ticket['id'],
                $ip
            );
            return;
        }

        try {
            $alreadySent = $this->db->prepare(
                'SELECT 1 FROM email_log WHERE ticket_message_id = :ticket_message_id LIMIT 1'
            );
            $alreadySent->execute(['ticket_message_id' => $messageId]);
            if ($alreadySent->fetchColumn() !== false) {
                return; // Already logged for this exact reply — don't send twice.
            }

            $messageIdHeader = $this->buildMessageId((int) $ticket['id'], $messageId);
            $inReplyToHeader = $this->buildThreadRootMessageId((int) $ticket['id']);

            $subject = 'Re: ' . $ticket['subject'];
            $branded = $this->brandingService->applyBrandingToEmail($tenantId, $subject, $body);

            $stmt = $this->db->prepare(
                'INSERT INTO email_log
                    (tenant_id, ticket_id, ticket_message_id, recipient_email, subject, body, message_id, in_reply_to)
                 VALUES
                    (:tenant_id, :ticket_id, :ticket_message_id, :recipient_email, :subject, :body, :message_id, :in_reply_to)'
            );
            $stmt->execute([
                'tenant_id'          => $tenantId,
                'ticket_id'          => (int) $ticket['id'],
                'ticket_message_id'  => $messageId,
                'recipient_email'    => $recipientEmail,
                'subject'            => $branded['subject'],
                'body'               => $branded['body'],
                'message_id'         => $messageIdHeader,
                'in_reply_to'        => $inReplyToHeader,
            ]);

            $this->messageModel->markEmailSent($messageId, $tenantId, $messageIdHeader);
        } catch (Throwable $e) {
            error_log('Ticket reply email failed: ' . $e->getMessage());
            $this->messageModel->markEmailFailed($messageId, $tenantId);
            $this->auditLog->record(
                $tenantId,
                null,
                'Reply Email Failed',
                'The reply was saved, but sending the email to the requester failed.',
                'ticket',
                (int) $ticket['id'],
                $ip
            );
        }
    }

    /**
     * Sprint 05, Module 1, Part 2 — synthetic Message-ID for one
     * outgoing reply, unique per ticket message.
     */
    private function buildMessageId(int $ticketId, int $messageId): string
    {
        return sprintf('<ticket-%d-reply-%d@%s>', $ticketId, $messageId, self::THREADING_DOMAIN);
    }

    /**
     * Sprint 05, Module 1, Part 3 — resolves an inbound email's
     * In-Reply-To / References header(s) to the ticket they belong
     * to, by matching against the Message-ID values this system
     * itself generated and logged in Part 2 (email_log.message_id is
     * the exact reply's own ID; email_log.in_reply_to is that reply's
     * thread-root ID — see buildMessageId()/buildThreadRootMessageId()
     * and sendReplyEmail()). No new threading scheme is introduced;
     * this only reads back what Part 2 already writes.
     *
     * References can list multiple Message-IDs (the whole chain), so
     * every whitespace-separated token is tried. Tenant isolation is
     * enforced in the query itself — a header can only resolve to a
     * ticket belonging to $tenantId, never another tenant's.
     *
     * Malformed or unrecognized header values simply match nothing
     * and fall through to the caller's next threading strategy —
     * there is no separate "invalid Message-ID" error path needed.
     */
    private function findTicketIdByThreadingHeaders(int $tenantId, array $email): ?int
    {
        $raw = trim((string) ($email['in_reply_to'] ?? '') . ' ' . (string) ($email['references'] ?? ''));
        if ($raw === '') {
            return null;
        }

        $candidates = [];
        foreach (preg_split('/\s+/', $raw) as $token) {
            $token = trim($token, "<> \t\n\r");
            if ($token !== '') {
                $candidates[] = $token;
                $candidates[] = '<' . $token . '>';
            }
        }
        $candidates = array_values(array_unique($candidates));
        if (empty($candidates)) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($candidates), '?'));
        $stmt = $this->db->prepare(
            "SELECT ticket_id FROM email_log
             WHERE tenant_id = ? AND ticket_id IS NOT NULL
                AND (message_id IN ({$placeholders}) OR in_reply_to IN ({$placeholders}))
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute(array_merge([$tenantId], $candidates, $candidates));
        $row = $stmt->fetch();

        return $row ? (int) $row['ticket_id'] : null;
    }

    /**
     * Sprint 05, Module 1, Part 2 — the thread's anchor identifier.
     * Every reply on a given ticket carries the same In-Reply-To value
     * so a mail client (or a future inbound-parse handler matching on
     * References/In-Reply-To) can group the whole conversation as one
     * thread, the same way the subject+sender match already does for
     * inbound email in Ticket::findOpenBySubjectAndEmail().
     */
    private function buildThreadRootMessageId(int $ticketId): string
    {
        return sprintf('<ticket-%d@%s>', $ticketId, self::THREADING_DOMAIN);
    }

    public function deleteTicket(int $ticketId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->ticketModel->findByIdForTenant($ticketId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Ticket not found.'];
        }

        $this->ticketModel->delete($ticketId, $tenantId);

        $this->auditLog->record($tenantId, $actorId, 'Ticket Deleted', "Ticket \"{$existing['subject']}\" deleted.", 'ticket', $ticketId, $ip);

        return ['success' => true];
    }

    private function validateEmail(array $email): ?string
    {
        if (empty(trim((string) ($email['from_email'] ?? ''))) || !filter_var($email['from_email'], FILTER_VALIDATE_EMAIL)) {
            return 'A valid sender email is required.';
        }
        if (empty(trim((string) ($email['subject'] ?? '')))) {
            return 'Email subject is required.';
        }
        // Sprint 05, Module 1, Part 3 — an inbound message (original or
        // threaded reply) with no body has nothing to append to the
        // conversation; reject it the same way an empty agent reply is
        // already rejected in addReply() above.
        if (empty(trim((string) ($email['body'] ?? '')))) {
            return 'Email body cannot be empty.';
        }
        return null;
    }

    private function validateManual(array $data): ?string
    {
        if (empty(trim((string) ($data['subject'] ?? '')))) {
            return 'Subject is required.';
        }
        if (!empty($data['requester_email']) && !filter_var($data['requester_email'], FILTER_VALIDATE_EMAIL)) {
            return 'Requester email must be a valid email address.';
        }
        return null;
    }
}
