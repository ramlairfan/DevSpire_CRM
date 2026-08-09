<?php
/**
 * services/SlaCalculationService.php
 *
 * Sprint 05 — Module 2, Part 2: Business Hours & SLA Countdown Engine.
 *
 * The reusable foundation every later Module 2 part (breach detection,
 * badges, escalation, reporting) will build on. Two primitives:
 *
 *   - addBusinessMinutes(): walks a starting instant forward by N
 *     minutes of business time (skipping weekends, holidays, non-
 *     working hours, and the lunch break), used to turn an SLA
 *     policy's target minutes into an actual deadline timestamp.
 *
 *   - businessMinutesBetween(): the inverse — how much business time
 *     sits between two instants — used to compute remaining time.
 *
 * Both fall back to plain calendar time when a tenant has business
 * hours disabled (business_hours_settings.is_enabled = 0), so SLA
 * calculation never silently breaks for a tenant that hasn't
 * configured hours yet — it just behaves like a 24/7 desk until they do.
 *
 * Timezone note: tickets.created_at / NOW() and every other timestamp
 * in this schema are written by MySQL's own clock with no explicit
 * timezone conversion anywhere else in the app (see models/Tenant.php
 * timezone — used only for display in the onboarding module). This
 * engine treats that as the app's single base/system time and only
 * converts into the tenant's configured timezone (tenants.timezone)
 * to evaluate what "9am" or "a working day" means for that tenant,
 * converting back to base time for storage/comparison — the same
 * pattern every other SLA-timestamp column in tickets already uses.
 *
 * Pause/Resume model: this app's existing ticket lifecycle already
 * treats "pending" as "awaiting the requester" — TicketService::addReply()
 * flips a ticket from open to pending the moment an agent sends a
 * public reply (see that file). This engine reuses that exact signal
 * as the SLA pause/resume boundary rather than inventing a new
 * ticket status: resolution SLA time does not run while a ticket is
 * pending, and resumes counting the moment it goes back to open.
 * Response SLA is a one-shot target — it's satisfied by that same
 * first public reply (tickets.first_responded_at), so it never pauses.
 *
 * Sprint 05, Module 2, Part 3 — SLA Warning Engine, Breach Detection
 * & SLA State Management.
 * getRemainingTime() (below) now also classifies each of the two
 * remaining-minute figures it already computes into a state —
 * healthy / warning / breached — rather than leaving callers to
 * re-derive that themselves from a raw signed minute count. No new
 * storage: the state is derived on every call from the same deadline
 * columns Part 2 already persists, so it's always current the moment
 * a ticket's status, priority, or category changes and the row is
 * re-read (see TicketService for what triggers a re-read).
 *
 * Warning threshold: sla_policies has no per-policy warning-threshold
 * column (out of scope to add one for a single derived percentage),
 * so this uses one sensible, tenant-agnostic default —
 * WARNING_THRESHOLD_PERCENT of the ticket's own applicable policy
 * target — rather than a fixed minute count, so a 30-minute "urgent"
 * target and a 24-hour "low" target each get a warning window
 * proportional to their own SLA instead of one flat number that's
 * meaningless at either extreme.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/BusinessHours.php';
require_once __DIR__ . '/../models/Holiday.php';
require_once __DIR__ . '/../models/SlaPolicy.php';
require_once __DIR__ . '/../models/Tenant.php';

class SlaCalculationService
{
    /** Safety cap on how many calendar days the engine will walk forward/backward looking for business time — guards against an infinite loop when a tenant has zero working days configured. */
    private const MAX_DAYS_SCAN = 3660;

    /**
     * Sprint 05, Module 2, Part 3 — SLA Warning Engine default. A
     * deadline enters the "warning" state once 20% or less of its
     * original business-time allowance remains. Applied identically
     * to Response and Resolution SLAs.
     */
    private const WARNING_THRESHOLD_PERCENT = 20;

    public const STATE_HEALTHY  = 'healthy';
    public const STATE_WARNING  = 'warning';
    public const STATE_BREACHED = 'breached';

    private BusinessHours $businessHoursModel;
    private Holiday $holidayModel;
    private SlaPolicy $slaPolicyModel;
    private Tenant $tenantModel;

    public function __construct(PDO $db)
    {
        $this->businessHoursModel = new BusinessHours($db);
        $this->holidayModel       = new Holiday($db);
        $this->slaPolicyModel     = new SlaPolicy($db);
        $this->tenantModel        = new Tenant($db);
    }

    // -----------------------------------------------------------------
    // Ticket-facing API
    // -----------------------------------------------------------------

    /**
     * Looks up the applicable SLA policy for this priority/category and,
     * if one exists, returns the calculated First Response and
     * Resolution deadlines from $createdAt. Returns null deadlines
     * (both) when no policy applies — a ticket with no matching SLA
     * policy simply has no countdown, which is expected/valid.
     *
     * @return array{first_response_deadline: ?DateTimeImmutable, resolution_deadline: ?DateTimeImmutable}
     */
    public function calculateDeadlinesForTicket(int $tenantId, string $priority, ?int $categoryId, DateTimeImmutable $createdAt): array
    {
        $policy = $this->slaPolicyModel->findApplicablePolicy($tenantId, $priority, $categoryId);
        if ($policy === null) {
            return ['first_response_deadline' => null, 'resolution_deadline' => null];
        }

        return [
            'first_response_deadline' => $this->addBusinessMinutes($tenantId, $createdAt, (int) $policy['first_response_time_minutes']),
            'resolution_deadline'     => $this->addBusinessMinutes($tenantId, $createdAt, (int) $policy['resolution_time_minutes']),
        ];
    }

    /**
     * Called whenever a ticket's resolution SLA clock needs to be
     * extended by a pause window that just ended (status pending ->
     * open, i.e. "resumed"). Shifts $deadline forward by exactly the
     * business minutes that elapsed between $pausedAt and now (the
     * business time that was "frozen" is credited back), so the
     * ticket gets the same amount of working time it would have had
     * if it had never been paused.
     */
    public function extendDeadlineForResume(int $tenantId, DateTimeImmutable $deadline, DateTimeImmutable $pausedAt, DateTimeImmutable $resumedAt): DateTimeImmutable
    {
        $pausedBusinessMinutes = $this->businessMinutesBetween($tenantId, $pausedAt, $resumedAt);
        if ($pausedBusinessMinutes <= 0) {
            return $deadline;
        }
        return $this->addBusinessMinutes($tenantId, $deadline, $pausedBusinessMinutes);
    }

    /**
     * Remaining Time Engine. Returns remaining minutes to each
     * deadline for display/countdown purposes:
     *   - null  => no SLA policy applies (no deadline was set)
     *   - >= 0  => minutes still remaining
     *   - < 0   => the target has already passed (breach handling
     *              itself — badges, alerts — is out of scope; Part 3+)
     *
     * Open tickets: measured live, right now, in business minutes.
     * Pending (paused) tickets: frozen at the instant they were
     * paused, since no further business time is being consumed.
     * Resolved/closed tickets: frozen at whichever timestamp closed
     * out that clock (first_responded_at / resolved via updated_at).
     */
    public function getRemainingTime(int $tenantId, array $ticket): array
    {
        $now = new DateTimeImmutable('now');

        $firstResponseDeadline = $this->parseNullableDateTime($ticket['first_response_deadline'] ?? null);
        $resolutionDeadline    = $this->parseNullableDateTime($ticket['resolution_deadline'] ?? null);
        $firstRespondedAt      = $this->parseNullableDateTime($ticket['first_responded_at'] ?? null);
        $slaPausedAt           = $this->parseNullableDateTime($ticket['sla_paused_at'] ?? null);
        $status                = $ticket['status'] ?? 'open';

        // Sprint 05, Module 2, Part 3 — the applicable policy's own
        // target minutes are the denominator the Warning Engine needs
        // to turn "N minutes left" into a proportional state. Looked
        // up once per call, only when at least one deadline exists —
        // same policy-resolution rule calculateDeadlinesForTicket()
        // above already uses, so a ticket's warning window always
        // matches whichever policy actually produced its deadlines'
        // target duration for its *current* priority/category.
        $policy = null;
        if ($firstResponseDeadline !== null || $resolutionDeadline !== null) {
            $categoryId = isset($ticket['category_id']) && $ticket['category_id'] !== null ? (int) $ticket['category_id'] : null;
            $policy = $this->slaPolicyModel->findApplicablePolicy($tenantId, (string) ($ticket['priority'] ?? ''), $categoryId);
        }

        // Response SLA is a one-shot target: satisfied the moment the
        // first public reply went out, so it never pauses and stops
        // counting down at that instant.
        $remainingResponseMinutes = null;
        if ($firstResponseDeadline !== null) {
            $responseReference = $firstRespondedAt ?? $now;
            $remainingResponseMinutes = $this->businessMinutesBetween($tenantId, $responseReference, $firstResponseDeadline);
        }

        // Resolution SLA pauses while the ticket is pending.
        $remainingResolutionMinutes = null;
        if ($resolutionDeadline !== null) {
            if (in_array($status, ['resolved', 'closed'], true)) {
                $resolvedReference = $this->parseNullableDateTime($ticket['updated_at'] ?? null) ?? $now;
                $remainingResolutionMinutes = $this->businessMinutesBetween($tenantId, $resolvedReference, $resolutionDeadline);
            } elseif ($status === 'pending' && $slaPausedAt !== null) {
                $remainingResolutionMinutes = $this->businessMinutesBetween($tenantId, $slaPausedAt, $resolutionDeadline);
            } else {
                $remainingResolutionMinutes = $this->businessMinutesBetween($tenantId, $now, $resolutionDeadline);
            }
        }

        return [
            'first_response_deadline'      => $firstResponseDeadline?->format('Y-m-d H:i:s'),
            'resolution_deadline'          => $resolutionDeadline?->format('Y-m-d H:i:s'),
            'remaining_response_minutes'   => $remainingResponseMinutes,
            'remaining_resolution_minutes' => $remainingResolutionMinutes,
            'is_paused'                    => $status === 'pending' && $slaPausedAt !== null,
            // Sprint 05, Module 2, Part 3 — SLA Warning Engine & Breach
            // Detection. null when no policy/deadline applies to this
            // ticket (nothing to warn about or breach), otherwise one
            // of STATE_HEALTHY / STATE_WARNING / STATE_BREACHED.
            'response_state'               => $this->classifyState($remainingResponseMinutes, $policy['first_response_time_minutes'] ?? null),
            'resolution_state'             => $this->classifyState($remainingResolutionMinutes, $policy['resolution_time_minutes'] ?? null),
        ];
    }

    /**
     * Sprint 05, Module 2, Part 3 — SLA Warning Engine & Breach
     * Detection's core classifier. $remainingMinutes is the same
     * signed business-minute figure getRemainingTime() already
     * computes (negative = past the deadline); $targetMinutes is that
     * same SLA's original policy target, used only to size the
     * warning window proportionally (see WARNING_THRESHOLD_PERCENT).
     */
    private function classifyState(?int $remainingMinutes, $targetMinutes): ?string
    {
        if ($remainingMinutes === null) {
            return null; // no deadline applies to this ticket — nothing to classify
        }
        if ($remainingMinutes < 0) {
            return self::STATE_BREACHED;
        }

        $targetMinutes = (int) ($targetMinutes ?? 0);
        if ($targetMinutes > 0) {
            $warningThresholdMinutes = (int) ceil($targetMinutes * self::WARNING_THRESHOLD_PERCENT / 100);
            if ($remainingMinutes <= $warningThresholdMinutes) {
                return self::STATE_WARNING;
            }
        }

        return self::STATE_HEALTHY;
    }

    // -----------------------------------------------------------------
    // Core engine
    // -----------------------------------------------------------------

    /** Adds $minutes of business time to $from, honoring the tenant's business hours, working days, lunch break, and holidays. Falls back to plain calendar time if business hours are disabled. */
    public function addBusinessMinutes(int $tenantId, DateTimeImmutable $from, int $minutes): DateTimeImmutable
    {
        $config = $this->loadConfig($tenantId);

        if (!$config['is_enabled'] || $minutes <= 0) {
            return $from->modify(sprintf('%+d minutes', $minutes));
        }

        $tz     = $config['timezone'];
        $cursor = $from->setTimezone($tz);
        $remaining = $minutes;

        $daysScanned = 0;
        while ($remaining > 0) {
            if (++$daysScanned > self::MAX_DAYS_SCAN) {
                throw new RuntimeException('SLA calculation could not find enough business time within the safety window — check the tenant\'s business hours configuration.');
            }

            $windows = $this->windowsForDay($config, $cursor);
            $advancedWithinDay = false;

            foreach ($windows as [$windowStart, $windowEnd]) {
                if ($cursor >= $windowEnd) {
                    continue; // this window is already behind the cursor
                }
                if ($cursor < $windowStart) {
                    $cursor = $windowStart;
                }

                $availableMinutes = (int) floor(($windowEnd->getTimestamp() - $cursor->getTimestamp()) / 60);
                if ($availableMinutes <= 0) {
                    continue;
                }

                if ($remaining <= $availableMinutes) {
                    $cursor = $cursor->modify(sprintf('+%d minutes', $remaining));
                    $remaining = 0;
                    $advancedWithinDay = true;
                    break;
                }

                $remaining -= $availableMinutes;
                $cursor = $windowEnd;
                $advancedWithinDay = true;
            }

            if ($remaining > 0) {
                // No (more) usable window today — jump to the start of
                // the next calendar day and let the loop re-evaluate.
                $cursor = $cursor->modify('tomorrow')->setTime(0, 0, 0);
            } elseif (!$advancedWithinDay) {
                // Defensive: nothing consumed and nothing remaining —
                // shouldn't happen, but avoid a stuck cursor.
                break;
            }
        }

        return $cursor->setTimezone($from->getTimezone());
    }

    /** Business minutes of overlap between $from and $to (tenant business hours/holidays applied). Negative when $to is before $from. Falls back to plain calendar minutes if business hours are disabled. */
    public function businessMinutesBetween(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        $config = $this->loadConfig($tenantId);

        if (!$config['is_enabled']) {
            return (int) floor(($to->getTimestamp() - $from->getTimestamp()) / 60);
        }

        if ($to < $from) {
            return -$this->businessMinutesBetween($tenantId, $to, $from);
        }

        $tz     = $config['timezone'];
        $cursor = $from->setTimezone($tz);
        $end    = $to->setTimezone($tz);

        $total = 0;
        $daysScanned = 0;

        while ($cursor < $end) {
            if (++$daysScanned > self::MAX_DAYS_SCAN) {
                throw new RuntimeException('SLA calculation exceeded its safety window while summing business minutes.');
            }

            $windows = $this->windowsForDay($config, $cursor);
            foreach ($windows as [$windowStart, $windowEnd]) {
                $segmentStart = max($cursor, $windowStart);
                $segmentEnd   = min($end, $windowEnd);
                if ($segmentEnd > $segmentStart) {
                    $total += (int) floor(($segmentEnd->getTimestamp() - $segmentStart->getTimestamp()) / 60);
                }
            }

            $nextDay = $cursor->modify('tomorrow')->setTime(0, 0, 0);
            $cursor  = $nextDay < $end ? $nextDay : $end;
        }

        return $total;
    }

    // -----------------------------------------------------------------
    // Internal helpers
    // -----------------------------------------------------------------

    /**
     * The business subwindows (as [start, end] DateTimeImmutable pairs,
     * already in tenant-timezone, already anchored to $reference's
     * calendar date) for the day $reference falls on. Empty array for
     * a non-working day or a holiday. Splits the day into two windows
     * around the lunch break when one is configured, so callers never
     * need to know about lunch breaks separately from "the window(s)
     * for today".
     */
    private function windowsForDay(array $config, DateTimeImmutable $reference): array
    {
        $dayOfWeek = (int) $reference->format('w'); // 0=Sunday..6=Saturday, matches business_working_days.day_of_week
        if (!in_array($dayOfWeek, $config['working_days'], true)) {
            return [];
        }
        if (in_array($reference->format('Y-m-d'), $config['holidays'], true)) {
            return [];
        }

        $dayStart = $reference->setTime(0, 0, 0);
        $open  = $this->applyTimeOfDay($dayStart, $config['opening_time']);
        $close = $this->applyTimeOfDay($dayStart, $config['closing_time']);
        if ($close <= $open) {
            return []; // misconfigured (closing <= opening) — treat as no business hours today rather than wrapping past midnight
        }

        if (!$config['lunch_break_enabled'] || $config['lunch_start_time'] === null || $config['lunch_end_time'] === null) {
            return [[$open, $close]];
        }

        $lunchStart = $this->applyTimeOfDay($dayStart, $config['lunch_start_time']);
        $lunchEnd   = $this->applyTimeOfDay($dayStart, $config['lunch_end_time']);

        if ($lunchStart <= $open || $lunchEnd >= $close || $lunchEnd <= $lunchStart) {
            return [[$open, $close]]; // misconfigured lunch window — ignore it rather than corrupt the whole day
        }

        return [[$open, $lunchStart], [$lunchEnd, $close]];
    }

    private function applyTimeOfDay(DateTimeImmutable $dayStart, string $time): DateTimeImmutable
    {
        [$h, $m, $s] = array_pad(explode(':', $time), 3, '0');
        return $dayStart->setTime((int) $h, (int) $m, (int) $s);
    }

    /** @return array{is_enabled: bool, opening_time: string, closing_time: string, lunch_break_enabled: bool, lunch_start_time: ?string, lunch_end_time: ?string, working_days: int[], holidays: string[], timezone: DateTimeZone} */
    private function loadConfig(int $tenantId): array
    {
        $settings = $this->businessHoursModel->getSettings($tenantId);
        $tenant   = $this->tenantModel->findById($tenantId);

        return [
            'is_enabled'          => (bool) $settings['is_enabled'],
            'opening_time'        => (string) $settings['opening_time'],
            'closing_time'        => (string) $settings['closing_time'],
            'lunch_break_enabled' => (bool) $settings['lunch_break_enabled'],
            'lunch_start_time'    => $settings['lunch_start_time'],
            'lunch_end_time'      => $settings['lunch_end_time'],
            'working_days'        => $this->businessHoursModel->getWorkingDays($tenantId),
            'holidays'            => $this->holidayModel->datesForTenant($tenantId),
            'timezone'            => new DateTimeZone($tenant['timezone'] ?? 'UTC'),
        ];
    }

    private function parseNullableDateTime(?string $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        return new DateTimeImmutable($value);
    }
}
