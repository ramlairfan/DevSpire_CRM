<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Log In - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Sign in to your workspace</p>
    </header>

    <main class="card">
        <h2>Log In</h2>
        <p class="subtitle">Enter your organization and account details.</p>

        <div id="formAlert" class="alert" hidden></div>

        <form id="loginForm" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-group">
                <label for="organization_name">Organization Name</label>
                <input type="text" id="organization_name" name="organization_name" placeholder="e.g. ABC Software House">
                <span class="field-error" id="err_organization_name"></span>
            </div>

            <div class="form-group">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" placeholder="admin@company.com">
                <span class="field-error" id="err_email"></span>
            </div>

            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" placeholder="Your password">
                <span class="field-error" id="err_password"></span>
            </div>

            <button type="submit" id="loginSubmitBtn" class="btn-primary">Log In</button>
        </form>

        <p class="subtitle" style="margin-top:16px;">
            New organization? <a href="index.php?route=onboard">Create a tenant</a>.
        </p>
    </main>
</div>

<script src="assets/js/app.js"></script>
</body>
</html>
