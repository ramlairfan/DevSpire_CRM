<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Task Not Found - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Task Not Found</p>
        <?php $activeNav = 'tasks'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <h2>Task not found</h2>
        <p class="subtitle">This task doesn't exist, or doesn't belong to your organization.</p>
        <a href="index.php?route=tasks" class="btn-primary">&larr; Back to Tasks</a>
    </main>
</div>

</body>
</html>
