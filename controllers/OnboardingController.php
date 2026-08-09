<?php
/**
 * controllers/OnboardingController.php
 *
 * Module 3 (CRM-1.1) Part 2 — HTTP layer for the tenant setup &
 * onboarding flow. Thin by design: all business logic lives in
 * services/OnboardingService.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../services/OnboardingService.php';

class OnboardingController
{
    private OnboardingService $onboardingService;

    public function __construct()
    {
        $this->onboardingService = new OnboardingService(getDbConnection());
    }

    /**
     * GET index.php?route=setup&token=...
     *
     * Confirms the setup token and renders either the organization
     * profile-completion form (valid token) or an error page
     * (invalid/expired/used token).
     */
    public function confirm(): void
    {
        $rawToken = (string) ($_GET['token'] ?? '');
        $result   = $this->onboardingService->validateToken($rawToken);

        if (!$result['valid']) {
            $reason = $result['reason'] ?? 'invalid';
            require __DIR__ . '/../views/onboarding/invalid.php';
            return;
        }

        $tenant    = $result['tenant'];
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/onboarding/setup.php';
    }

    /** POST routes/onboarding.php?action=complete */
    public function complete(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $rawToken = (string) ($input['token'] ?? '');

        // Re-check the token up front so validation errors on the form
        // are distinguishable from an invalid/expired/used token.
        $tokenCheck = $this->onboardingService->validateToken($rawToken);
        if (!$tokenCheck['valid']) {
            http_response_code(410);
            echo json_encode(['success' => false, 'message' => 'This setup link is no longer valid. Please refresh the page.']);
            return;
        }

        $errors = $this->onboardingService->validateProfile($input);
        if (!empty($errors)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Validation failed.', 'errors' => $errors]);
            return;
        }

        $result = $this->onboardingService->completeSetup($rawToken, [
            'organization_name' => $input['organization_name'],
            'industry'          => $input['industry'],
            'timezone'          => $input['timezone'],
            'currency'          => $input['currency'],
            'language'          => $input['language'],
        ]);

        if (!$result['success']) {
            http_response_code(400);
            echo json_encode($result);
            return;
        }

        // The setup token proved the caller is the tenant admin this
        // account belongs to — establish their session directly
        // (same session shape as a normal password login) and send
        // them straight to the existing Dashboard.
        Session::regenerate();
        $_SESSION['tenant_id'] = $result['session']['tenant_id'];
        $_SESSION['user_id']   = $result['session']['user_id'];
        $_SESSION['name']      = $result['session']['name'];
        $_SESSION['roles']     = $result['session']['roles'];

        echo json_encode(['success' => true, 'redirect' => 'index.php?route=dashboard']);
    }

    private function readJsonOrPostInput(): array
    {
        $raw  = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }
}
