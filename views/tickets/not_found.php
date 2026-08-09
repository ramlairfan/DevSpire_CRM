<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Ticket Not Found - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Ticket Not Found</p>
        <?php $activeNav = 'tickets'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <h2>Ticket not found</h2>
        <p class="subtitle">This ticket doesn't exist, or doesn't belong to your organization.</p>
        <a href="index.php?route=tickets" class="btn-primary">&larr; Back to Tickets</a>
    </main>
</div>

</body>
</html>
