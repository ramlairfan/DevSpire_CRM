<?php
$messages = [
    'expired' => 'This setup link has expired. Please contact support for a new one.',
    'used'    => 'This setup link has already been used.',
    'missing' => 'No setup link was provided.',
    'invalid' => 'This setup link is invalid.',
];
$message = $messages[$reason] ?? $messages['invalid'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Setup Link Issue - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Workspace Setup</p>
    </header>

    <main class="card">
        <div id="formAlert" class="alert alert-error"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>

        <p class="subtitle">If you believe this is a mistake, contact whoever set up your organization, or your account administrator.</p>

        <a href="index.php?route=login" class="btn-primary btn-link">Go to Login</a>
    </main>
</div>

</body>
</html>
