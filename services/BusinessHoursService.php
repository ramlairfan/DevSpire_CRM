<?php
/**
 * services/BusinessHoursService.php
 *
 * Sprint 05 — Module 2, Part 2: Business Hours & SLA Countdown Engine.
 *
 * Business rules for business_hours_settings + business_working_days
 * + holidays: required fields, valid time-of-day/day-of-week/date
 * values, lunch-break consistency, duplicate-holiday prevention, and
 * tenant isolation — same pattern as services/SlaPolicyService.php
 * and services/TicketCategoryService.php. The actual SLA-time-math
 * that reads this configuration lives in services/SlaCalculationService.php;
 * this service only owns the settings CRUD.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/BusinessHours.php';
require_once __DIR__ . '/../models/Holiday.php';
require_once __DIR__ . '/../models/AuditLog.php';

class BusinessHoursService
{
    private const VALID_DAYS = [0, 1, 2, 3, 4, 5, 6];

    private BusinessHours $businessHoursModel;
    private Holiday $holidayModel;
    private AuditLog $auditLog;

    public function __construct(PDO $db)
    {
        $this->businessHoursModel = new BusinessHours($db);
        $this->holidayModel       = new Holiday($db);
        $this->auditLog           = new AuditLog($db);
    }

    // -----------------------------------------------------------------
    // Business hours + working days
    // -----------------------------------------------------------------

    public function getBusinessHours(int $tenantId): array
    {
        return [
            'success'      => true,
            'settings'     => $this->businessHoursModel->getSettings($tenantId),
            'working_days' => $this->businessHoursModel->getWorkingDays($tenantId),
        ];
    }

    /**
     * @param array $data is_enabled, opening_time, closing_time,
     *                     lunch_break_enabled, lunch_start_time,
     *                     lunch_end_time, working_days (int[] 0-6)
     */
    public function saveBusinessHours(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $errors = $this->validateSettings($data);
        if (!empty($errors)) {
            return ['success' => false, 'message' => reset($errors), 'errors' => $errors];
        }

        $this->businessHoursModel->saveSettings($tenantId, $data);
        $this->businessHoursModel->setWorkingDays($tenantId, $data['working_days'] ?? []);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Business Hours Updated',
            'Tenant business hours and working days were updated.',
            'business_hours',
            $tenantId,
            $ip
        );

        return $this->getBusinessHours($tenantId) + ['success' => true];
    }

    private function validateSettings(array $data): array
    {
        $errors = [];

        if (!array_key_exists('is_enabled', $data)) {
            $errors['is_enabled'] = 'Enable/disable business hours must be specified.';
        }

        $opening = $data['opening_time'] ?? null;
        $closing = $data['closing_time'] ?? null;

        if (!$this->isValidTime($opening)) {
            $errors['opening_time'] = 'A valid opening time is required.';
        }
        if (!$this->isValidTime($closing)) {
            $errors['closing_time'] = 'A valid closing time is required.';
        }
        if ($this->isValidTime($opening) && $this->isValidTime($closing) && $closing <= $opening) {
            $errors['closing_time'] = 'Closing time must be after opening time.';
        }

        if (!empty($data['lunch_break_enabled'])) {
            $lunchStart = $data['lunch_start_time'] ?? null;
            $lunchEnd   = $data['lunch_end_time'] ?? null;

            if (!$this->isValidTime($lunchStart)) {
                $errors['lunch_start_time'] = 'A valid lunch start time is required when the lunch break is enabled.';
            }
            if (!$this->isValidTime($lunchEnd)) {
                $errors['lunch_end_time'] = 'A valid lunch end time is required when the lunch break is enabled.';
            }
            if ($this->isValidTime($lunchStart) && $this->isValidTime($lunchEnd) && $lunchEnd <= $lunchStart) {
                $errors['lunch_end_time'] = 'Lunch end time must be after lunch start time.';
            }
            if (empty($errors['opening_time']) && empty($errors['closing_time'])
                && $this->isValidTime($lunchStart) && $this->isValidTime($lunchEnd)
                && ($lunchStart <= $opening || $lunchEnd >= $closing)) {
                $errors['lunch_start_time'] = 'The lunch break must fall entirely within business hours.';
            }
        }

        if (isset($data['working_days'])) {
            if (!is_array($data['working_days'])) {
                $errors['working_days'] = 'Working days must be a list of days.';
            } else {
                foreach ($data['working_days'] as $day) {
                    if (!in_array((int) $day, self::VALID_DAYS, true)) {
                        $errors['working_days'] = 'Working days must be between 0 (Sunday) and 6 (Saturday).';
                        break;
                    }
                }
            }
        }

        return $errors;
    }

    private function isValidTime($value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $value);
    }

    // -----------------------------------------------------------------
    // Holidays
    // -----------------------------------------------------------------

    public function listHolidays(int $tenantId): array
    {
        return ['success' => true, 'holidays' => $this->holidayModel->findByTenantId($tenantId)];
    }

    public function createHoliday(int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $errors = $this->validateHoliday($data);
        if (!empty($errors)) {
            return ['success' => false, 'message' => reset($errors), 'errors' => $errors];
        }

        if ($this->holidayModel->findByDate($tenantId, $data['holiday_date']) !== null) {
            return ['success' => false, 'message' => 'A holiday is already recorded for this date.'];
        }

        $holidayId = $this->holidayModel->create($tenantId, $data);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Holiday Created',
            "Holiday \"{$data['holiday_name']}\" added for {$data['holiday_date']}.",
            'holiday',
            $holidayId,
            $ip
        );

        return ['success' => true, 'holiday' => $this->holidayModel->findByIdForTenant($holidayId, $tenantId)];
    }

    public function updateHoliday(int $holidayId, int $tenantId, array $data, ?int $actorId, ?string $ip): array
    {
        $existing = $this->holidayModel->findByIdForTenant($holidayId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Holiday not found.'];
        }

        $errors = $this->validateHoliday($data, true);
        if (!empty($errors)) {
            return ['success' => false, 'message' => reset($errors), 'errors' => $errors];
        }

        if (array_key_exists('holiday_date', $data)) {
            $duplicate = $this->holidayModel->findByDate($tenantId, $data['holiday_date'], $holidayId);
            if ($duplicate !== null) {
                return ['success' => false, 'message' => 'A holiday is already recorded for this date.'];
            }
        }

        $updated = $this->holidayModel->update($holidayId, $tenantId, $data);
        if (!$updated) {
            return ['success' => false, 'message' => 'No changes were made.'];
        }

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Holiday Updated',
            "Holiday \"{$existing['holiday_name']}\" updated.",
            'holiday',
            $holidayId,
            $ip
        );

        return ['success' => true, 'holiday' => $this->holidayModel->findByIdForTenant($holidayId, $tenantId)];
    }

    public function deleteHoliday(int $holidayId, int $tenantId, ?int $actorId, ?string $ip): array
    {
        $existing = $this->holidayModel->findByIdForTenant($holidayId, $tenantId);
        if ($existing === null) {
            return ['success' => false, 'message' => 'Holiday not found.'];
        }

        $this->holidayModel->delete($holidayId, $tenantId);

        $this->auditLog->record(
            $tenantId,
            $actorId,
            'Holiday Deleted',
            "Holiday \"{$existing['holiday_name']}\" deleted.",
            'holiday',
            $holidayId,
            $ip
        );

        return ['success' => true];
    }

    private function validateHoliday(array $data, bool $partial = false): array
    {
        $errors = [];

        if (!$partial || array_key_exists('holiday_name', $data)) {
            if (empty(trim((string) ($data['holiday_name'] ?? '')))) {
                $errors['holiday_name'] = 'Holiday name is required.';
            }
        }

        if (!$partial || array_key_exists('holiday_date', $data)) {
            $date = $data['holiday_date'] ?? '';
            $parsed = DateTime::createFromFormat('Y-m-d', (string) $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                $errors['holiday_date'] = 'A valid holiday date (YYYY-MM-DD) is required.';
            }
        }

        return $errors;
    }
}
