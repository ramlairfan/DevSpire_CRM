<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Contact Not Found - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Contact Not Found</p>
        <?php $activeNav = 'contacts'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <p class="empty-state">This contact does not exist, or does not belong to your organization.</p>
        <div class="card-toolbar" style="justify-content:center;">
            <a href="index.php?route=contacts" class="btn-primary">Back to Contacts</a>
        </div>
    </main>
</div>

</body>
</html>
