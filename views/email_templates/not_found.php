<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Template Not Found - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Template Not Found</p>
        <?php $activeNav = 'email-templates'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <p class="empty-state">This email template does not exist, or does not belong to your organization.</p>
        <div class="card-toolbar" style="justify-content:center;">
            <a href="index.php?route=email-templates" class="btn-primary">Back to Email Templates</a>
        </div>
    </main>
</div>

</body>
</html>
