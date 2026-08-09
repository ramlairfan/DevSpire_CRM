<?php
/**
 * controllers/AuthController.php
 *
 * Login/logout for tenant users created during onboarding. Sets the
 * authenticated tenant/user/role context in the session — this is the
 * context every other tenant-scoped controller must use instead of
 * trusting a client-supplied tenant_id.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../services/AuthService.php';

class AuthController
{
    private AuthService $authService;

    public function __construct()
    {
        $this->authService = new AuthService(getDbConnection());
    }

    /** POST /routes/auth.php?action=login */
    public function login(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $organization = trim((string) ($input['organization_name'] ?? ''));
        $email        = trim((string) ($input['email'] ?? ''));
        $password     = (string) ($input['password'] ?? '');

        if ($organization === '' || $email === '' || $password === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Organization, email, and password are all required.']);
            return;
        }

        $result = $this->authService->attemptLogin($organization, $email, $password);

        if ($result === null) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Invalid organization, email, or password.']);
            return;
        }

        // Prevent session fixation: a new session id for the newly authenticated user.
        Session::regenerate();
        $_SESSION['tenant_id'] = $result['tenant_id'];
        $_SESSION['user_id']   = $result['user_id'];
        $_SESSION['name']      = $result['name'];
        $_SESSION['roles']     = $result['roles'];

        echo json_encode(['success' => true, 'redirect' => 'index.php?route=dashboard']);
    }

    /** POST /routes/auth.php?action=logout */
    public function logout(): void
    {
        header('Content-Type: application/json');
        Session::destroy();
        echo json_encode(['success' => true, 'redirect' => 'index.php?route=login']);
    }

    private function readJsonOrPostInput(): array
    {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }
}
