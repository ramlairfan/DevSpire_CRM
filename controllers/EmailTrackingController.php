<?php
/**
 * controllers/EmailTrackingController.php
 *
 * Sprint 06, Module 1, Part 3 — Email Open/Click Tracking & Final
 * Integration.
 *
 * Two kinds of endpoint, same split TicketController::inboundEmail()
 * already established for a public/session-less endpoint living
 * alongside authenticated ones in the same controller:
 *
 *   - pixel() / click() — PUBLIC, no session. An email recipient's
 *     mail client requests these directly, so they can't require a
 *     CRM login. Identity/authorization comes entirely from the
 *     opaque token in the URL (EmailTrackingService validates it),
 *     never from a client-supplied tenant/email id.
 *   - getSettings() / updateSettings() — authenticated tenant admin
 *     actions, same $authGuard + role convention as every other
 *     org-config action (see routes/email_tracking.php).
 *
 * Contains no business logic — delegates to EmailTrackingService,
 * same thin-controller convention as EmailLogController/
 * EmailTemplateController.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Csrf.php';
require_once __DIR__ . '/../core/Session.php';
require_once __DIR__ . '/../services/EmailTrackingService.php';

class EmailTrackingController
{
    /** 1x1 transparent GIF — the smallest valid image, served for every open-pixel request regardless of token validity. */
    private const TRANSPARENT_PIXEL_BASE64 = 'R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==';

    private EmailTrackingService $trackingService;

    public function __construct()
    {
        $db = getDbConnection();
        $this->trackingService = new EmailTrackingService($db);
    }

    // -----------------------------------------------------------------
    // Public tracking endpoints — no AuthMiddleware/TenantMiddleware,
    // deliberately (see class docblock).
    // -----------------------------------------------------------------

    /**
     * GET index.php?route=track-open&t=TOKEN
     *
     * Always responds with the tracking pixel image, whether or not
     * the token is valid/known — the response must never reveal
     * anything about the token's validity, and a malformed request
     * must never surface a PHP error into a recipient's mail client.
     */
    public function pixel(): void
    {
        $token = isset($_GET['t']) ? (string) $_GET['t'] : null;
        $this->trackingService->recordOpen($token);
        $this->servePixel();
    }

    /**
     * GET index.php?route=track-click&t=TOKEN
     *
     * Redirects to the original link destination on a valid token.
     * An unknown/malformed token gets a plain 404 rather than a
     * redirect anywhere — normal (non-tracked) email links never pass
     * through this endpoint at all, only ones EmailTrackingService
     * itself rewrote at send time.
     */
    public function click(): void
    {
        $token       = isset($_GET['t']) ? (string) $_GET['t'] : null;
        $destination = $this->trackingService->recordClick($token);

        if ($destination === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'This link is no longer available.';
            return;
        }

        header('Location: ' . $destination, true, 302);
    }

    private function servePixel(): void
    {
        $pixel = base64_decode(self::TRANSPARENT_PIXEL_BASE64);

        header('Content-Type: image/gif');
        header('Content-Length: ' . strlen($pixel));
        // Every open must reach the endpoint (never a cached hit),
        // since a cached image would silently stop recording opens.
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        echo $pixel;
    }

    // -----------------------------------------------------------------
    // Tenant admin settings — authenticated, guarded in
    // routes/email_tracking.php the same way pipeline/email-template
    // config actions are guarded elsewhere in this project.
    // -----------------------------------------------------------------

    /** GET /routes/email_tracking.php?action=get-tracking-settings */
    public function getSettings(): void
    {
        header('Content-Type: application/json');

        $result = $this->trackingService->getSettings((int) Session::tenantId());

        http_response_code($result['success'] ? 200 : 404);
        echo json_encode($result);
    }

    /** POST /routes/email_tracking.php?action=update-tracking-settings */
    public function updateSettings(): void
    {
        header('Content-Type: application/json');

        $input = $this->readJsonOrPostInput();

        if (!Csrf::validate(Csrf::fromRequest($input))) {
            http_response_code(419);
            echo json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']);
            return;
        }

        $data = [
            'track_email_opens'  => filter_var($input['track_email_opens'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'track_email_clicks' => filter_var($input['track_email_clicks'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];

        $result = $this->trackingService->updateSettings((int) Session::tenantId(), Session::userId(), $data);

        http_response_code($result['success'] ? 200 : 400);
        echo json_encode($result);
    }

    private function readJsonOrPostInput(): array
    {
        $raw  = file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }
}
