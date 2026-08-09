/**
 * assets/js/email_tracking_settings.js
 *
 * Sprint 06, Module 1, Part 3 — Email Open/Click Tracking & Final
 * Integration. Vanilla JS only, same fetch()/CSRF/alert conventions
 * as assets/js/email_templates.js (csrfToken(), showAlert/hideAlert
 * are defined in assets/js/app.js and reused here, not duplicated).
 *
 * Loads the tenant's current open/click tracking toggles into the
 * "Email Tracking" section of the Email Templates page and saves
 * changes via routes/email_tracking.php.
 */

document.addEventListener('DOMContentLoaded', function () {
    const section = document.getElementById('trackingSettingsSection');
    if (!section) {
        return;
    }

    const opensCheckbox  = document.getElementById('trackEmailOpens');
    const clicksCheckbox = document.getElementById('trackEmailClicks');
    const saveBtn        = document.getElementById('saveTrackingSettingsBtn');
    const alertBox       = document.getElementById('formAlert');

    loadTrackingSettings();

    if (saveBtn) {
        saveBtn.addEventListener('click', function () {
            saveTrackingSettings();
        });
    }

    function loadTrackingSettings() {
        fetch('routes/email_tracking.php?action=get-tracking-settings')
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (!data.success || !data.settings) {
                    return;
                }
                opensCheckbox.checked  = !!data.settings.track_email_opens;
                clicksCheckbox.checked = !!data.settings.track_email_clicks;
            })
            .catch(function () {
                // Non-fatal: the page's template list still works even
                // if tracking settings fail to load.
            });
    }

    function saveTrackingSettings() {
        hideAlert(alertBox);
        saveBtn.disabled = true;

        fetch('routes/email_tracking.php?action=update-tracking-settings', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken(),
            },
            body: JSON.stringify({
                track_email_opens: opensCheckbox.checked,
                track_email_clicks: clicksCheckbox.checked,
            }),
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                saveBtn.disabled = false;
                if (!data.success) {
                    showAlert(alertBox, data.message || 'Unable to save tracking settings.', 'error');
                    return;
                }
                showAlert(alertBox, data.message || 'Tracking settings saved.', 'success');
            })
            .catch(function () {
                saveBtn.disabled = false;
                showAlert(alertBox, 'Network error. Please try again.', 'error');
            });
    }
});
