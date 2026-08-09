<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Tenants - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Super Admin &mdash; All Tenants</p>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Organizations</h2>
            <a href="index.php?route=onboard" class="btn-primary btn-link">+ New Tenant</a>
        </div>

        <table class="data-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Organization</th>
                    <th>Industry</th>
                    <th>Status</th>
                    <th>Created</th>
                </tr>
            </thead>
            <tbody id="tenantsTableBody">
                <tr><td colspan="5">Loading...</td></tr>
            </tbody>
        </table>
    </main>
</div>

<script src="assets/js/app.js"></script>
</body>
</html>
