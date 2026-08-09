<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Tenant Dashboard - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Workspace Provisioned</p>
    </header>

    <main class="card">
        <div class="success-banner">
            <h2>&#10003; Tenant Created Successfully</h2>
            <p>The workspace, default roles, and tenant administrator have all been provisioned.</p>
        </div>

        <ul class="summary-list">
            <li><strong>Tenant ID:</strong> <span id="summaryTenantId">-</span></li>
            <li><strong>Roles created:</strong> Tenant Admin, Manager, Sales Agent, Support Agent</li>
            <li><strong>Welcome email:</strong> logged (placeholder — SMTP arrives in a future sprint)</li>
        </ul>

        <a href="index.php?route=login" class="btn-primary btn-link">Log In to Your Workspace</a>
        <a href="index.php?route=tenants" class="btn-link">View All Tenants</a>
    </main>
</div>

<script>
    const params = new URLSearchParams(window.location.search);
    const tenantId = params.get('tenant_id');
    if (tenantId) {
        document.getElementById('summaryTenantId').textContent = tenantId;
    }
</script>
</body>
</html>
