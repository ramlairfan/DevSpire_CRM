<?php
/**
 * models/Task.php
 *
 * Data access for the tasks table. Sprint 06, Module 2, Part 1 —
 * Follow-up Task Management: Task Foundation & CRUD.
 *
 * Every query is tenant-scoped, same convention as models/Deal.php
 * and models/Contact.php — no method here accepts an id without also
 * requiring a tenant_id. Business rules (status lifecycle, priority/
 * assignment validation, Contact/Deal/Ticket relationship checks,
 * audit logging) live in services/TaskService.php — this model stays
 * dumb, same "keep the model dumb" split Deal.php documents.
 */

declare(strict_types=1);

class Task
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @param array $data title, description, priority, due_date, assigned_to,
     *                     contact_id, deal_id, ticket_id, reminder_at
     */
    public function create(int $tenantId, array $data, ?int $createdBy): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO tasks
                (tenant_id, title, description, status, priority, due_date, reminder_at, assigned_to,
                 contact_id, deal_id, ticket_id, created_by, updated_by)
             VALUES
                (:tenant_id, :title, :description, :status, :priority, :due_date, :reminder_at, :assigned_to,
                 :contact_id, :deal_id, :ticket_id, :created_by, :updated_by)'
        );

        $stmt->execute([
            'tenant_id'   => $tenantId,
            'title'       => $data['title'],
            'description' => $data['description'] ?? null,
            'status'      => $data['status'] ?? 'open',
            'priority'    => $data['priority'] ?? 'medium',
            'due_date'    => $data['due_date'] ?? null,
            'reminder_at' => $data['reminder_at'] ?? null,
            'assigned_to' => $data['assigned_to'] ?? null,
            'contact_id'  => $data['contact_id'] ?? null,
            'deal_id'     => $data['deal_id'] ?? null,
            'ticket_id'   => $data['ticket_id'] ?? null,
            'created_by'  => $createdBy,
            'updated_by'  => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Single task, tenant-scoped, with human-readable labels for its assignee/linked record joined in — same shape Deal::findByIdForTenant() joins in stage/account/contact names. */
    public function findByIdForTenant(int $taskId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT tasks.*,
                    users.name AS assigned_to_name,
                    CONCAT(contacts.first_name, " ", contacts.last_name) AS contact_name,
                    deals.title AS deal_title,
                    tickets.subject AS ticket_subject
             FROM tasks
             LEFT JOIN users ON users.id = tasks.assigned_to AND users.tenant_id = tasks.tenant_id
             LEFT JOIN contacts ON contacts.id = tasks.contact_id AND contacts.tenant_id = tasks.tenant_id
             LEFT JOIN deals ON deals.id = tasks.deal_id AND deals.tenant_id = tasks.tenant_id
             LEFT JOIN tickets ON tickets.id = tasks.ticket_id AND tickets.tenant_id = tasks.tenant_id
             WHERE tasks.id = :id AND tasks.tenant_id = :tenant_id
             LIMIT 1'
        );
        $stmt->execute(['id' => $taskId, 'tenant_id' => $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Pagination-ready tenant listing, optional search/status/priority/
     * assignee filters. Same shape as Deal::findByTenantId().
     *
     * @return array{rows: array, total: int}
     */
    public function findByTenantId(
        int $tenantId,
        int $limit,
        int $offset,
        ?string $search,
        ?string $status,
        ?string $priority,
        ?int $assignedTo
    ): array {
        $where  = 'tasks.tenant_id = :tenant_id';
        $params = ['tenant_id' => $tenantId];

        if ($search !== null && $search !== '') {
            $where .= ' AND (tasks.title LIKE :search OR tasks.description LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }
        if ($status !== null && $status !== '') {
            $where .= ' AND tasks.status = :status';
            $params['status'] = $status;
        }
        if ($priority !== null && $priority !== '') {
            $where .= ' AND tasks.priority = :priority';
            $params['priority'] = $priority;
        }
        if ($assignedTo !== null) {
            $where .= ' AND tasks.assigned_to = :assigned_to';
            $params['assigned_to'] = $assignedTo;
        }

        $countStmt = $this->db->prepare("SELECT COUNT(*) AS total FROM tasks WHERE {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['total'];

        $stmt = $this->db->prepare(
            "SELECT tasks.*,
                    users.name AS assigned_to_name,
                    CONCAT(contacts.first_name, \" \", contacts.last_name) AS contact_name,
                    deals.title AS deal_title,
                    tickets.subject AS ticket_subject
             FROM tasks
             LEFT JOIN users ON users.id = tasks.assigned_to AND users.tenant_id = tasks.tenant_id
             LEFT JOIN contacts ON contacts.id = tasks.contact_id AND contacts.tenant_id = tasks.tenant_id
             LEFT JOIN deals ON deals.id = tasks.deal_id AND deals.tenant_id = tasks.tenant_id
             LEFT JOIN tickets ON tickets.id = tasks.ticket_id AND tickets.tenant_id = tasks.tenant_id
             WHERE {$where}
             ORDER BY (tasks.due_date IS NULL), tasks.due_date ASC, tasks.updated_at DESC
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

    /** @param array $data Same shape as create(); only present keys are updated. */
    public function update(int $taskId, int $tenantId, array $data, ?int $updatedBy): bool
    {
        $columns = [
            'title', 'description', 'status', 'priority', 'due_date', 'assigned_to',
            'contact_id', 'deal_id', 'ticket_id', 'completed_at',
            // Sprint 06, Module 2, Part 2 — reminder_at is user-editable
            // (create/edit form); reminder_sent_at is only ever written
            // by TaskReminderService::processDueReminders(), never by
            // TaskController's update() path (not in its extractFields()).
            'reminder_at', 'reminder_sent_at',
        ];

        $set    = [];
        $params = ['id' => $taskId, 'tenant_id' => $tenantId, 'updated_by' => $updatedBy];

        foreach ($columns as $column) {
            if (array_key_exists($column, $data)) {
                $set[] = "{$column} = :{$column}";
                $params[$column] = $data[$column];
            }
        }

        if (empty($set)) {
            return false;
        }

        $set[] = 'updated_by = :updated_by';
        $sql = 'UPDATE tasks SET ' . implode(', ', $set) . ' WHERE id = :id AND tenant_id = :tenant_id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $taskId, int $tenantId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM tasks WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute(['id' => $taskId, 'tenant_id' => $tenantId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Sprint 06, Module 2, Part 2 — open tasks in this tenant whose
     * reminder_at has arrived and hasn't fired yet. Tenant-scoped, same
     * convention as findByTenantId(); used by TaskReminderService's
     * lazy check and scripts/run_task_reminders.php.
     */
    public function findDueRemindersForTenant(int $tenantId, string $now): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM tasks
             WHERE tenant_id = :tenant_id
               AND status = 'open'
               AND reminder_at IS NOT NULL
               AND reminder_at <= :now
               AND reminder_sent_at IS NULL"
        );
        $stmt->execute(['tenant_id' => $tenantId, 'now' => $now]);
        return $stmt->fetchAll();
    }

    /** Marks a single task's reminder as processed — idempotent guard against duplicate notifications. */
    public function markReminderSent(int $taskId, int $tenantId, string $sentAt): void
    {
        $stmt = $this->db->prepare(
            'UPDATE tasks SET reminder_sent_at = :sent_at WHERE id = :id AND tenant_id = :tenant_id'
        );
        $stmt->execute(['sent_at' => $sentAt, 'id' => $taskId, 'tenant_id' => $tenantId]);
    }

    /**
     * Sprint 06, Module 2, Part 3 — Team Task View & Final Integration.
     *
     * Tenant-wide task listing for managers/admins: same filter set as
     * findByTenantId() (search/status/priority/assignee) plus a
     * due-date bucket ('today'|'upcoming'|'overdue') and optional
     * linked-record filters. The 'overdue' bucket reuses the exact
     * predicate findOverdueForTenant()/TaskService::isOverdue() already
     * use (open + due_date < today) rather than a second definition.
     *
     * Ordering puts overdue tasks first, then nearest due date — a
     * team-view-only order that doesn't touch findByTenantId()'s
     * existing Part 1 ordering used by the individual task list.
     *
     * @return array{rows: array, total: int}
     */
    public function findTeamTasksForTenant(
        int $tenantId,
        int $limit,
        int $offset,
        ?string $search,
        ?string $status,
        ?string $priority,
        ?int $assignedTo,
        ?string $dueFilter,
        ?int $contactId,
        ?int $dealId,
        ?int $ticketId,
        string $today
    ): array {
        $where  = 'tasks.tenant_id = :tenant_id';
        $params = ['tenant_id' => $tenantId];

        if ($search !== null && $search !== '') {
            $where .= ' AND (tasks.title LIKE :search OR tasks.description LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }
        if ($status !== null && $status !== '') {
            $where .= ' AND tasks.status = :status';
            $params['status'] = $status;
        }
        if ($priority !== null && $priority !== '') {
            $where .= ' AND tasks.priority = :priority';
            $params['priority'] = $priority;
        }
        if ($assignedTo !== null) {
            $where .= ' AND tasks.assigned_to = :assigned_to';
            $params['assigned_to'] = $assignedTo;
        }
        if ($contactId !== null) {
            $where .= ' AND tasks.contact_id = :contact_id';
            $params['contact_id'] = $contactId;
        }
        if ($dealId !== null) {
            $where .= ' AND tasks.deal_id = :deal_id';
            $params['deal_id'] = $dealId;
        }
        if ($ticketId !== null) {
            $where .= ' AND tasks.ticket_id = :ticket_id';
            $params['ticket_id'] = $ticketId;
        }

        if ($dueFilter === 'overdue') {
            // Same condition as findOverdueForTenant() — one definition.
            $where .= " AND tasks.status = 'open' AND tasks.due_date IS NOT NULL AND tasks.due_date < :today";
            $params['today'] = $today;
        } elseif ($dueFilter === 'today') {
            $where .= ' AND tasks.due_date = :today';
            $params['today'] = $today;
        } elseif ($dueFilter === 'upcoming') {
            $where .= ' AND tasks.due_date IS NOT NULL AND tasks.due_date > :today';
            $params['today'] = $today;
        }

        $countStmt = $this->db->prepare("SELECT COUNT(*) AS total FROM tasks WHERE {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetch()['total'];

        // Overdue-first, then nearest due date — team view's own order,
        // independent of findByTenantId()'s Part 1 ordering.
        $overdueRank = "(CASE WHEN tasks.status = 'open' AND tasks.due_date IS NOT NULL AND tasks.due_date < "
            . $this->db->quote($today) . " THEN 0 ELSE 1 END)";

        $stmt = $this->db->prepare(
            "SELECT tasks.*,
                    users.name AS assigned_to_name,
                    CONCAT(contacts.first_name, \" \", contacts.last_name) AS contact_name,
                    deals.title AS deal_title,
                    tickets.subject AS ticket_subject
             FROM tasks
             LEFT JOIN users ON users.id = tasks.assigned_to AND users.tenant_id = tasks.tenant_id
             LEFT JOIN contacts ON contacts.id = tasks.contact_id AND contacts.tenant_id = tasks.tenant_id
             LEFT JOIN deals ON deals.id = tasks.deal_id AND deals.tenant_id = tasks.tenant_id
             LEFT JOIN tickets ON tickets.id = tasks.ticket_id AND tickets.tenant_id = tasks.tenant_id
             WHERE {$where}
             ORDER BY {$overdueRank}, (tasks.due_date IS NULL), tasks.due_date ASC, tasks.updated_at DESC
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
     * Sprint 06, Module 2, Part 3 — total/open/completed counts for the
     * team view's summary strip. Overdue is intentionally not computed
     * here: it's sourced from TaskService::getOverdueSummary() (Part 2)
     * so there's exactly one overdue definition in the codebase.
     */
    public function countsForTenant(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_count
             FROM tasks
             WHERE tenant_id = :tenant_id"
        );
        $stmt->execute(['tenant_id' => $tenantId]);
        $row = $stmt->fetch();

        return [
            'total'     => (int) ($row['total'] ?? 0),
            'open'      => (int) ($row['open_count'] ?? 0),
            'completed' => (int) ($row['completed_count'] ?? 0),
        ];
    }

    /**
     * Open tasks past due for this tenant — the same due_date + status
     * condition TaskService::isOverdue() checks per-row, expressed once
     * here for the list/count queries so both use one definition.
     */
    public function findOverdueForTenant(int $tenantId, string $today): array
    {
        $stmt = $this->db->prepare(
            "SELECT tasks.*,
                    users.name AS assigned_to_name
             FROM tasks
             LEFT JOIN users ON users.id = tasks.assigned_to AND users.tenant_id = tasks.tenant_id
             WHERE tasks.tenant_id = :tenant_id
               AND tasks.status = 'open'
               AND tasks.due_date IS NOT NULL
               AND tasks.due_date < :today
             ORDER BY tasks.due_date ASC"
        );
        $stmt->execute(['tenant_id' => $tenantId, 'today' => $today]);
        return $stmt->fetchAll();
    }
}
