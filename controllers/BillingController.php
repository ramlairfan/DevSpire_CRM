<?php
/**
 * controllers/BillingController.php
 *
 * Billing Dashboard, plan upgrade/downgrade, invoices, and payment
 * history. Every lookup is scoped by Session::tenantId() / Session::userId()
 * — never a client-supplied id — matching DashboardController and
 * TenantController's existing conventions. Billing pages stay reachable
 * even when a subscription is in grace/suspended, since that's exactly
 * when a tenant needs to pay or change plans.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Plan.php';
require_once __DIR__ . '/../models/Subscription.php';
require_once __DIR__ . '/../services/BillingService.php';
require_once __DIR__ . '/../services/InvoiceService.php';
require_once __DIR__ . '/../services/PaymentService.php';
require_once __DIR__ . '/../services/GracePeriodService.php';
require_once __DIR__ . '/../services/ReminderService.php';
require_once __DIR__ . '/../services/InvoicePdfService.php';

class BillingController
{
    private PDO $db;
    private BillingService $billingService;
    private InvoiceService $invoiceService;
    private PaymentService $paymentService;
    private GracePeriodService $gracePeriodService;
    private ReminderService $reminderService;

    public function __construct()
    {
        $this->db = getDbConnection();
        $this->billingService = new BillingService($this->db);
        $this->invoiceService = new InvoiceService($this->db);
        $this->paymentService = new PaymentService($this->db);
        $this->gracePeriodService = new GracePeriodService($this->db);
        $this->reminderService = new ReminderService($this->db);
    }

    /** GET index.php?route=billing */
    public function dashboard(): void
    {
        $tenantId = Session::tenantId();

        // Lazily evaluated on every dashboard load (see GracePeriodService/ReminderService docblocks).
        $this->gracePeriodService->checkAndApply($tenantId);
        $this->reminderService->checkAndSendReminders($tenantId);

        $tenant = (new Tenant($this->db))->findById($tenantId);
        $data = $this->billingService->getDashboardData($tenantId);
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/billing/dashboard.php';
    }

    /** GET index.php?route=billing/plans */
    public function plans(): void
    {
        $tenantId = Session::tenantId();
        $plans = $this->billingService->getPlanComparison($tenantId);
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/billing/plans.php';
    }

    /** GET index.php?route=billing/invoices */
    public function invoices(): void
    {
        $tenantId = Session::tenantId();
        $invoices = $this->invoiceService->listByTenant($tenantId);
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/billing/invoices.php';
    }

    /** GET index.php?route=billing/payments */
    public function payments(): void
    {
        $tenantId = Session::tenantId();
        $payments = $this->paymentService->listByTenant($tenantId);
        $csrfToken = Csrf::token();

        require __DIR__ . '/../views/billing/payments.php';
    }

    /** POST routes/billing.php?action=preview-change */
    public function previewChange(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();

        if (!$this->requireCsrf($input)) {
            return;
        }

        $planId = (int) ($input['plan_id'] ?? 0);
        if ($planId <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A plan must be selected.']);
            return;
        }

        try {
            $preview = $this->billingService->previewChange(Session::tenantId(), $planId);
            echo json_encode(['success' => true, 'preview' => $preview]);
        } catch (RuntimeException $e) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /** POST routes/billing.php?action=upgrade */
    public function upgrade(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();

        if (!$this->requireCsrf($input)) {
            return;
        }

        $planId = (int) ($input['plan_id'] ?? 0);
        if ($planId <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A plan must be selected.']);
            return;
        }

        $result = $this->billingService->upgradePlan(Session::tenantId(), Session::userId(), $planId);
        http_response_code($result['success'] ? 200 : 422);
        echo json_encode($result);
    }

    /** POST routes/billing.php?action=downgrade */
    public function downgrade(): void
    {
        header('Content-Type: application/json');
        $input = $this->readJsonOrPostInput();

        if (!$this->requireCsrf($input)) {
            return;
        }

        $planId = (int) ($input['plan_id'] ?? 0);
        if ($planId <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'A plan must be selected.']);
            return;
        }

        $result = $this->billingService->downgradePlan(Session::tenantId(), Session::userId(), $planId);
        http_response_code($result['success'] ? 200 : 422);
        echo json_encode($result);
    }

    /** GET routes/billing.php?action=invoice-download&id=123 */
    public function downloadInvoice(): void
    {
        $tenantId = Session::tenantId();
        $invoiceId = (int) ($_GET['id'] ?? 0);

        // Re-derived and re-checked against the session's own tenant_id —
        // never trusts the id alone, so one tenant can never download
        // another tenant's invoice by guessing an id (secure invoice download).
        $invoice = $this->invoiceService->findByIdForTenant($invoiceId, $tenantId);
        if ($invoice === null) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Invoice not found.']);
            return;
        }

        $tenant = (new Tenant($this->db))->findById($tenantId);
        $subscription = (new Subscription($this->db))->findById((int) $invoice['subscription_id']);
        $plan = (new Plan($this->db))->findById((int) $subscription['plan_id']);
        $user = (new User($this->db))->findByTenantId($tenantId);
        $billedToUser = null;
        foreach ($user as $row) {
            if ((int) $row['id'] === (int) $invoice['user_id']) {
                $billedToUser = $row;
                break;
            }
        }
        $billedToUser = $billedToUser ?? ['name' => $tenant['organization_name'], 'email' => ''];

        $pdfBytes = (new InvoicePdfService())->render($invoice, $tenant, $plan, $billedToUser);

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $invoice['invoice_number'] . '.pdf"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
    }

    private function requireCsrf(array $input): bool
    {
        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return false;
        }
        return true;
    }

    private function readJsonOrPostInput(): array
    {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }
}
