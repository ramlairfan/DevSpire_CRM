<?php
/**
 * models/Ticket.php
 *
 * Data access for the tickets table. Sprint 04 — Inbound Email-to-
 * Ticket Engine & Categorization/Priority System. Tenant-scoped
 * throughout, same convention as every other model. Business rules
 * (creation from an inbound email, routing, status transitions) live
 * in services/TicketService.php and services/TicketRoutingService.php.
 */

declare(strict_types=1);

class Ticket
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param array $data subject, description, priority, category_id,
     *                     source, requester_name, requester_email,
     *                     account_id, contact_id, assigned_to,
     *                     routed_by_rule_id
     */
    public function create(int $tenantId, array $data, ?int $createdBy): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO tickets
                (tenant_id, subject, description, status, priority, category_id, source,
                 requester_name, requester_email, account_id, contact_id, assigned_to,
                 routed_by_rule_id, created_by)
             VALUES
                (:tenant_id, :subject, :description, :status, :priority, :category_id, :source,
                 :requester_name, :requester_email, :account_id, :contact_id, :assigned_to,
                 :routed_by_rule_id, :created_by)'
        );

        $stmt->execute([
            'tenant_id'         => $tenantId,
            'subject'           => $data['subject'],
            'description'       => $data['description'] ?? null,
            'status'            => $data['status'] ?? 'open',
            'priority'          => $data['priority'] ?? 'medium',
            'category_id'       => $data['category_id'] ?? null,
            'source'            => $data['source'] ?? 'manual',
            'requester_name'    => $data['requester_name'] ?? null,
            'requester_email'   => $data['requester_email'] ?? null,
            'account_id'        => $data['account_id'] ?? null,
            'contact_id'        => $data['contact_id'] ?? null,
            'assigned_to'       => $data['assigned_to'] ?? null,
            'routed_by_rule_id' => $data['routed_by_rule_id'] ?? null,
            'created_by'        => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function findByIdForTenant(int $ticketId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT tickets.*, ticket_categories.category_name, ticket_categories.color AS category_color,
                    users.name AS assigned_to_name,
                    accounts.company_name AS account_name,
                    CONCAT(contacts.first_name, " ", contacts.last_name) AS contact_name
             FROM tickets
             LEFT JOIN ticket_categories ON ticket_categories.id = tickets.category_id AND ticket_categories.tenant_id = tickets.tenant_id
             LEFT JOIN users ON users.id = tickets.assigned_to AND users.tenant_id = tickets.tenant_id
             LEFT JOIN accounts ON accounts.id = tickets.account_id AND accounts.tenant_id = tickets.tenant_id
             LEFT JOIN contacts ON contacts.id = tickets.contact_id AND contacts.tenant_id = tickets.tenant_id
             WHERE tickets.id = :id AND tickets.tenant_id = :tenant_id
             LIMIT 1'
        );
        $stmt->execute(['id' => $ticketId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array{rows: array, total: int}
     */
    public function findByTenantId(
        int $tenantId,
        int $limit,
        int $offset,
        ?string $search,
        ?string $status,
        ?string $priority,
        ?int $categoryId,
        ?int $assignedTo
    ): array {
        $where  = 'tickets.tenant_id = :tenant_id';
        $params = ['tenant_id' => $tenantId];

        if ($search !== null && $search !== '') {
            $where .= ' AND (tickets.subject LIKE :search OR tickets.requester_email LIKE :search OR tickets.requester_name LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }
        if ($status !== null && $status !== '') {
            $where .= ' AND tickets.status = :status';
            $params['status'] = $status;
        }
        if ($priority !== null && $priority !== '') {
            $where .= ' AND tickets.priority = :priority';
            $params['priority'] = $priority;
        }
        if ($categoryId !== null) {
            $where .= ' AND tickets.category_id = :category_id';
            $params['category_id'] = $categoryId;
        }
        if ($assignedTo !== null) {
            $where .= ' AND tickets.assigned_to = :assigned_to';
            $params['assigned_to'] = $assignedTo;
        }

        $joinSql = ' FROM tickets
            LEFT JOIN ticket_categories ON ticket_categories.id = tickets.category_id AND ticket_categories.tenant_id = tickets.tenant_id
            LEFT JOIN users ON users.id = tickets.assigned_to AND users.tenant_id = tickets.tenant_id';

        $countStmt = $this->db->prepare("SELECT COUNT(*) AS total {$joinSql} WHERE {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['total'];

        $stmt = $this->db->prepare(
            "SELECT tickets.*, ticket_categories.category_name, users.name AS assigned_to_name
             {$joinSql}
             WHERE {$where} ORDER BY
                FIELD(tickets.priority, 'urgent', 'high', 'medium', 'low'),
                tickets.created_at DESC
             LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total];
    }

    /**
     * @param array $data Same shape as create(); only present keys are updated.
     *                     Sprint 05, Module 2, Part 2 also allows the SLA
     *                     Countdown Engine's own columns through this same
     *                     generic update path (see services/SlaCalculationService.php)
     *                     rather than adding a second, near-duplicate update method.
     */
    public function update(int $ticketId, int $tenantId, array $data): bool
    {
        $columns = [
            'subject', 'description', 'status', 'priority', 'category_id',
            'requester_name', 'requester_email', 'account_id', 'contact_id',
            'assigned_to', 'routed_by_rule_id',
            'first_response_deadline', 'resolution_deadline', 'first_responded_at',
            'sla_paused_at', 'sla_paused_minutes',
            // Sprint 05, Module 3, Part 3 — Ticket Resolution Workflow.
            'resolved_at', 'resolved_by', 'auto_close_at', 'reopened_at', 'reopened_by',
        ];

        $set    = [];
        $params = ['id' => $ticketId, 'tenant_id' => $tenantId];

        foreach ($columns as $column) {
            if (array_key_exists($column, $data)) {
                $set[] = "{$column} = :{$column}";
                $params[$column] = $data[$column];
            }
        }

        if (empty($set)) {
            return false;
        }

        $sql = 'UPDATE tickets SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $ticketId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM tickets WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $ticketId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    /** Open+pending ticket counts by status — small dashboard-style summary for the list page toolbar. */
    public function countByStatus(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT status, COUNT(*) AS total FROM tickets WHERE tenant_id = :tenant_id GROUP BY status'
        );
        $stmt->execute(['tenant_id' => $tenantId]);

        $result = ['open' => 0, 'pending' => 0, 'resolved' => 0, 'closed' => 0];
        foreach ($stmt->fetchAll() as $row) {
            $result[$row['status']] = (int) $row['total'];
        }
        return $result;
    }

    /**
     * Sprint 05, Module 3, Part 3 — Ticket Resolution Workflow.
     * Every resolved ticket in this tenant whose auto_close_at has
     * passed $now — the exact set the Auto-Close sweep needs to
     * close, tenant-scoped like every other query here so the sweep
     * can never touch another tenant's tickets.
     */
    public function findResolvedDueForAutoClose(int $tenantId, string $now): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM tickets
             WHERE tenant_id = :tenant_id AND status = 'resolved'
               AND auto_close_at IS NOT NULL AND auto_close_at <= :now"
        );
        $stmt->execute(['tenant_id' => $tenantId, 'now' => $now]);
        return $stmt->fetchAll();
    }

    /**
     * Sprint 05, Module 2, Part 4 — SLA Compliance Reporting. Every
     * ticket created within [$from, $to] (either bound optional),
     * carrying just the SLA + assignment columns SlaReportService
     * needs to aggregate — no pagination, since a report runs over
     * its whole filtered range in one pass. $from/$to are inclusive
     * 'Y-m-d H:i:s' strings; the assignee join mirrors findByTenantId()'s.
     */
    public function findForReporting(int $tenantId, ?string $from, ?string $to): array
    {
        $where  = 'tickets.tenant_id = :tenant_id';
        $params = ['tenant_id' => $tenantId];

        if ($from !== null) {
            $where .= ' AND tickets.created_at >= :from';
            $params['from'] = $from;
        }
        if ($to !== null) {
            $where .= ' AND tickets.created_at <= :to';
            $params['to'] = $to;
        }

        $stmt = $this->db->prepare(
            "SELECT tickets.id, tickets.priority, tickets.category_id, tickets.status,
                    tickets.created_at, tickets.updated_at, tickets.first_responded_at,
                    tickets.first_response_deadline, tickets.resolution_deadline, tickets.sla_paused_minutes,
                    tickets.assigned_to, users.name AS assigned_to_name
             FROM tickets
             LEFT JOIN users ON users.id = tickets.assigned_to AND users.tenant_id = tickets.tenant_id
             WHERE {$where}
             ORDER BY tickets.created_at DESC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Sprint 05, Module 2, Part 5 — SLA Dashboard & Monitoring. Every
     * currently active (open/pending) ticket for this tenant, carrying
     * the same SLA + assignment columns findForReporting() already
     * selects, so SlaCalculationService::getRemainingTime() can
     * classify each one the same way Part 3/4 already do — no new SLA
     * columns, just a different WHERE clause (active tickets only,
     * with the dashboard's own agent/priority/category/date filters)
     * feeding the same engine. $from/$to filter on tickets.created_at,
     * same inclusive 'Y-m-d H:i:s' convention as findForReporting().
     */
    public function findOpenForDashboard(
        int $tenantId,
        ?string $priority,
        ?int $categoryId,
        ?int $assignedTo,
        ?string $from,
        ?string $to
    ): array {
        $where  = "tickets.tenant_id = :tenant_id AND tickets.status IN ('open', 'pending')";
        $params = ['tenant_id' => $tenantId];

        if ($priority !== null && $priority !== '') {
            $where .= ' AND tickets.priority = :priority';
            $params['priority'] = $priority;
        }
        if ($categoryId !== null) {
            $where .= ' AND tickets.category_id = :category_id';
            $params['category_id'] = $categoryId;
        }
        if ($assignedTo !== null) {
            $where .= ' AND tickets.assigned_to = :assigned_to';
            $params['assigned_to'] = $assignedTo;
        }
        if ($from !== null) {
            $where .= ' AND tickets.created_at >= :from';
            $params['from'] = $from;
        }
        if ($to !== null) {
            $where .= ' AND tickets.created_at <= :to';
            $params['to'] = $to;
        }

        $stmt = $this->db->prepare(
            "SELECT tickets.id, tickets.subject, tickets.priority, tickets.status, tickets.category_id,
                    tickets.created_at, tickets.updated_at, tickets.first_responded_at,
                    tickets.first_response_deadline, tickets.resolution_deadline, tickets.sla_paused_at, tickets.sla_paused_minutes,
                    tickets.assigned_to, users.name AS assigned_to_name, ticket_categories.category_name
             FROM tickets
             LEFT JOIN users ON users.id = tickets.assigned_to AND users.tenant_id = tickets.tenant_id
             LEFT JOIN ticket_categories ON ticket_categories.id = tickets.category_id AND ticket_categories.tenant_id = tickets.tenant_id
             WHERE {$where}
             ORDER BY FIELD(tickets.priority, 'urgent', 'high', 'medium', 'low'), tickets.created_at ASC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Finds an existing open/pending ticket from the same requester with the same subject — used to thread follow-up emails onto the same ticket instead of opening a duplicate. */
    public function findOpenBySubjectAndEmail(int $tenantId, string $subject, string $email): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM tickets
             WHERE tenant_id = :tenant_id AND requester_email = :email AND subject = :subject
                AND status IN ('open', 'pending')
             ORDER BY created_at DESC LIMIT 1"
        );
        $stmt->execute(['tenant_id' => $tenantId, 'email' => $email, 'subject' => $subject]);
        $row = $stmt->fetch();
        return $row ?: null;
    }
}
