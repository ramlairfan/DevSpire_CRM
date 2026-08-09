<?php
/**
 * services/SlaReportService.php
 *
 * Sprint 05 — Module 2, Part 4: SLA Compliance Reporting.
 *
 * A pure aggregation layer over data Parts 1-3 already produce. It
 * introduces no SLA math of its own:
 *
 *   - Per-ticket "within SLA" / "breached" comes straight from
 *     SlaCalculationService::getRemainingTime()'s resolution_state,
 *     the exact same classification the ticket detail page's badge
 *     already renders (Part 3) — a ticket currently healthy or in
 *     warning counts as "within SLA" for reporting purposes; only
 *     "breached" counts against compliance.
 *
 *   - "Average First Response Time" / "Average Resolution Time" are
 *     the actual elapsed business time (SlaCalculationService::
 *     businessMinutesBetween(), the same primitive the countdown
 *     engine itself is built on) from creation to first_responded_at
 *     / to the resolved timestamp, with any time the ticket spent
 *     paused (tickets.sla_paused_minutes, maintained by TicketService
 *     since Part 2) subtracted back out — the same "pending time
 *     doesn't count" rule the countdown engine already enforces.
 *
 * Tenant isolation: every query and calculation here is scoped to the
 * $tenantId passed in, sourced from Ticket::findForReporting()'s own
 * tenant-scoped WHERE clause.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Ticket.php';
require_once __DIR__ . '/SlaCalculationService.php';
require_once __DIR__ . '/SlaPolicyService.php';

class SlaReportService
{
    private Ticket $ticketModel;
    private SlaCalculationService $slaCalculationService;
    private SlaPolicyService $slaPolicyService;

    public function __construct(PDO $db)
    {
        $this->ticketModel           = new Ticket($db);
        $this->slaCalculationService = new SlaCalculationService($db);
        // Sprint 05, Module 2, Part 5 — SLA Dashboard & Monitoring only
        // needs this for the "Active SLA Policies" summary card count.
        $this->slaPolicyService      = new SlaPolicyService($db);
    }

    /**
     * SLA Compliance Report — tenant-wide totals for the date range.
     * "Evaluated" tickets are those with a resolution SLA to judge
     * (i.e. an applicable policy produced a resolution_deadline);
     * tickets with no matching policy are counted in total_tickets
     * but excluded from the compliance/breach percentages, the same
     * way Part 3 shows no state badge for them at all.
     */
    /**
     * SLA Compliance Report — tenant-wide totals for the date range.
     * "Evaluated" tickets are those with a resolution SLA to judge
     * (i.e. an applicable policy produced a resolution_deadline);
     * tickets with no matching policy are counted in total_tickets
     * but excluded from the compliance/breach percentages, the same
     * way Part 3 shows no state badge for them at all.
     *
     * $priority/$categoryId/$assignedTo (all optional, default null):
     * added for Part 5's dashboard summary cards so "Today's SLA
     * Compliance" / "Avg First Response" / "Avg Resolution" honor the
     * same Agent/Priority/Category filters the dashboard's ticket
     * lists already do. Applied in PHP over findForReporting()'s
     * result rather than adding params to that shared query method,
     * so Part 4's Reports page (which calls this with only $from/$to)
     * is completely unaffected.
     */
    public function getComplianceReport(
        int $tenantId,
        ?string $from,
        ?string $to,
        ?string $priority = null,
        ?int $categoryId = null,
        ?int $assignedTo = null
    ): array {
        $tickets = $this->ticketModel->findForReporting($tenantId, $from, $to);
        $tickets = $this->applyDashboardFilters($tickets, $priority, $categoryId, $assignedTo);

        $withinSla   = 0;
        $outsideSla  = 0;
        $responseSum = 0;
        $responseN   = 0;
        $resolutionSum = 0;
        $resolutionN   = 0;

        foreach ($tickets as $ticket) {
            $sla = $this->slaCalculationService->getRemainingTime($tenantId, $ticket);

            if ($sla['resolution_state'] !== null) {
                if ($sla['resolution_state'] === SlaCalculationService::STATE_BREACHED) {
                    $outsideSla++;
                } else {
                    $withinSla++;
                }
            }

            $responseMinutes = $this->actualResponseMinutes($tenantId, $ticket);
            if ($responseMinutes !== null) {
                $responseSum += $responseMinutes;
                $responseN++;
            }

            $resolutionMinutes = $this->actualResolutionMinutes($tenantId, $ticket);
            if ($resolutionMinutes !== null) {
                $resolutionSum += $resolutionMinutes;
                $resolutionN++;
            }
        }

        $evaluated = $withinSla + $outsideSla;

        return [
            'total_tickets'               => count($tickets),
            'evaluated_tickets'           => $evaluated,
            'tickets_within_sla'          => $withinSla,
            'tickets_outside_sla'         => $outsideSla,
            'compliance_percent'          => $evaluated > 0 ? round($withinSla / $evaluated * 100, 1) : null,
            'breach_percent'              => $evaluated > 0 ? round($outsideSla / $evaluated * 100, 1) : null,
            'avg_first_response_minutes'  => $responseN > 0 ? (int) round($responseSum / $responseN) : null,
            'avg_resolution_minutes'      => $resolutionN > 0 ? (int) round($resolutionSum / $resolutionN) : null,
        ];
    }

    /** Shared by getComplianceReport()'s new optional filters and getDashboardSummary() — same category_id/priority/assigned_to matching findOpenForDashboard() applies in SQL, applied in PHP here since findForReporting() doesn't take them. */
    private function applyDashboardFilters(array $tickets, ?string $priority, ?int $categoryId, ?int $assignedTo): array
    {
        if ($priority === null && $categoryId === null && $assignedTo === null) {
            return $tickets;
        }
        return array_values(array_filter($tickets, function (array $t) use ($priority, $categoryId, $assignedTo): bool {
            if ($priority !== null && $t['priority'] !== $priority) {
                return false;
            }
            if ($categoryId !== null && (int) ($t['category_id'] ?? 0) !== $categoryId) {
                return false;
            }
            if ($assignedTo !== null && (int) ($t['assigned_to'] ?? 0) !== $assignedTo) {
                return false;
            }
            return true;
        }));
    }

    /**
     * Agent Performance Report — the same per-ticket figures as
     * getComplianceReport(), grouped by assignee instead of summed
     * tenant-wide. Unassigned tickets are grouped under a single
     * "Unassigned" row rather than dropped, so totals still foot
     * against the compliance report's total_tickets.
     */
    public function getAgentPerformanceReport(int $tenantId, ?string $from, ?string $to): array
    {
        $tickets = $this->ticketModel->findForReporting($tenantId, $from, $to);

        $agents = [];
        foreach ($tickets as $ticket) {
            $agentId = $ticket['assigned_to'] !== null ? (int) $ticket['assigned_to'] : null;
            $key     = $agentId ?? 0;

            if (!isset($agents[$key])) {
                $agents[$key] = [
                    'agent_id'          => $agentId,
                    'agent_name'        => $agentId !== null ? ($ticket['assigned_to_name'] ?? 'Unknown') : 'Unassigned',
                    'tickets_assigned'  => 0,
                    'tickets_resolved'  => 0,
                    'sla_met'           => 0,
                    'sla_breached'      => 0,
                    'response_sum'      => 0,
                    'response_n'        => 0,
                    'resolution_sum'    => 0,
                    'resolution_n'      => 0,
                ];
            }

            $agents[$key]['tickets_assigned']++;
            if (in_array($ticket['status'], ['resolved', 'closed'], true)) {
                $agents[$key]['tickets_resolved']++;
            }

            $sla = $this->slaCalculationService->getRemainingTime($tenantId, $ticket);
            if ($sla['resolution_state'] === SlaCalculationService::STATE_BREACHED) {
                $agents[$key]['sla_breached']++;
            } elseif ($sla['resolution_state'] !== null) {
                $agents[$key]['sla_met']++;
            }

            $responseMinutes = $this->actualResponseMinutes($tenantId, $ticket);
            if ($responseMinutes !== null) {
                $agents[$key]['response_sum'] += $responseMinutes;
                $agents[$key]['response_n']++;
            }

            $resolutionMinutes = $this->actualResolutionMinutes($tenantId, $ticket);
            if ($resolutionMinutes !== null) {
                $agents[$key]['resolution_sum'] += $resolutionMinutes;
                $agents[$key]['resolution_n']++;
            }
        }

        $rows = array_map(function (array $a): array {
            return [
                'agent_id'                    => $a['agent_id'],
                'agent_name'                  => $a['agent_name'],
                'tickets_assigned'             => $a['tickets_assigned'],
                'tickets_resolved'             => $a['tickets_resolved'],
                'sla_met'                      => $a['sla_met'],
                'sla_breached'                 => $a['sla_breached'],
                'avg_first_response_minutes'   => $a['response_n'] > 0 ? (int) round($a['response_sum'] / $a['response_n']) : null,
                'avg_resolution_minutes'       => $a['resolution_n'] > 0 ? (int) round($a['resolution_sum'] / $a['resolution_n']) : null,
            ];
        }, array_values($agents));

        usort($rows, fn(array $a, array $b): int => $b['tickets_assigned'] <=> $a['tickets_assigned']);

        return $rows;
    }

    /**
     * Actual business minutes from creation to first response.
     * Response SLA never pauses (see SlaCalculationService's class
     * doc), so no paused-time credit applies here.
     */
    private function actualResponseMinutes(int $tenantId, array $ticket): ?int
    {
        if (empty($ticket['first_responded_at']) || empty($ticket['created_at'])) {
            return null;
        }
        $minutes = $this->slaCalculationService->businessMinutesBetween(
            $tenantId,
            new DateTimeImmutable($ticket['created_at']),
            new DateTimeImmutable($ticket['first_responded_at'])
        );
        return max(0, $minutes);
    }

    /**
     * Actual business minutes from creation to resolution (a ticket's
     * updated_at at the moment it's resolved/closed — the same
     * resolved-reference SlaCalculationService::getRemainingTime()'s
     * resolved/closed branch already uses), minus any time already
     * spent paused (tickets.sla_paused_minutes) — pending time was
     * never "resolution work", so it doesn't count toward this figure
     * either, matching the countdown engine's own pause/resume rule.
     */
    private function actualResolutionMinutes(int $tenantId, array $ticket): ?int
    {
        if (!in_array($ticket['status'], ['resolved', 'closed'], true) || empty($ticket['updated_at']) || empty($ticket['created_at'])) {
            return null;
        }
        $elapsed = $this->slaCalculationService->businessMinutesBetween(
            $tenantId,
            new DateTimeImmutable($ticket['created_at']),
            new DateTimeImmutable($ticket['updated_at'])
        );
        $pausedMinutes = (int) ($ticket['sla_paused_minutes'] ?? 0);
        return max(0, $elapsed - $pausedMinutes);
    }

    // -----------------------------------------------------------------
    // Sprint 05, Module 2, Part 5 — SLA Dashboard & Monitoring.
    //
    // Pure aggregation over the same two primitives every earlier part
    // already reuses: Ticket::findOpenForDashboard() for "which active
    // tickets match these filters" and SlaCalculationService::
    // getRemainingTime() for "what state is this ticket in" — the
    // exact classification Part 3's ticket-detail badge and Part 4's
    // compliance report already trust. No SLA math is reimplemented
    // here, only combined/sorted/counted.
    //
    // $filters (all optional): priority, category_id, assigned_to,
    // from, to — the dashboard's Agent/Priority/Category/Date Range
    // filters, applied identically across the summary counts and both
    // monitoring lists so they always agree with each other.
    // -----------------------------------------------------------------

    /**
     * Summary cards: total open (open+pending) tickets, active SLA
     * policy count, Healthy/Warning/Breached counts among those open
     * tickets, today's SLA compliance % (always evaluated for "today"
     * regardless of the date-range filter — it's a fixed snapshot
     * metric — but still honors the Agent/Priority/Category filters),
     * and average First Response / Resolution time (reuses
     * getComplianceReport() over the filter's date range, or all time
     * when unset, with the same Agent/Priority/Category filters
     * applied).
     */
    public function getDashboardSummary(int $tenantId, array $filters): array
    {
        $tickets = $this->ticketModel->findOpenForDashboard(
            $tenantId,
            $filters['priority'] ?? null,
            $filters['category_id'] ?? null,
            $filters['assigned_to'] ?? null,
            $filters['from'] ?? null,
            $filters['to'] ?? null
        );

        $healthy = 0;
        $warning = 0;
        $breached = 0;
        foreach ($tickets as $ticket) {
            $sla = $this->slaCalculationService->getRemainingTime($tenantId, $ticket);
            switch ($this->combinedState($sla)) {
                case SlaCalculationService::STATE_HEALTHY:
                    $healthy++;
                    break;
                case SlaCalculationService::STATE_WARNING:
                    $warning++;
                    break;
                case SlaCalculationService::STATE_BREACHED:
                    $breached++;
                    break;
            }
        }

        $activePolicies = count(array_filter(
            $this->slaPolicyService->listPolicies($tenantId)['policies'],
            fn(array $p): bool => (int) $p['is_active'] === 1
        ));

        $today = new DateTimeImmutable('now');
        $todayReport = $this->getComplianceReport(
            $tenantId,
            $today->setTime(0, 0, 0)->format('Y-m-d H:i:s'),
            $today->setTime(23, 59, 59)->format('Y-m-d H:i:s'),
            $filters['priority'] ?? null,
            $filters['category_id'] ?? null,
            $filters['assigned_to'] ?? null
        );
        $rangeReport = $this->getComplianceReport(
            $tenantId,
            $filters['from'] ?? null,
            $filters['to'] ?? null,
            $filters['priority'] ?? null,
            $filters['category_id'] ?? null,
            $filters['assigned_to'] ?? null
        );

        return [
            'total_open_tickets'          => count($tickets),
            'active_sla_policies'         => $activePolicies,
            'healthy_tickets'             => $healthy,
            'warning_tickets'             => $warning,
            'breached_tickets'            => $breached,
            'today_compliance_percent'    => $todayReport['compliance_percent'],
            'avg_first_response_minutes'  => $rangeReport['avg_first_response_minutes'],
            'avg_resolution_minutes'      => $rangeReport['avg_resolution_minutes'],
        ];
    }

    /**
     * Near-Breach Monitoring: open tickets currently in the Warning
     * state (Part 3's own threshold — no separate "near breach" cutoff
     * is introduced), soonest deadline first.
     */
    public function getNearBreachTickets(int $tenantId, array $filters, int $limit = 50): array
    {
        return $this->filterAndSortByState(
            $tenantId,
            $filters,
            SlaCalculationService::STATE_WARNING,
            $limit,
            true
        );
    }

    /**
     * Breached Tickets: open tickets currently in the Breached state,
     * longest-overdue first.
     */
    public function getBreachedTickets(int $tenantId, array $filters, int $limit = 100): array
    {
        return $this->filterAndSortByState(
            $tenantId,
            $filters,
            SlaCalculationService::STATE_BREACHED,
            $limit,
            true
        );
    }

    /** Shared fetch+classify body for getNearBreachTickets()/getBreachedTickets(); each keeps only the row fields its own table actually shows (spec §2 for Warning rows, §3 for Breached rows) rather than exposing every field on both. */
    private function filterAndSortByState(int $tenantId, array $filters, string $wantState, int $limit, bool $ascending): array
    {
        $tickets = $this->ticketModel->findOpenForDashboard(
            $tenantId,
            $filters['priority'] ?? null,
            $filters['category_id'] ?? null,
            $filters['assigned_to'] ?? null,
            $filters['from'] ?? null,
            $filters['to'] ?? null
        );

        $rows = [];
        foreach ($tickets as $ticket) {
            $sla = $this->slaCalculationService->getRemainingTime($tenantId, $ticket);
            if ($this->combinedState($sla) !== $wantState) {
                continue;
            }

            $sortKey = $this->primaryRemainingMinutes($sla);
            $row = [
                'id'               => (int) $ticket['id'],
                'subject'          => $ticket['subject'],
                'priority'         => $ticket['priority'],
                'assigned_to_name' => $ticket['assigned_to_name'],
                '_sort'            => $sortKey ?? 0,
            ];

            if ($wantState === SlaCalculationService::STATE_BREACHED) {
                $row['response_breached']         = ($sla['response_state'] ?? null) === SlaCalculationService::STATE_BREACHED;
                $row['resolution_breached']       = ($sla['resolution_state'] ?? null) === SlaCalculationService::STATE_BREACHED;
                $row['time_since_breach_minutes'] = $sortKey !== null ? abs($sortKey) : null;
            } else {
                $row['remaining_response_minutes']   = $sla['remaining_response_minutes'];
                $row['remaining_resolution_minutes'] = $sla['remaining_resolution_minutes'];
                $row['sla_status']                   = $wantState;
            }

            $rows[] = $row;
        }

        usort($rows, fn(array $a, array $b): int => $ascending ? $a['_sort'] <=> $b['_sort'] : $b['_sort'] <=> $a['_sort']);
        $rows = array_slice($rows, 0, $limit);

        foreach ($rows as &$row) {
            unset($row['_sort']);
        }
        unset($row);

        return $rows;
    }

    /**
     * A single ticket carries up to two independent SLA clocks
     * (response, resolution). The dashboard's monitoring lists show
     * both remaining figures but need one overall status per row —
     * "worst of the two applies" (breached beats warning beats
     * healthy), same convention the ticket-detail page uses when it
     * renders both badges side by side. Null only when neither clock
     * has an applicable policy.
     */
    private function combinedState(array $sla): ?string
    {
        $states = array_filter([$sla['response_state'] ?? null, $sla['resolution_state'] ?? null]);
        if (empty($states)) {
            return null;
        }
        if (in_array(SlaCalculationService::STATE_BREACHED, $states, true)) {
            return SlaCalculationService::STATE_BREACHED;
        }
        if (in_array(SlaCalculationService::STATE_WARNING, $states, true)) {
            return SlaCalculationService::STATE_WARNING;
        }
        return SlaCalculationService::STATE_HEALTHY;
    }

    /** The smaller (i.e. more urgent) of the two remaining-minute figures, whichever clock(s) apply — used to sort the monitoring lists and to derive "time since breach". */
    private function primaryRemainingMinutes(array $sla): ?int
    {
        $values = array_filter(
            [$sla['remaining_response_minutes'] ?? null, $sla['remaining_resolution_minutes'] ?? null],
            fn($v): bool => $v !== null
        );
        return empty($values) ? null : min($values);
    }
}
