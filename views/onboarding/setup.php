<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Finish Setup - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Finish Setting Up Your Workspace</p>
    </header>

    <main class="card">
        <h2>Complete Your Organization Profile</h2>
        <p class="subtitle">Almost done — confirm a few details so <?= htmlspecialchars($tenant['organization_name'], ENT_QUOTES, 'UTF-8') ?> is ready to use.</p>

        <div id="formAlert" class="alert" hidden></div>

        <form id="onboardingSetupForm" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" id="setup_token" value="<?= htmlspecialchars($rawToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-group">
                <label for="organization_name">Organization Name</label>
                <input type="text" id="organization_name" name="organization_name" value="<?= htmlspecialchars($tenant['organization_name'], ENT_QUOTES, 'UTF-8') ?>">
                <span class="field-error" id="err_organization_name"></span>
            </div>

            <div class="form-group">
                <label for="industry">Industry</label>
                <select id="industry" name="industry">
                    <option value="">Select industry</option>
                    <?php foreach (['Software', 'Healthcare', 'Education', 'Retail', 'Other'] as $option): ?>
                        <option value="<?= htmlspecialchars($option, ENT_QUOTES, 'UTF-8') ?>" <?= ($tenant['industry'] ?? '') === $option ? 'selected' : '' ?>><?= htmlspecialchars($option, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="field-error" id="err_industry"></span>
            </div>

            <hr class="divider">

            <div class="form-group">
                <label for="timezone">Timezone</label>
                <select id="timezone" name="timezone">
                    <?php foreach (['UTC', 'America/New_York', 'America/Los_Angeles', 'America/Chicago', 'Europe/London', 'Europe/Berlin', 'Asia/Karachi', 'Asia/Dubai', 'Asia/Kolkata', 'Asia/Singapore', 'Australia/Sydney'] as $tz): ?>
                        <option value="<?= htmlspecialchars($tz, ENT_QUOTES, 'UTF-8') ?>" <?= ($tenant['timezone'] ?? 'UTC') === $tz ? 'selected' : '' ?>><?= htmlspecialchars($tz, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="field-error" id="err_timezone"></span>
            </div>

            <div class="form-group">
                <label for="currency">Currency</label>
                <select id="currency" name="currency">
                    <?php foreach (['USD', 'EUR', 'GBP', 'PKR', 'INR', 'AED', 'AUD', 'CAD'] as $cur): ?>
                        <option value="<?= htmlspecialchars($cur, ENT_QUOTES, 'UTF-8') ?>" <?= ($tenant['currency'] ?? 'USD') === $cur ? 'selected' : '' ?>><?= htmlspecialchars($cur, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="field-error" id="err_currency"></span>
            </div>

            <div class="form-group">
                <label for="language">Language</label>
                <select id="language" name="language">
                    <?php foreach (['en' => 'English', 'ur' => 'Urdu', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German', 'ar' => 'Arabic'] as $code => $label): ?>
                        <option value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>" <?= ($tenant['language'] ?? 'en') === $code ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="field-error" id="err_language"></span>
            </div>

            <button type="submit" id="onboardingSubmitBtn" class="btn-primary">Finish Setup</button>
        </form>
    </main>
</div>

<script src="assets/js/app.js"></script>
</body>
</html>
