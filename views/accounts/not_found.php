<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Account Not Found - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Account Not Found</p>
        <?php $activeNav = 'accounts'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <p class="empty-state">This account does not exist, or does not belong to your organization.</p>
        <div class="card-toolbar" style="justify-content:center;">
            <a href="index.php?route=accounts" class="btn-primary">Back to Accounts</a>
        </div>
    </main>
</div>

</body>
</html>
