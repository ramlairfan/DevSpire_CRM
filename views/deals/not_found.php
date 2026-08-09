<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Deal Not Found - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Deal Not Found</p>
        <?php $activeNav = 'deals'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <h2>Deal not found</h2>
        <p class="subtitle">This deal doesn't exist, or doesn't belong to your organization.</p>
        <a href="index.php?route=deals" class="btn-primary">&larr; Back to Deals</a>
    </main>
</div>

</body>
</html>
