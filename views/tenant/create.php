<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Create Tenant - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Super Admin &mdash; Tenant Onboarding</p>
    </header>

    <main class="card">
        <h2>Create Organization</h2>
        <p class="subtitle">Provision a new isolated tenant workspace.</p>

        <div id="formAlert" class="alert" hidden></div>

        <form id="createTenantForm" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-group">
                <label for="organization_name">Organization Name</label>
                <input type="text" id="organization_name" name="organization_name" placeholder="e.g. ABC Software House">
                <span class="field-error" id="err_organization_name"></span>
            </div>

            <div class="form-group">
                <label for="industry">Industry</label>
                <select id="industry" name="industry">
                    <option value="">Select industry</option>
                    <option value="Software">Software</option>
                    <option value="Healthcare">Healthcare</option>
                    <option value="Education">Education</option>
                    <option value="Retail">Retail</option>
                    <option value="Other">Other</option>
                </select>
                <span class="field-error" id="err_industry"></span>
            </div>

            <hr class="divider">

            <div class="form-group">
                <label for="admin_name">Admin Name</label>
                <input type="text" id="admin_name" name="admin_name" placeholder="e.g. Ayesha Khan">
                <span class="field-error" id="err_admin_name"></span>
            </div>

            <div class="form-group">
                <label for="admin_email">Admin Email</label>
                <input type="email" id="admin_email" name="admin_email" placeholder="admin@company.com">
                <span class="field-error" id="err_admin_email"></span>
            </div>

            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" placeholder="Minimum 8 characters">
                <span class="field-error" id="err_password"></span>
            </div>

            <button type="submit" id="submitBtn" class="btn-primary">Create Tenant</button>
        </form>
    </main>
</div>

<script src="assets/js/app.js"></script>
</body>
</html>
