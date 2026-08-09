<?php
/**
 * services/ActivityService.php
 *
 * Sprint 06, Module 3, Part 1 — Manual Call & Meeting Logging: Manual
 * Activity Foundation & Database.
 *
 * Business rules for manually logging a Call or Meeting against an
 * existing Contact: activity-type validation, notes/outcome length
 * limits, tenant-ownership validation of the linked Contact, and
 * tenant-ownership validation of the acting user/agent. Reuses the
 * existing Contact/User models purely for their tenant-scoped
 * findByIdForTenant()/findById() lookups — no Contact/User business
 * logic is touched.
 *
 * The authenticated user/agent and tenant always come from the
 * caller-supplied $tenantId/$actorId (which controllers source from
 * Session::tenantId()/Session::userId(), never the request body —
 * same convention TaskService/ContactService already follow), not
 * from client input. That $actorId is still re-verified against
 * User::findById($tenantId, $actorId) here — the same "never trust,
 * always re-check tenant ownership in the Service layer" rule
 * validate() already applies to contact_id, extended to the actor.
 *
 * Part 2 will add the API endpoint/UI that calls createActivity();
 * Part 3 will add Contact timeline rendering on top of
 * getActivitiesForContact(). Neither exists yet — this Part is
 * foundation only.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Activity.php';
require_once __DIR__ . '/../models/Contact.php';
require_once __DIR__ . '/../models/User.php';

class ActivityService
{
    public const TYPES = ['call', 'meeting'];

    private PDO $db;
    private Activity $activityModel;
    private Contact $contactModel;
    private User $userModel;

    public function __construct(PDO $db)
    {
        $this->db            = $db;
        $this->activityModel = new Activity($db);
        $this->contactModel  = new Contact($db);
        $this->userModel     = new User($db);
    }

    /**
     * @param array $data contact_id, activity_type, notes?, outcome?
     */
    public function createActivity(int $tenantId, array $data, ?int $actorId): array
    {
        // User/agent tenant isolation — same "re-verify tenant
        // ownership in the Service layer" rule validate() already
        // applies to contact_id, reusing the existing tenant-aware
        // User::findById() lookup (TaskService::validateRelations()
        // does the identical check for assigned_to). $actorId is
        // nullable in the method signature only because Task/other
        // services keep that convention for actorId elsewhere in the
        // codebase; an activity always requires a real, tenant-owned
        // actor, so null or cross-tenant are both rejected here.
        if ($actorId === null || $this->userModel->findById($tenantId, $actorId) === null) {
            return ['success' => false, 'message' => 'Actor/user not found for this tenant.'];
        }

        $error = $this->validate($tenantId, $data);
        if ($error !== null) {
            return ['success' => false, 'message' => $error];
        }

        $activityId = $this->activityModel->create($tenantId, $data, $actorId);

        return ['success' => true, 'activity' => $this->activityModel->findByIdForTenant($activityId, $tenantId)];
    }

    public function getActivity(int $activityId, int $tenantId): array
    {
        $activity = $this->activityModel->findByIdForTenant($activityId, $tenantId);
        if ($activity === null) {
            return ['success' => false, 'message' => 'Activity not found.'];
        }
        return ['success' => true, 'activity' => $activity];
    }

    /**
     * Tenant- and Contact-scoped activity history. Foundation for
     * Part 3's Contact timeline — not called from any controller yet.
     */
    public function getActivitiesForContact(int $contactId, int $tenantId): array
    {
        if ($this->contactModel->findByIdForTenant($contactId, $tenantId) === null) {
            return ['success' => false, 'message' => 'Contact not found.'];
        }
        return ['success' => true, 'activities' => $this->activityModel->findByContactForTenant($contactId, $tenantId)];
    }

    /**
     * Validates activity_type (required, must be 'call' or 'meeting'),
     * notes/outcome length, and confirms contact_id (required) belongs
     * to this tenant. Mirrors TaskService::validateRelations()'s
     * tenant-ownership check for its linked Contact/Deal/Ticket.
     */
    private function validate(int $tenantId, array $data): ?string
    {
        if (empty($data['contact_id']) || !is_int($data['contact_id'])) {
            return 'A valid contact is required.';
        }
        if ($this->contactModel->findByIdForTenant($data['contact_id'], $tenantId) === null) {
            return 'Linked contact not found.';
        }

        if (empty($data['activity_type'])) {
            return 'Activity type is required.';
        }
        if (!in_array($data['activity_type'], self::TYPES, true)) {
            return 'Activity type must be one of: ' . implode(', ', self::TYPES);
        }

        if (isset($data['notes']) && is_string($data['notes']) && strlen($data['notes']) > 5000) {
            return 'Notes must be 5000 characters or fewer.';
        }
        if (isset($data['outcome']) && is_string($data['outcome']) && strlen($data['outcome']) > 100) {
            return 'Outcome must be 100 characters or fewer.';
        }

        return null;
    }
}
