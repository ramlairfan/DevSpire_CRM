<?php
/**
 * controllers/TicketController.php
 *
 * Sprint 04 — Inbound Email-to-Ticket Engine & Ticket Categorization/
 * Priority System.
 *
 * inboundEmail() is the one PUBLIC action (no session) — an inbound-
 * parse webhook (Postmark/Mailgun/SendGrid) POSTs here. Each provider
 * uses different field names for the same data, so normalizeEmailPayload()
 * adapts whichever shape arrives into the {from_email, from_name,
 * subject, body} contract TicketService::captureFromEmail() expects,
 * rather than forcing the tenant to pick one provider's exact schema.
 * Everything else requires the standard Auth+Tenant+Plan('crm') guard,
 * same as every other CRM controller.
 *
 * Sprint 05, Module 1, Part 3 — Inbound Email-to-Thread Append.
 * normalizeEmailPayload() also extracts each provider's Message-ID/
 * In-Reply-To/References header shape (message_id, in_reply_to,
 * references) so TicketService::captureFromEmail() can thread a reply
 * onto its exact ticket via findTicketIdByThreadingHeaders(). No new
 * endpoint, provider integration, or ticket-creation path is added —
 * this is the same webhook and the same normalize→capture contract,
 * with three more optional keys.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Validator.php';
require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../services/TicketService.php';
require_once __DIR__ . '/../services/TicketRoutingService.php';
require_once __DIR__ . '/../services/TicketCategoryService.php';
require_once __DIR__ . '/../services/SlaPolicyService.php';
require_once __DIR__ . '/../services/BusinessHoursService.php';
require_once __DIR__ . '/../services/SlaReportService.php';

class TicketController
{
    private TicketService $ticketService;
    private TicketRoutingService $routingService;
    private TicketCategoryService $categoryService;
    private SlaPolicyService $slaPolicyService;
    private BusinessHoursService $businessHoursService;
    private SlaReportService $slaReportService;
    private Tenant $tenantModel;

    public function __construct()
    {
        $db = getDbConnection();
        $this->ticketService        = new TicketService($db);
        $this->routingService       = new TicketRoutingService($db);
        $this->categoryService      = new TicketCategoryService($db);
        $this->slaPolicyService     = new SlaPolicyService($db);
        // Sprint 05, Module 2, Part 2 — Business Hours & SLA Countdown Engine.
        $this->businessHoursService = new BusinessHoursService($db);
        // Sprint 05, Module 2, Part 4 — SLA Compliance Reporting.
        $this->slaReportService     = new SlaReportService($db);
        $this->tenantModel          = new Tenant($db);
    }

    // -----------------------------------------------------------------
    // Public inbound-email webhook — the Email-to-Ticket Engine's front door
    // -----------------------------------------------------------------

    /**
     * POST /routes/tickets.php?action=inbound-email&tenant_key=XXXX
     * The tenant_key can arrive as a query param (how you'd configure
     * most inbound-parse providers' target URL) or a tenant_key body
     * field — both are checked. No CSRF check (no session exists here);
     * the tenant_key itself is what authorizes the request.
     */
    public function inboundEmail(): void
    {
        header('Content-Type: application/json');

        $raw   = file_get_contents('php://input');
        $json  = json_decode($raw, true);
        $input = is_array($json) ? $json : $_POST;

        $tenantKey = trim((string) ($_GET['tenant_key'] ?? $input['tenant_key'] ?? ''));
        if ($tenantKey === '') {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'A valid tenant_key is required.']);
            return;
        }

        $tenant = $this->tenantModel->findByTicketApiKey($tenantKey);
        if ($tenant === null) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Invalid tenant_key.']);
            return;
        }
        if ($tenant['status'] === 'suspended') {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'This organization\'s account is currently suspended.']);
            return;
        }

        $email = $this->normalizeEmailPayload($input);

        $result = $this->ticketService->captureFromEmail((int) $tenant['id'], $email, $this->clientIp());
        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    /**
     * Normalizes Postmark / Mailgun / SendGrid inbound-parse payload
     * shapes (they each name the same four fields differently) into
     * {from_email, from_name, subject, body}. Falls back through each
     * provider's known field names in order; if none match, the
     * generic from_email/subject/body keys are used as-is so a
     * hand-rolled integration (or this app's own capture form) still
     * works without adapting to any specific provider.
     */
    private function normalizeEmailPayload(array $input): array
    {
        // Postmark: FromFull.Email / FromFull.Name, Subject, TextBody
        // Mailgun:  sender / from (display "Name <email>"), subject, body-plain
        // SendGrid: from ("Name <email>"), subject, text

        $fromEmail = $input['from_email']
            ?? ($input['FromFull']['Email'] ?? null)
            ?? $input['sender']
            ?? null;

        $fromName = $input['from_name']
            ?? ($input['FromFull']['Name'] ?? null)
            ?? null;

        // Mailgun/SendGrid style: "Jane Doe <jane@example.com>"
        if ($fromEmail === null && !empty($input['from'])) {
            if (preg_match('/^(.*)<(.+@.+)>$/', trim((string) $input['from']), $matches)) {
                $fromName  = $fromName ?? trim($matches[1], " \t\"");
                $fromEmail = trim($matches[2]);
            } else {
                $fromEmail = trim((string) $input['from']);
            }
        }

        $subject = $input['subject'] ?? $input['Subject'] ?? '';

        $body = $input['body']
            ?? $input['TextBody']
            ?? $input['body-plain']
            ?? $input['text']
            ?? $input['stripped-text']
            ?? '';

        $threading = $this->extractThreadingHeaders($input);

        return [
            'from_email'  => trim((string) $fromEmail),
            'from_name'   => $fromName !== null ? trim((string) $fromName) : null,
            'subject'     => trim((string) $subject),
            'body'        => trim((string) $body),
            'message_id'  => $threading['message_id'],
            'in_reply_to' => $threading['in_reply_to'],
            'references'  => $threading['references'],
        ];
    }

    /**
     * Sprint 05, Module 1, Part 3 — pulls Message-ID / In-Reply-To /
     * References out of whichever shape the provider sent them in:
     *
     *   - Mailgun: top-level "Message-Id" / "In-Reply-To" / "References" fields.
     *   - Postmark: a "Headers" array of {Name, Value} pairs.
     *   - SendGrid: a single raw "headers" text block (one header per line).
     *   - Generic/hand-rolled: lowercase message_id / in_reply_to / references.
     *
     * Returns null for any value not present — captureFromEmail()'s
     * threading lookup already treats "no header" as "no match" and
     * falls back to the existing subject+sender match, so nothing
     * further needs to be validated here.
     */
    private function extractThreadingHeaders(array $input): array
    {
        $messageId  = $input['message_id'] ?? $input['Message-Id'] ?? $input['Message-ID'] ?? null;
        $inReplyTo  = $input['in_reply_to'] ?? $input['In-Reply-To'] ?? null;
        $references = $input['references'] ?? $input['References'] ?? null;

        // Postmark inbound-parse: headers arrive as a Headers array
        // rather than top-level fields.
        if (is_array($input['Headers'] ?? null)) {
            foreach ($input['Headers'] as $header) {
                $name  = strtolower((string) ($header['Name'] ?? ''));
                $value = $header['Value'] ?? null;
                if ($value === null || $value === '') {
                    continue;
                }
                if ($messageId === null && $name === 'message-id') {
                    $messageId = $value;
                }
                if ($inReplyTo === null && $name === 'in-reply-to') {
                    $inReplyTo = $value;
                }
                if ($references === null && $name === 'references') {
                    $references = $value;
                }
            }
        }

        // SendGrid inbound-parse: raw header block as one "headers" string.
        if (is_string($input['headers'] ?? null)) {
            if ($messageId === null && preg_match('/^Message-ID:\s*(.+)$/mi', $input['headers'], $m)) {
                $messageId = trim($m[1]);
            }
            if ($inReplyTo === null && preg_match('/^In-Reply-To:\s*(.+)$/mi', $input['headers'], $m)) {
                $inReplyTo = trim($m[1]);
            }
            if ($references === null && preg_match('/^References:\s*(.+)$/mi', $input['headers'], $m)) {
                $references = trim($m[1]);
            }
        }

        return [
            'message_id'  => $messageId !== null ? trim((string) $messageId) : null,
            'in_reply_to' => $inReplyTo !== null ? trim((string) $inReplyTo) : null,
            'references'  => $references !== null ? trim((string) $references) : null,
        ];
    }

    // -----------------------------------------------------------------
    // Authenticated ticket CRUD
    // -----------------------------------------------------------------

    public function create(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $errors = $this->validate($input);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->ticketService->createManual((int) Session::tenantId(), $this->extractFields($input), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    public function index(): void
    {
        header('Content-Type: application/json');

        // Sprint 05, Module 3, Part 3 — Auto-Close Workflow. Lazy
        // evaluation on the ticket list page load, same pattern as
        // GracePeriodService::checkAndApply() in BillingController::
        // dashboard() — also independently runnable from
        // scripts/run_ticket_auto_close.php for tenants that don't
        // log in around the deadline.
        $this->ticketService->processAutoCloseForTenant((int) Session::tenantId());

        $page       = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $perPage    = filter_var($_GET['per_page'] ?? 25, FILTER_VALIDATE_INT) ?: 25;
        $search     = isset($_GET['search']) ? trim((string) $_GET['search']) : null;
        $status     = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
        $priority   = isset($_GET['priority']) ? trim((string) $_GET['priority']) : null;
        $categoryId = isset($_GET['category_id']) ? $this->requireIntParam($_GET['category_id']) : null;
        $assignedTo = isset($_GET['assigned_to']) ? $this->requireIntParam($_GET['assigned_to']) : null;

        $result = $this->ticketService->listTickets((int) Session::tenantId(), (int) $page, (int) $perPage, $search, $status, $priority, $categoryId, $assignedTo);
        http_response_code(200);
        echo json_encode($result);
    }

    public function show(): void
    {
        header('Content-Type: application/json');

        $ticketId = $this->requireIntParam($_GET['id'] ?? null);
        if ($ticketId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid ticket id is required.']);
            return;
        }

        $result = $this->ticketService->getTicket($ticketId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    public function timeline(): void
    {
        header('Content-Type: application/json');

        $ticketId = $this->requireIntParam($_GET['id'] ?? null);
        if ($ticketId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid ticket id is required.']);
            return;
        }

        $result = $this->ticketService->getTicketTimeline($ticketId, (int) Session::tenantId());
        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    public function update(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $ticketId = $this->requireIntParam($input['id'] ?? null);
        if ($ticketId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid ticket id is required.']);
            return;
        }

        $errors = $this->validate($input, partial: true);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->ticketService->updateTicket($ticketId, (int) Session::tenantId(), $this->extractFields($input, partial: true), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Ticket not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /**
     * Sprint 05, Module 3, Part 1 — Ticket Reassignment Foundation.
     * POST ?action=reassign-ticket. Body: id, assigned_to, reason.
     * Thin wrapper — all validation/history/notification logic lives
     * in TicketService::reassignTicket().
     */
    public function reassign(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $ticketId = $this->requireIntParam($input['id'] ?? null);
        if ($ticketId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid ticket id is required.']);
            return;
        }

        $newAssignedTo = $this->requireIntParam($input['assigned_to'] ?? null);
        if ($newAssignedTo === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A new assignee is required.']);
            return;
        }

        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ($reason === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A reassignment reason is required.']);
            return;
        }

        $result = $this->ticketService->reassignTicket($ticketId, (int) Session::tenantId(), $newAssignedTo, $reason, (int) Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Ticket not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /**
     * Sprint 05, Module 3, Part 2 — Ticket Escalation Foundation.
     * POST ?action=escalate-ticket. Body: id, reason, assigned_to (optional).
     * Thin wrapper — all validation/history/notification logic lives
     * in TicketService::escalateTicket(), same shape as reassign() above.
     */
    public function escalate(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $ticketId = $this->requireIntParam($input['id'] ?? null);
        if ($ticketId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid ticket id is required.']);
            return;
        }

        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ($reason === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'An escalation reason is required.']);
            return;
        }

        // Reassignment during escalation is optional — omitted/blank
        // means "escalate in place" (see Part 2 spec §3).
        $newAssignedTo = null;
        if (isset($input['assigned_to']) && $input['assigned_to'] !== '' && $input['assigned_to'] !== null) {
            $newAssignedTo = $this->requireIntParam($input['assigned_to']);
            if ($newAssignedTo === null) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Invalid assignee selected.']);
                return;
            }
        }

        $result = $this->ticketService->escalateTicket($ticketId, (int) Session::tenantId(), $reason, (int) Session::userId(), $this->clientIp(), $newAssignedTo);
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Ticket not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /**
     * Sprint 05, Module 3, Part 3 — Customer Reopen Window.
     * POST ?action=reopen-ticket. Body: id.
     * In-app entry point for an agent reopening a resolved ticket on
     * a customer's behalf; the inbound-email entry point (a reply
     * threading onto a resolved ticket) calls
     * TicketService::reopenTicket() directly from captureFromEmail() —
     * both share the exact same window-validated logic.
     */
    public function reopen(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $ticketId = $this->requireIntParam($input['id'] ?? null);
        if ($ticketId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid ticket id is required.']);
            return;
        }

        $result = $this->ticketService->reopenTicket($ticketId, (int) Session::tenantId(), (int) Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Ticket not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /**
     * Sprint 05, Module 3, Part 3 — Ticket Resolution Workflow settings.
     * GET ?action=get-resolution-settings.
     */
    public function getResolutionSettings(): void
    {
        header('Content-Type: application/json');
        echo json_encode($this->ticketService->getResolutionSettings((int) Session::tenantId()));
    }

    /**
     * POST ?action=save-resolution-settings. Body: auto_close_enabled,
     * auto_close_days, reopen_window_days.
     */
    public function saveResolutionSettings(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $result = $this->ticketService->saveResolutionSettings((int) Session::tenantId(), $input, (int) Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : 422);
        echo json_encode($result);
    }

    public function delete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $ticketId = $this->requireIntParam($input['id'] ?? null);
        if ($ticketId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid ticket id is required.']);
            return;
        }

        $result = $this->ticketService->deleteTicket($ticketId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Ticket not found.' ? 404 : 400));
        echo json_encode($result);
    }

    /** POST ?action=reply-ticket — Body: { id, body, is_internal } */
    public function reply(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }

        $ticketId = $this->requireIntParam($input['id'] ?? null);
        if ($ticketId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid ticket id is required.']);
            return;
        }

        $body       = trim((string) ($input['body'] ?? ''));
        $isInternal = filter_var($input['is_internal'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $result = $this->ticketService->addReply($ticketId, (int) Session::tenantId(), $body, $isInternal, (int) Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Ticket not found.' ? 404 : 422));
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // Categories CRUD (Tenant Admin / Manager)
    // -----------------------------------------------------------------

    public function listCategories(): void
    {
        header('Content-Type: application/json');
        echo json_encode($this->categoryService->listCategories((int) Session::tenantId()));
    }

    public function createCategory(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $result = $this->categoryService->createCategory((int) Session::tenantId(), [
            'category_name' => trim((string) ($input['category_name'] ?? '')),
            'color'         => trim((string) ($input['color'] ?? '#0e7c86')),
        ], Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    public function updateCategory(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $categoryId = $this->requireIntParam($input['id'] ?? null);
        if ($categoryId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid category id is required.']);
            return;
        }
        $data = [];
        if (isset($input['category_name'])) $data['category_name'] = trim((string) $input['category_name']);
        if (isset($input['color'])) $data['color'] = trim((string) $input['color']);

        $result = $this->categoryService->updateCategory($categoryId, (int) Session::tenantId(), $data, Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Category not found.' ? 404 : 422));
        echo json_encode($result);
    }

    public function deleteCategory(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $categoryId = $this->requireIntParam($input['id'] ?? null);
        if ($categoryId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid category id is required.']);
            return;
        }
        $result = $this->categoryService->deleteCategory($categoryId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Category not found.' ? 404 : 409));
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // Routing rules CRUD + webhook key (Tenant Admin / Manager)
    // -----------------------------------------------------------------

    public function listRoutingRules(): void
    {
        header('Content-Type: application/json');
        echo json_encode($this->routingService->listRules((int) Session::tenantId()));
    }

    public function createRoutingRule(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $result = $this->routingService->createRule((int) Session::tenantId(), $this->extractRuleFields($input), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    public function updateRoutingRule(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $ruleId = $this->requireIntParam($input['id'] ?? null);
        if ($ruleId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid rule id is required.']);
            return;
        }
        $result = $this->routingService->updateRule($ruleId, (int) Session::tenantId(), $this->extractRuleFields($input), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Routing rule not found.' ? 404 : 422));
        echo json_encode($result);
    }

    public function deleteRoutingRule(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $ruleId = $this->requireIntParam($input['id'] ?? null);
        if ($ruleId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid rule id is required.']);
            return;
        }
        $result = $this->routingService->deleteRule($ruleId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Routing rule not found.' ? 404 : 400));
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // SLA Policies CRUD (Tenant Admin / Manager)
    // Sprint 05, Module 2, Part 1 — SLA Policy Foundation.
    // -----------------------------------------------------------------

    public function listSlaPolicies(): void
    {
        header('Content-Type: application/json');
        echo json_encode($this->slaPolicyService->listPolicies((int) Session::tenantId()));
    }

    public function createSlaPolicy(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $result = $this->slaPolicyService->createPolicy((int) Session::tenantId(), $this->extractSlaPolicyFields($input), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    public function updateSlaPolicy(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $policyId = $this->requireIntParam($input['id'] ?? null);
        if ($policyId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid SLA policy id is required.']);
            return;
        }
        $result = $this->slaPolicyService->updatePolicy($policyId, (int) Session::tenantId(), $this->extractSlaPolicyFields($input, true), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'SLA policy not found.' ? 404 : 422));
        echo json_encode($result);
    }

    public function deleteSlaPolicy(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $policyId = $this->requireIntParam($input['id'] ?? null);
        if ($policyId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid SLA policy id is required.']);
            return;
        }
        $result = $this->slaPolicyService->deletePolicy($policyId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'SLA policy not found.' ? 404 : 409));
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // Business Hours & Holidays (Tenant Admin / Manager)
    // Sprint 05, Module 2, Part 2 — Business Hours & SLA Countdown Engine.
    // -----------------------------------------------------------------

    public function getBusinessHours(): void
    {
        header('Content-Type: application/json');
        echo json_encode($this->businessHoursService->getBusinessHours((int) Session::tenantId()));
    }

    public function saveBusinessHours(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $result = $this->businessHoursService->saveBusinessHours(
            (int) Session::tenantId(),
            $this->extractBusinessHoursFields($input),
            Session::userId(),
            $this->clientIp()
        );
        http_response_code($result['success'] ? 200 : 422);
        echo json_encode($result);
    }

    public function listHolidays(): void
    {
        header('Content-Type: application/json');
        echo json_encode($this->businessHoursService->listHolidays((int) Session::tenantId()));
    }

    public function createHoliday(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $result = $this->businessHoursService->createHoliday((int) Session::tenantId(), $this->extractHolidayFields($input), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 201 : 422);
        echo json_encode($result);
    }

    public function updateHoliday(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $holidayId = $this->requireIntParam($input['id'] ?? null);
        if ($holidayId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid holiday id is required.']);
            return;
        }
        $result = $this->businessHoursService->updateHoliday($holidayId, (int) Session::tenantId(), $this->extractHolidayFields($input, true), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Holiday not found.' ? 404 : 422));
        echo json_encode($result);
    }

    public function deleteHoliday(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $holidayId = $this->requireIntParam($input['id'] ?? null);
        if ($holidayId === null) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A valid holiday id is required.']);
            return;
        }
        $result = $this->businessHoursService->deleteHoliday($holidayId, (int) Session::tenantId(), Session::userId(), $this->clientIp());
        http_response_code($result['success'] ? 200 : ($result['message'] === 'Holiday not found.' ? 404 : 409));
        echo json_encode($result);
    }

    // -----------------------------------------------------------------
    // SLA Compliance Reporting (Tenant Admin / Manager)
    // Sprint 05, Module 2, Part 4.
    // -----------------------------------------------------------------

    /** GET ?action=get-sla-compliance-report — Query: period=today|this_week|this_month|custom, from, to (custom only) */
    public function complianceReport(): void
    {
        header('Content-Type: application/json');
        [$from, $to] = $this->resolveReportDateRange();
        $result = $this->slaReportService->getComplianceReport((int) Session::tenantId(), $from, $to);
        echo json_encode(['success' => true, 'report' => $result]);
    }

    /** GET ?action=get-agent-performance-report — same query params as complianceReport() */
    public function agentPerformanceReport(): void
    {
        header('Content-Type: application/json');
        [$from, $to] = $this->resolveReportDateRange();
        $result = $this->slaReportService->getAgentPerformanceReport((int) Session::tenantId(), $from, $to);
        echo json_encode(['success' => true, 'agents' => $result]);
    }

    /**
     * GET ?action=export-sla-report — same query params, streams the
     * compliance summary + agent breakdown as a single CSV download.
     * Native fputcsv() — no export library exists in this project to
     * reuse, and none is introduced solely for this.
     */
    public function exportSlaReport(): void
    {
        [$from, $to] = $this->resolveReportDateRange();
        $tenantId = (int) Session::tenantId();
        $summary  = $this->slaReportService->getComplianceReport($tenantId, $from, $to);
        $agents   = $this->slaReportService->getAgentPerformanceReport($tenantId, $from, $to);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sla-compliance-report.csv"');

        $out = fopen('php://output', 'w');

        fputcsv($out, ['SLA Compliance Summary']);
        fputcsv($out, ['Total Tickets', 'Evaluated Tickets', 'Within SLA', 'Outside SLA', 'Compliance %', 'Breach %', 'Avg First Response (min)', 'Avg Resolution (min)']);
        fputcsv($out, [
            $summary['total_tickets'],
            $summary['evaluated_tickets'],
            $summary['tickets_within_sla'],
            $summary['tickets_outside_sla'],
            $summary['compliance_percent'] ?? '',
            $summary['breach_percent'] ?? '',
            $summary['avg_first_response_minutes'] ?? '',
            $summary['avg_resolution_minutes'] ?? '',
        ]);

        fputcsv($out, []);
        fputcsv($out, ['Agent Performance']);
        fputcsv($out, ['Agent', 'Tickets Assigned', 'Tickets Resolved', 'SLA Met', 'SLA Breached', 'Avg First Response (min)', 'Avg Resolution (min)']);
        foreach ($agents as $agent) {
            fputcsv($out, [
                $agent['agent_name'],
                $agent['tickets_assigned'],
                $agent['tickets_resolved'],
                $agent['sla_met'],
                $agent['sla_breached'],
                $agent['avg_first_response_minutes'] ?? '',
                $agent['avg_resolution_minutes'] ?? '',
            ]);
        }

        fclose($out);
    }

    // -----------------------------------------------------------------
    // SLA Dashboard & Monitoring (Tenant Admin / Manager)
    // Sprint 05, Module 2, Part 5. Thin JSON endpoints over
    // SlaReportService's dashboard aggregation — no SLA math lives
    // here, same division of responsibility as the Reporting endpoints
    // above.
    // -----------------------------------------------------------------

    /** GET ?action=get-sla-dashboard-summary — Query: agent, priority, category_id, from, to (all optional filters). */
    public function dashboardSummary(): void
    {
        header('Content-Type: application/json');
        $result = $this->slaReportService->getDashboardSummary((int) Session::tenantId(), $this->resolveDashboardFilters());
        echo json_encode(['success' => true, 'summary' => $result]);
    }

    /** GET ?action=get-near-breach-tickets — same query params as dashboardSummary() */
    public function nearBreachTickets(): void
    {
        header('Content-Type: application/json');
        $result = $this->slaReportService->getNearBreachTickets((int) Session::tenantId(), $this->resolveDashboardFilters());
        echo json_encode(['success' => true, 'tickets' => $result]);
    }

    /** GET ?action=get-breached-tickets — same query params as dashboardSummary() */
    public function breachedTickets(): void
    {
        header('Content-Type: application/json');
        $result = $this->slaReportService->getBreachedTickets((int) Session::tenantId(), $this->resolveDashboardFilters());
        echo json_encode(['success' => true, 'tickets' => $result]);
    }

    /**
     * Parses the Dashboard's filter bar: agent (assigned_to), priority,
     * category_id, and an unbounded from/to date range (plain 'Y-m-d'
     * query params — unlike the Reports page's named-period selector,
     * the dashboard's Date Range filter is always custom, so this
     * reuses parseReportBoundaryDate() directly rather than
     * resolveReportDateRange()'s period switch).
     *
     * @return array{priority: ?string, category_id: ?int, assigned_to: ?int, from: ?string, to: ?string}
     */
    private function resolveDashboardFilters(): array
    {
        $priority = (string) ($_GET['priority'] ?? '');
        return [
            'priority'    => $priority !== '' ? $priority : null,
            'category_id' => $this->requireIntParam($_GET['category_id'] ?? null),
            'assigned_to' => $this->requireIntParam($_GET['agent'] ?? null),
            'from'        => $this->parseReportBoundaryDate($_GET['from'] ?? null, '00:00:00'),
            'to'          => $this->parseReportBoundaryDate($_GET['to'] ?? null, '23:59:59'),
        ];
    }

    /**
     * Resolves the Reports page's period filter into a [from, to]
     * pair of 'Y-m-d H:i:s' strings (either may be null = unbounded).
     * Query params: period=today|this_week|this_month|custom (default
     * this_month), and from/to (Y-m-d) when period=custom. Malformed
     * custom dates are treated as absent rather than throwing, so a
     * bad query param degrades to an unbounded report instead of a
     * 500.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveReportDateRange(): array
    {
        $period = (string) ($_GET['period'] ?? 'this_month');
        $now    = new DateTimeImmutable('now');

        switch ($period) {
            case 'today':
                return [$now->setTime(0, 0, 0)->format('Y-m-d H:i:s'), $now->setTime(23, 59, 59)->format('Y-m-d H:i:s')];

            case 'this_week':
                return [
                    $now->modify('monday this week')->setTime(0, 0, 0)->format('Y-m-d H:i:s'),
                    $now->modify('sunday this week')->setTime(23, 59, 59)->format('Y-m-d H:i:s'),
                ];

            case 'custom':
                $from = $this->parseReportBoundaryDate($_GET['from'] ?? null, '00:00:00');
                $to   = $this->parseReportBoundaryDate($_GET['to'] ?? null, '23:59:59');
                return [$from, $to];

            case 'this_month':
            default:
                return [
                    $now->modify('first day of this month')->setTime(0, 0, 0)->format('Y-m-d H:i:s'),
                    $now->modify('last day of this month')->setTime(23, 59, 59)->format('Y-m-d H:i:s'),
                ];
        }
    }

    /** Strict Y-m-d parse for a custom-range query param; returns null (unbounded) rather than throwing on anything malformed. */
    private function parseReportBoundaryDate(mixed $value, string $time): ?string
    {
        $value = trim((string) ($value ?? ''));
        if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value . ' ' . $time))->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return null;
        }
    }

    private function extractBusinessHoursFields(array $input): array
    {
        $days = $input['working_days'] ?? [];
        if (!is_array($days)) {
            $days = [];
        }

        return [
            'is_enabled'          => filter_var($input['is_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'opening_time'        => trim((string) ($input['opening_time'] ?? '')),
            'closing_time'        => trim((string) ($input['closing_time'] ?? '')),
            'lunch_break_enabled' => filter_var($input['lunch_break_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'lunch_start_time'    => ($input['lunch_start_time'] ?? '') === '' ? null : trim((string) $input['lunch_start_time']),
            'lunch_end_time'      => ($input['lunch_end_time'] ?? '') === '' ? null : trim((string) $input['lunch_end_time']),
            'working_days'        => array_map('intval', $days),
        ];
    }

    /** @param bool $partial true for update — only keys actually present in $input are included. */
    private function extractHolidayFields(array $input, bool $partial = false): array
    {
        $data = [];
        if (!$partial || array_key_exists('holiday_name', $input)) {
            $data['holiday_name'] = trim((string) ($input['holiday_name'] ?? ''));
        }
        if (!$partial || array_key_exists('holiday_date', $input)) {
            $data['holiday_date'] = trim((string) ($input['holiday_date'] ?? ''));
        }
        if (!$partial || array_key_exists('description', $input)) {
            $description = trim((string) ($input['description'] ?? ''));
            $data['description'] = $description === '' ? null : $description;
        }
        return $data;
    }

    /**
     * @param bool $partial true for update — only keys actually present
     *                       in $input are included, so update() only
     *                       overwrites fields the caller actually sent.
     */
    private function extractSlaPolicyFields(array $input, bool $partial = false): array
    {
        $data = [];

        if (!$partial || array_key_exists('priority', $input)) {
            $data['priority'] = trim((string) ($input['priority'] ?? ''));
        }
        if (!$partial || array_key_exists('category_id', $input)) {
            $data['category_id'] = ($input['category_id'] ?? '') === '' || ($input['category_id'] ?? null) === null
                ? null
                : (int) $input['category_id'];
        }
        if (!$partial || array_key_exists('first_response_time_minutes', $input)) {
            $data['first_response_time_minutes'] = $input['first_response_time_minutes'] ?? null;
        }
        if (!$partial || array_key_exists('resolution_time_minutes', $input)) {
            $data['resolution_time_minutes'] = $input['resolution_time_minutes'] ?? null;
        }
        if (array_key_exists('is_active', $input)) {
            $data['is_active'] = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        return $data;
    }

    public function getApiKey(): void
    {
        header('Content-Type: application/json');
        $tenant = $this->tenantModel->findById((int) Session::tenantId());
        echo json_encode(['success' => true, 'ticket_api_key' => $tenant['ticket_api_key'] ?? null]);
    }

    public function regenerateApiKey(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();
        if (!$this->checkCsrf($input)) {
            return;
        }
        $newKey = $this->tenantModel->regenerateTicketApiKey((int) Session::tenantId());
        echo json_encode(['success' => true, 'ticket_api_key' => $newKey]);
    }

    // -----------------------------------------------------------------
    // Page renderers
    // -----------------------------------------------------------------

    public function listPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/tickets/list.php';
    }

    public function createPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/tickets/create.php';
    }

    public function viewPage(): void
    {
        $ticketId = $this->requireIntParam($_GET['id'] ?? null);
        if ($ticketId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/tickets/not_found.php';
            return;
        }

        $result = $this->ticketService->getTicket($ticketId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/tickets/not_found.php';
            return;
        }

        $ticket    = $result['ticket'];
        $messages  = $result['messages'];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/tickets/view.php';
    }

    public function editPage(): void
    {
        $ticketId = $this->requireIntParam($_GET['id'] ?? null);
        if ($ticketId === null) {
            http_response_code(404);
            require __DIR__ . '/../views/tickets/not_found.php';
            return;
        }

        $result = $this->ticketService->getTicket($ticketId, (int) Session::tenantId());
        if (!$result['success']) {
            http_response_code(404);
            require __DIR__ . '/../views/tickets/not_found.php';
            return;
        }

        $ticket    = $result['ticket'];
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/tickets/edit.php';
    }

    public function routingSettingsPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/tickets/routing.php';
    }

    /** Sprint 05, Module 2, Part 4 — SLA Compliance Reporting page shell; data is loaded client-side via the report endpoints above. */
    public function reportsPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/tickets/reports.php';
    }

    /** Sprint 05, Module 2, Part 5 — SLA Dashboard page shell; data is loaded/refreshed client-side via the dashboard endpoints above. */
    public function dashboardPage(): void
    {
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/tickets/sla-dashboard.php';
    }

    private function readJsonOrPostInput(): array
    {
        $raw  = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }

    private function checkCsrf(array $input): bool
    {
        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return false;
        }
        return true;
    }

    private function clientIp(): ?string
    {
        return $_SERVER['REMOTE_ADDR'] ?? null;
    }

    private function requireIntParam($value): ?int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT);
        return ($result === false || $result === null || $result < 1) ? null : (int) $result;
    }

    private function extractFields(array $input, bool $partial = false): array
    {
        $data = [];
        foreach (['subject', 'description', 'status', 'priority', 'requester_name', 'requester_email'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $data[$field] = is_string($value) ? trim($value) : $value;
            }
        }
        foreach (['category_id', 'account_id', 'contact_id', 'assigned_to'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $input[$field] === null || $input[$field] === '' ? null : (int) $input[$field];
            }
        }
        return $data;
    }

    private function extractRuleFields(array $input): array
    {
        $data = [];
        foreach (['rule_name', 'match_field', 'match_value', 'set_priority'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = trim((string) $input[$field]);
                $data[$field] = $value === '' ? null : $value;
            }
        }
        foreach (['set_category_id', 'assign_to_user_id', 'priority'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = $input[$field] === null || $input[$field] === '' ? null : (int) $input[$field];
            }
        }
        if (array_key_exists('is_active', $input)) {
            $data['is_active'] = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN);
        }
        return $data;
    }

    private function validate(array $input, bool $partial = false): array
    {
        $errors = [];

        if (!$partial || array_key_exists('subject', $input)) {
            $error = Validator::required($input['subject'] ?? null, 'Subject', 2);
            if ($error) {
                $errors['subject'] = $error;
            }
        }
        $error = Validator::optionalMaxLength($input['subject'] ?? null, 'Subject', 200);
        if ($error) {
            $errors['subject'] = $error;
        }

        $error = Validator::optionalEmail($input['requester_email'] ?? null, 'Requester email');
        if ($error) {
            $errors['requester_email'] = $error;
        }

        if (isset($input['status']) && !in_array($input['status'], ['open', 'pending', 'resolved', 'closed'], true)) {
            $errors['status'] = 'Invalid status.';
        }
        if (isset($input['priority']) && !in_array($input['priority'], ['low', 'medium', 'high', 'urgent'], true)) {
            $errors['priority'] = 'Invalid priority.';
        }

        return $errors;
    }
}
