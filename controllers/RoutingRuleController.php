<?php

declare(strict_types=1);

class RoutingRuleController
{
    private $db;

    public function __construct()
    {
        $this->db = getDbConnection();
    }

    public function rulesPage()
    {
        $tenantId = Session::tenantId();
        
        // Get all routing rules for this tenant
        $stmt = $this->db->prepare("
            SELECT id, name, criteria, assigned_to, is_active, created_at
            FROM routing_rules
            WHERE tenant_id = ?
            ORDER BY created_at DESC
        ");
        $stmt->execute([$tenantId]);
        $rules = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Get team members for dropdown
        $stmtTeam = $this->db->prepare("
            SELECT id, name FROM users 
            WHERE tenant_id = ? 
            ORDER BY name ASC
        ");
        $stmtTeam->execute([$tenantId]);
        $teamMembers = $stmtTeam->fetchAll(PDO::FETCH_ASSOC);
        
        $csrfToken = Csrf::token();
        require __DIR__ . '/../views/leads/routing-rules.php';
    }
}