<?php
/**
 * services/EmailTemplateService.php
 *
 * Sprint 06, Module 1, Part 2 — Email Template System.
 *
 * Orchestrates Email Template CRUD (tenant-scoped, duplicate-name
 * prevention within a tenant — same rule shape as
 * AccountService::findDuplicates()) and the placeholder engine used
 * to pre-fill the existing "Send Email" compose modal
 * (views/partials/send_email_modal.php) before Part 1's unmodified
 * EmailLogService::sendEmail() actually sends/logs it.
 *
 * No new placeholder infrastructure exists elsewhere in the project,
 * so this is the single implementation; {{contact_name}} and
 * {{company_name}} are resolved from the existing Contact/Deal
 * models (Deal::findByIdForTenant() already joins contacts/accounts
 * for exactly this purpose — see models/Deal.php). Missing values are
 * replaced with an empty string rather than erroring, per spec.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/EmailTemplate.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/Deal.php';
require_once __DIR__ . '/../models/Account.php';

class EmailTemplateService
{
    private PDO $db;
    private EmailTemplate $templateModel;
    private Contact $contactModel;
    private Deal $dealModel;
    private Account $accountModel;

    public function __construct(PDO $db)
    {
        $this->db            = $db;
        $this->templateModel = new EmailTemplate($db);
        $this->contactModel  = new Contact($db);
        $this->dealModel     = new Deal($db);
        $this->accountModel  = new Account($db);
    }

    /** @return array{success: bool, message?: string, template?: array} */
    public function createTemplate(int $tenantId, array $data, ?int $userId): array
    {
        $error = $this->validate($data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        if ($this->templateModel->nameExistsForTenant($tenantId, $data['template_name'])) {
            return ['success' => false, 'message' => 'A template with this name already exists for this organization.'];
        }

        $id = $this->templateModel->create($tenantId, $data, $userId);

        return ['success' => true, 'message' => 'Email template created successfully.', 'template' => $this->templateModel->findByIdForTenant($id, $tenantId)];
    }

    /** @return array{success: bool, message?: string, template?: array} */
    public function updateTemplate(int $id, int $tenantId, array $data): array
    {
        $existing = $this->templateModel->findByIdForTenant($id, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Email template not found.'];
        }

        $error = $this->validate($data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        if ($this->templateModel->nameExistsForTenant($tenantId, $data['template_name'], $id)) {
            return ['success' => false, 'message' => 'A template with this name already exists for this organization.'];
        }

        $this->templateModel->update($id, $tenantId, $data);

        return ['success' => true, 'message' => 'Email template updated successfully.', 'template' => $this->templateModel->findByIdForTenant($id, $tenantId)];
    }

    /** @return array{success: bool, message: string} */
    public function deleteTemplate(int $id, int $tenantId): array
    {
        if ($this->templateModel->findByIdForTenant($id, $tenantId) === null) {
            return ['success' => false, 'message' => 'Email template not found.'];
        }

        $this->templateModel->delete($id, $tenantId);

        return ['success' => true, 'message' => 'Email template deleted successfully.'];
    }

    /** @return array{success: bool, message?: string, template?: array} */
    public function setActiveStatus(int $id, int $tenantId, bool $isActive): array
    {
        $existing = $this->templateModel->findByIdForTenant($id, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Email template not found.'];
        }

        $this->templateModel->setActive($id, $tenantId, $isActive);

        return [
            'success'  => true,
            'message'  => $isActive ? 'Email template activated.' : 'Email template deactivated.',
            'template' => $this->templateModel->findByIdForTenant($id, $tenantId),
        ];
    }

    /** @return array{success: bool, message?: string, template?: array} */
    public function getTemplate(int $id, int $tenantId): array
    {
        $template = $this->templateModel->findByIdForTenant($id, $tenantId);
        if ($template === null) {
            return ['success' => false, 'message' => 'Email template not found.'];
        }
        return ['success' => true, 'template' => $template];
    }

    /** @return array{success: bool, templates: array, total: int, page: int, per_page: int} */
    public function listTemplates(int $tenantId, int $page, int $perPage, ?string $search = null, ?string $status = null): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        $result = $this->templateModel->findByTenantId($tenantId, $page, $perPage, $search, $status);

        return [
            'success'   => true,
            'templates' => $result['rows'],
            'total'     => $result['total'],
            'page'      => $page,
            'per_page'  => $perPage,
        ];
    }

    /** Active templates only (id/name/subject/body), for the "Send Email" compose dropdown. */
    public function getActiveTemplates(int $tenantId): array
    {
        return ['success' => true, 'templates' => $this->templateModel->findActiveForTenant($tenantId)];
    }

    /**
     * Renders one template's subject/body with placeholders replaced,
     * resolving {{contact_name}}/{{company_name}} from the contact
     * and/or deal this email is being composed against (same
     * contact_id/deal_id shape EmailLogService::sendEmail() already
     * accepts). Used only to pre-fill the compose modal — Part 1's
     * send-email endpoint is untouched and does its own thing with
     * whatever subject/body the user submits.
     *
     * @return array{success: bool, message?: string, subject?: string, body?: string}
     */
    public function renderTemplate(int $tenantId, int $templateId, ?int $contactId, ?int $dealId): array
    {
        $template = $this->templateModel->findByIdForTenant($templateId, $tenantId);
        if ($template === null) {
            return ['success' => false, 'message' => 'Email template not found.'];
        }

        $placeholders = $this->resolvePlaceholders($tenantId, $contactId, $dealId);

        return [
            'success' => true,
            'subject' => $this->replacePlaceholders($template['email_subject'], $placeholders),
            'body'    => $this->replacePlaceholders($template['email_body'], $placeholders),
        ];
    }

    /**
     * The placeholder engine. Any {{token}} not present in $placeholders
     * is replaced with an empty string rather than left as-is or
     * causing an error, per spec — a template author may reference a
     * placeholder that isn't resolvable for a particular send.
     */
    public function replacePlaceholders(string $text, array $placeholders): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            function (array $matches) use ($placeholders): string {
                return isset($placeholders[$matches[1]]) ? (string) $placeholders[$matches[1]] : '';
            },
            $text
        );
    }

    /**
     * Resolves the supported placeholder values from a contact and/or
     * deal, both already scoped to the tenant. A deal without its own
     * contact/account still resolves cleanly to empty strings — no
     * error, consistent with the "empty placeholders handled safely"
     * requirement.
     */
    private function resolvePlaceholders(int $tenantId, ?int $contactId, ?int $dealId): array
    {
        $contactName = '';
        $companyName = '';

        if ($contactId !== null) {
            $contact = $this->contactModel->findByIdForTenant($contactId, $tenantId);
            if ($contact !== null) {
                $contactName = trim(($contact['first_name'] ?? '') . ' ' . ($contact['last_name'] ?? ''));
                if (!empty($contact['account_id'])) {
                    $account = $this->accountModel->findByIdForTenant((int) $contact['account_id'], $tenantId);
                    if ($account !== null) {
                        $companyName = (string) ($account['company_name'] ?? '');
                    }
                }
            }
        }

        if ($dealId !== null) {
            $deal = $this->dealModel->findByIdForTenant($dealId, $tenantId);
            if ($deal !== null) {
                if ($contactName === '') {
                    $contactName = trim((string) ($deal['contact_name'] ?? ''));
                }
                if ($companyName === '') {
                    $companyName = trim((string) ($deal['account_name'] ?? ''));
                }
            }
        }

        return [
            'contact_name' => $contactName,
            'company_name' => $companyName,
        ];
    }

    /** Server-side validation — real source of truth (mirrors AccountController::validate()'s convention). */
    private function validate(array $data): ?string
    {
        if (trim((string) ($data['template_name'] ?? '')) === '') {
            return 'Template name is required.';
        }
        if (strlen($data['template_name']) > 150) {
            return 'Template name must be 150 characters or fewer.';
        }
        if (trim((string) ($data['email_subject'] ?? '')) === '') {
            return 'Subject is required.';
        }
        if (strlen($data['email_subject']) > 200) {
            return 'Subject must be 200 characters or fewer.';
        }
        if (trim((string) ($data['email_body'] ?? '')) === '') {
            return 'Email body is required.';
        }

        return null;
    }
}
