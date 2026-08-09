/**
 * assets/js/app.js
 *
 * Vanilla JS only. Handles:
 *   - Client-side validation on the Create Tenant and Login forms
 *     (UX layer only; PHP re-validates everything server-side)
 *   - Submitting forms via fetch(), with the CSRF token the server
 *     rendered into each page's hidden #csrf_token field
 *   - Loading the tenant list table
 *   - Logging out
 */

document.addEventListener('DOMContentLoaded', function () {
    const createForm = document.getElementById('createTenantForm');
    if (createForm) {
        initCreateTenantForm(createForm);
    }

    const loginForm = document.getElementById('loginForm');
    if (loginForm) {
        initLoginForm(loginForm);
    }

    const logoutForm = document.getElementById('logoutForm');
    if (logoutForm) {
        initLogoutForm(logoutForm);
    }

    const onboardingSetupForm = document.getElementById('onboardingSetupForm');
    if (onboardingSetupForm) {
        initOnboardingSetupForm(onboardingSetupForm);
    }

    const tenantsTableBody = document.getElementById('tenantsTableBody');
    if (tenantsTableBody) {
        loadTenants(tenantsTableBody);
    }
});

function csrfToken() {
    const el = document.getElementById('csrf_token');
    return el ? el.value : '';
}

function initCreateTenantForm(form) {
    const submitBtn = document.getElementById('submitBtn');
    const alertBox = document.getElementById('formAlert');

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const values = {
            organization_name: form.organization_name.value.trim(),
            industry: form.industry.value.trim(),
            admin_name: form.admin_name.value.trim(),
            admin_email: form.admin_email.value.trim(),
            password: form.password.value,
        };

        const errors = validateTenantForm(values);
        if (Object.keys(errors).length > 0) {
            showErrors(errors);
            return;
        }

        submitBtn.disabled = true;
        submitBtn.textContent = 'Creating...';

        fetch('routes/tenant.php?action=create', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken(),
            },
            body: JSON.stringify(values),
        })
            .then(function (response) {
                return response.json().then(function (data) {
                    return { status: response.status, body: data };
                });
            })
            .then(function (result) {
                if (result.body.success) {
                    window.location.href = 'index.php?route=onboarded&tenant_id=' + encodeURIComponent(result.body.tenant_id);
                    return;
                }

                if (result.body.errors) {
                    showErrors(result.body.errors);
                }
                showAlert(alertBox, result.body.message || 'Something went wrong.', 'error');
            })
            .catch(function () {
                showAlert(alertBox, 'Network error. Please try again.', 'error');
            })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Create Tenant';
            });
    });
}

function initLoginForm(form) {
    const submitBtn = document.getElementById('loginSubmitBtn');
    const alertBox = document.getElementById('formAlert');

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const values = {
            organization_name: form.organization_name.value.trim(),
            email: form.email.value.trim(),
            password: form.password.value,
        };

        const errors = {};
        if (!values.organization_name) {
            errors.organization_name = 'Organization name is required.';
        }
        if (!values.email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(values.email)) {
            errors.email = 'A valid email address is required.';
        }
        if (!values.password) {
            errors.password = 'Password is required.';
        }
        if (Object.keys(errors).length > 0) {
            showErrors(errors);
            return;
        }

        submitBtn.disabled = true;
        submitBtn.textContent = 'Logging in...';

        fetch('routes/auth.php?action=login', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken(),
            },
            body: JSON.stringify(values),
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (data.success) {
                    window.location.href = data.redirect || 'index.php?route=dashboard';
                    return;
                }
                showAlert(alertBox, data.message || 'Login failed.', 'error');
            })
            .catch(function () {
                showAlert(alertBox, 'Network error. Please try again.', 'error');
            })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Log In';
            });
    });
}

/** Module 3 (CRM-1.1) Part 2 — first-time organization setup form. */
function initOnboardingSetupForm(form) {
    const submitBtn = document.getElementById('onboardingSubmitBtn');
    const alertBox = document.getElementById('formAlert');
    const tokenEl = document.getElementById('setup_token');

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const values = {
            token: tokenEl ? tokenEl.value : '',
            organization_name: form.organization_name.value.trim(),
            industry: form.industry.value,
            timezone: form.timezone.value,
            currency: form.currency.value,
            language: form.language.value,
        };

        const errors = validateOnboardingForm(values);
        if (Object.keys(errors).length > 0) {
            showErrors(errors);
            return;
        }

        submitBtn.disabled = true;
        submitBtn.textContent = 'Finishing...';

        fetch('routes/onboarding.php?action=complete', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken(),
            },
            body: JSON.stringify(values),
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (data.success) {
                    window.location.href = data.redirect || 'index.php?route=dashboard';
                    return;
                }

                if (data.errors) {
                    showErrors(data.errors);
                }
                showAlert(alertBox, data.message || 'Something went wrong.', 'error');
            })
            .catch(function () {
                showAlert(alertBox, 'Network error. Please try again.', 'error');
            })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Finish Setup';
            });
    });
}

function validateOnboardingForm(values) {
    const errors = {};

    if (!values.organization_name || values.organization_name.length < 2) {
        errors.organization_name = 'Organization name is required (min 2 characters).';
    }
    if (!values.industry) {
        errors.industry = 'Please select an industry.';
    }
    if (!values.timezone) {
        errors.timezone = 'Please select a timezone.';
    }
    if (!values.currency) {
        errors.currency = 'Please select a currency.';
    }
    if (!values.language) {
        errors.language = 'Please select a language.';
    }

    return errors;
}

function initLogoutForm(form) {
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        fetch('routes/auth.php?action=logout', {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken() },
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                window.location.href = data.redirect || 'index.php?route=login';
            })
            .catch(function () {
                window.location.href = 'index.php?route=login';
            });
    });
}

function validateTenantForm(values) {
    const errors = {};

    if (!values.organization_name || values.organization_name.length < 2) {
        errors.organization_name = 'Organization name is required (min 2 characters).';
    }

    if (!values.industry) {
        errors.industry = 'Please select an industry.';
    }

    if (!values.admin_name || values.admin_name.length < 2) {
        errors.admin_name = 'Admin name is required (min 2 characters).';
    }

    if (!values.admin_email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(values.admin_email)) {
        errors.admin_email = 'A valid email address is required.';
    }

    if (!values.password || values.password.length < 8) {
        errors.password = 'Password must be at least 8 characters.';
    }

    return errors;
}

function showErrors(errors) {
    Object.keys(errors).forEach(function (field) {
        const input = document.getElementById(field);
        const errorEl = document.getElementById('err_' + field);
        if (input) {
            input.closest('.form-group').classList.add('has-error');
        }
        if (errorEl) {
            errorEl.textContent = errors[field];
        }
    });
}

function clearErrors(form) {
    form.querySelectorAll('.field-error').forEach(function (el) {
        el.textContent = '';
    });
    form.querySelectorAll('.form-group').forEach(function (el) {
        el.classList.remove('has-error');
    });
}

function showAlert(alertBox, message, type) {
    alertBox.textContent = message;
    alertBox.className = 'alert alert-' + type;
    alertBox.hidden = false;
}

function hideAlert(alertBox) {
    alertBox.hidden = true;
}

function loadTenants(tbody) {
    fetch('routes/tenant.php?action=list')
        .then(function (response) { return response.json(); })
        .then(function (data) {
            if (!data.success || data.tenants.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5">No tenants yet.</td></tr>';
                return;
            }

            tbody.innerHTML = data.tenants.map(function (t) {
                return '<tr>'
                    + '<td>' + escapeHtml(t.id) + '</td>'
                    + '<td>' + escapeHtml(t.organization_name) + '</td>'
                    + '<td>' + escapeHtml(t.industry) + '</td>'
                    + '<td>' + escapeHtml(t.status) + '</td>'
                    + '<td>' + escapeHtml(t.created_at) + '</td>'
                    + '</tr>';
            }).join('');
        })
        .catch(function () {
            tbody.innerHTML = '<tr><td colspan="5">Failed to load tenants.</td></tr>';
        });
}

function escapeHtml(value) {
    const div = document.createElement('div');
    div.textContent = String(value);
    return div.innerHTML;
}
