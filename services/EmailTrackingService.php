<?php
/**
 * services/EmailTrackingService.php
 *
 * Sprint 06, Module 1, Part 3 — Email Open/Click Tracking & Final
 * Integration.
 *
 * Single integration point the existing outbound email flow
 * (EmailLogService::sendEmail(), unchanged otherwise) calls to
 * optionally attach open/click tracking, plus the two public,
 * session-less operations (recordOpen/recordClick) the tracking
 * endpoints in controllers/EmailTrackingController.php delegate to.
 *
 * No SMTP/mail library and no second email-sending system is
 * introduced here — this only shapes the already-branded
 * subject/body EmailLogService prepares and records events against
 * the existing EmailLog row. Tenant scoping and settings live on the
 * existing tenants table (Tenant::getTrackingSettings() /
 * updateTrackingSettings(), migration 019) — the same "tenants table
 * is the settings record" convention TenantBrandingService already
 * uses, not a new settings architecture.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Tenant.php';
require_once __DIR__ . '/../models/EmailLog.php';
require_once __DIR__ . '/../models/EmailTracking.php';
require_once __DIR__ . '/../models/AuditLog.php';

class EmailTrackingService
{
    /**
     * Sprint 06, Module 1, Part 3 — Duplicate Event Handling. An
     * open/click for the same email within this window is treated as
     * the same event (e.g. an email client re-requesting the open
     * pixel, or a double-click), so counters/timeline stay accurate
     * instead of inflating on every repeat request.
     */
    private const DEDUP_WINDOW_SECONDS = 5;

    /** Caps how many links one outbound email will rewrite, so a pathological body can't balloon email_tracking_links. */
    private const MAX_TRACKED_LINKS = 25;

    /** Matches http(s) links the same way the compose modal's plain-text body would contain them. */
    private const URL_PATTERN = '/\bhttps?:\/\/[^\s<>"\')]+/i';

    private PDO $db;
    private Tenant $tenantModel;
    private EmailLog $emailLogModel;
    private EmailTracking $trackingModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->db            = $db;
        $this->tenantModel   = new Tenant($db);
        $this->emailLogModel = new EmailLog($db);
        $this->trackingModel = new EmailTracking($db);
        $this->auditLog      = new AuditLog($db);
    }

    // -----------------------------------------------------------------
    // Tenant settings (admin UI)
    // -----------------------------------------------------------------

    /** @return array{success: bool, message?: string, settings?: array{track_email_opens: bool, track_email_clicks: bool}} */
    public function getSettings(int $tenantId): array
    {
        $row = $this->tenantModel->getTrackingSettings($tenantId);
        if ($row === null) {
            return ['success' => false, 'message' => 'Tenant not found.'];
        }

        return ['success' => true, 'settings' => $this->normalizeSettings($row)];
    }

    /**
     * @param array $data { track_email_opens: bool, track_email_clicks: bool }
     * @return array{success: bool, message: string, settings?: array}
     */
    public function updateSettings(int $tenantId, ?int $userId, array $data): array
    {
        if ($this->tenantModel->getTrackingSettings($tenantId) === null) {
            return ['success' => false, 'message' => 'Tenant not found.'];
        }

        $trackOpens  = !empty($data['track_email_opens']);
        $trackClicks = !empty($data['track_email_clicks']);

        $this->tenantModel->updateTrackingSettings($tenantId, $trackOpens, $trackClicks);

        $this->auditLog->record(
            $tenantId,
            $userId,
            'Tracking Settings Updated',
            'Email open tracking ' . ($trackOpens ? 'enabled' : 'disabled')
                . ', click tracking ' . ($trackClicks ? 'enabled' : 'disabled') . '.'
        );

        return [
            'success'  => true,
            'message'  => 'Email tracking settings updated successfully.',
            'settings' => ['track_email_opens' => $trackOpens, 'track_email_clicks' => $trackClicks],
        ];
    }

    private function normalizeSettings(array $row): array
    {
        return [
            'track_email_opens'  => !empty($row['track_email_opens']),
            'track_email_clicks' => !empty($row['track_email_clicks']),
        ];
    }

    // -----------------------------------------------------------------
    // Outbound integration — called from EmailLogService::sendEmail(),
    // strictly after branding and before the email_log row is created
    // (see the sequence documented there).
    // -----------------------------------------------------------------

    /**
     * Applies tracking to an already-branded subject/body per the
     * tenant's current settings. When neither toggle is on, returns
     * the subject/body unchanged and a null tracking_token — no
     * tracking mechanism is injected and no tracking data is ever
     * generated, per spec.
     *
     * @return array{
     *   subject: string, body: string, tracking_token: ?string,
     *   pending_links: array<int, array{token: string, destination: string}>
     * }
     */
    public function applyTracking(int $tenantId, string $subject, string $body): array
    {
        $settings = $this->tenantModel->getTrackingSettings($tenantId);
        $openEnabled  = $settings !== null && !empty($settings['track_email_opens']);
        $clickEnabled = $settings !== null && !empty($settings['track_email_clicks']);

        if (!$openEnabled && !$clickEnabled) {
            return ['subject' => $subject, 'body' => $body, 'tracking_token' => null, 'pending_links' => []];
        }

        $pendingLinks = [];
        if ($clickEnabled) {
            $body = $this->rewriteLinks($body, $pendingLinks);
        }

        // One opaque token per email (not per tenant/email_log id) —
        // this is what the public pixel URL carries, so no internal
        // database id is ever exposed in an outbound email.
        $trackingToken = $this->generateToken();

        if ($openEnabled) {
            $body .= "\n" . $this->pixelMarkup($trackingToken);
        }

        return [
            'subject'        => $subject,
            'body'           => $body,
            'tracking_token' => $trackingToken,
            'pending_links'  => $pendingLinks,
        ];
    }

    /**
     * Persists the click-link token -> destination mappings collected
     * by applyTracking(), once the email_log row (and therefore its
     * id) exists. No-op when click tracking produced no links.
     *
     * @param array<int, array{token: string, destination: string}> $pendingLinks
     */
    public function persistLinks(int $tenantId, int $emailLogId, array $pendingLinks): void
    {
        foreach ($pendingLinks as $link) {
            $this->trackingModel->createLink($tenantId, $emailLogId, $link['token'], $link['destination']);
        }
    }

    /** @param array<int, array{token: string, destination: string}> $pendingLinks */
    private function rewriteLinks(string $body, array &$pendingLinks): string
    {
        return (string) preg_replace_callback(self::URL_PATTERN, function (array $match) use (&$pendingLinks): string {
            if (count($pendingLinks) >= self::MAX_TRACKED_LINKS) {
                return $match[0];
            }

            $token = $this->generateToken();
            $pendingLinks[] = ['token' => $token, 'destination' => $match[0]];

            return $this->clickUrl($token);
        }, $body);
    }

    private function generateToken(): string
    {
        // 20 random bytes -> 40 hex chars, same shape/length as the
        // existing lead_api_key/ticket_api_key opaque tokens.
        return bin2hex(random_bytes(20));
    }

    private function pixelUrl(string $token): string
    {
        return 'index.php?route=track-open&t=' . urlencode($token);
    }

    private function clickUrl(string $token): string
    {
        return 'index.php?route=track-click&t=' . urlencode($token);
    }

    private function pixelMarkup(string $token): string
    {
        $url = htmlspecialchars($this->pixelUrl($token), ENT_QUOTES, 'UTF-8');
        return '<img src="' . $url . '" width="1" height="1" alt="" style="display:none;border:0;">';
    }

    // -----------------------------------------------------------------
    // Public tracking endpoints — no session. Every identifier is an
    // opaque, per-email/per-link token generated by applyTracking()
    // above; tenant_id always comes from the row the token resolves
    // to, never from a client-supplied parameter.
    // -----------------------------------------------------------------

    /**
     * Sprint 06, Module 1, Part 3 — records an open event for a valid,
     * known tracking token. Silently does nothing for a malformed,
     * unknown, or already-recently-seen token — the public pixel
     * endpoint always serves its image regardless, so a bad token can
     * never surface a PHP error to a recipient's inbox.
     */
    public function recordOpen(?string $token): void
    {
        if (!$this->isValidTokenFormat($token)) {
            return;
        }

        try {
            $emailLog = $this->emailLogModel->findByTrackingToken($token);
            if ($emailLog === null) {
                return;
            }

            $tenantId   = (int) $emailLog['tenant_id'];
            $emailLogId = (int) $emailLog['id'];

            if ($this->trackingModel->hasRecentEvent($emailLogId, 'open', self::DEDUP_WINDOW_SECONDS)) {
                return;
            }

            $this->trackingModel->recordEvent($tenantId, $emailLogId, 'open');
            $this->emailLogModel->incrementOpenCount($emailLogId, $tenantId);

            $this->logTimelineEvent($tenantId, $emailLog, 'Email Opened', 'The recipient opened this email.');
        } catch (Throwable $e) {
            error_log('Email open tracking failed: ' . $e->getMessage());
        }
    }

    /**
     * Sprint 06, Module 1, Part 3 — records a click event for a valid,
     * known link token and returns the real destination URL to
     * redirect to. Returns null for a malformed or unknown token so
     * the controller can fail closed instead of redirecting anywhere
     * unexpected — normal (non-tracked) email links are never routed
     * through this at all.
     */
    public function recordClick(?string $token): ?string
    {
        if (!$this->isValidTokenFormat($token)) {
            return null;
        }

        try {
            $link = $this->trackingModel->findLinkByToken($token);
            if ($link === null) {
                return null;
            }

            $tenantId       = (int) $link['tenant_id'];
            $emailLogId     = (int) $link['email_log_id'];
            $destinationUrl = (string) $link['destination_url'];

            if (!$this->trackingModel->hasRecentEvent($emailLogId, 'click', self::DEDUP_WINDOW_SECONDS)) {
                $this->trackingModel->recordEvent($tenantId, $emailLogId, 'click', $destinationUrl);
                $this->trackingModel->incrementLinkClickCount((int) $link['id']);
                $this->emailLogModel->incrementClickCount($emailLogId, $tenantId);

                $emailLog = $this->emailLogModel->findByIdForTenant($emailLogId, $tenantId);
                if ($emailLog !== null) {
                    $this->logTimelineEvent($tenantId, $emailLog, 'Email Clicked', 'The recipient clicked a tracked link in this email.');
                }
            }

            return $destinationUrl;
        } catch (Throwable $e) {
            error_log('Email click tracking failed: ' . $e->getMessage());
            return null;
        }
    }

    /** 40 lowercase/uppercase hex chars — the exact shape generateToken() produces. Rejects anything else without touching the database. */
    private function isValidTokenFormat(?string $token): bool
    {
        return $token !== null && $token !== '' && strlen($token) === 40 && ctype_xdigit($token);
    }

    /**
     * Mirrors EmailLogService::sendEmail()'s existing "one audit event
     * per linked entity" timeline integration exactly, so Email
     * Opened/Email Clicked appear on the same Contact/Deal Activity
     * Timeline "Email Sent" already does — no new timeline table or
     * read path.
     */
    private function logTimelineEvent(int $tenantId, array $emailLog, string $action, string $description): void
    {
        $contactId = !empty($emailLog['contact_id']) ? (int) $emailLog['contact_id'] : null;
        $dealId    = !empty($emailLog['deal_id']) ? (int) $emailLog['deal_id'] : null;

        if ($contactId === null && $dealId === null) {
            return;
        }

        $metadata = ['email_log_id' => (int) $emailLog['id']];

        if ($contactId !== null) {
            $this->auditLog->record($tenantId, null, $action, $description, 'contact', $contactId, null, $metadata);
        }

        if ($dealId !== null) {
            $this->auditLog->record($tenantId, null, $action, $description, 'deal', $dealId, null, $metadata);
        }
    }
}
