/**
 * assets/js/branding.js
 *
 * Sprint 02, Module 2 (CRM-1.4) Part 2 — Workspace Branding settings
 * page. Vanilla JS only, no external libraries, following the same
 * fetch()/CSRF/validation/alert conventions as assets/js/app.js
 * (csrfToken(), showAlert/hideAlert, showErrors/clearErrors are
 * defined there and reused here rather than duplicated).
 *
 * Handles:
 *   - Live preview of workspace name / support email / logo as the
 *     tenant admin types or picks a file, before anything is saved.
 *   - "Upload Logo" — uploads/replaces the logo immediately via its
 *     own request (separate from the Save button).
 *   - "Save" — updates workspace_name / support_email (and mirrors
 *     support_email into the hidden reply_to_email field Part 1's
 *     backend still requires, since that field is not part of this
 *     part's UI).
 */

const ALLOWED_LOGO_EXTENSIONS = ['png', 'jpg', 'jpeg', 'svg'];
const MAX_LOGO_BYTES = 2 * 1024 * 1024; // 2 MB

document.addEventListener('DOMContentLoaded', function () {
    const brandingForm = document.getElementById('brandingForm');
    if (!brandingForm) {
        return;
    }

    initLivePreview();
    initLogoUpload();
    initBrandingForm(brandingForm);
});

function initLivePreview() {
    const nameInput = document.getElementById('workspace_name');
    const emailInput = document.getElementById('support_email');
    const previewName = document.getElementById('previewWorkspaceName');
    const previewEmail = document.getElementById('previewSupportEmail');

    if (nameInput && previewName) {
        nameInput.addEventListener('input', function () {
            previewName.textContent = nameInput.value.trim() || 'Your Workspace Name';
        });
    }

    if (emailInput && previewEmail) {
        emailInput.addEventListener('input', function () {
            previewEmail.textContent = emailInput.value.trim() || 'support@yourcompany.com';
        });
    }

    const fileInput = document.getElementById('logo_file');
    if (fileInput) {
        fileInput.addEventListener('change', function () {
            const file = fileInput.files && fileInput.files[0];
            if (!file) {
                return;
            }

            const error = validateLogoFile(file);
            const errorEl = document.getElementById('err_logo');
            if (error) {
                if (errorEl) {
                    errorEl.textContent = error;
                }
                fileInput.value = '';
                return;
            }
            if (errorEl) {
                errorEl.textContent = '';
            }

            const reader = new FileReader();
            reader.onload = function (event) {
                setLogoPreview(document.getElementById('logoPreviewImg'), document.getElementById('logoPlaceholderText'), event.target.result);
                setLogoPreview(document.getElementById('previewLogoImg'), document.getElementById('previewPlaceholderText'), event.target.result);
            };
            reader.readAsDataURL(file);
        });
    }
}

function setLogoPreview(imgEl, placeholderEl, src) {
    if (imgEl) {
        imgEl.src = src;
        imgEl.hidden = false;
    }
    if (placeholderEl) {
        placeholderEl.hidden = true;
    }
}

function validateLogoFile(file) {
    const extension = (file.name.split('.').pop() || '').toLowerCase();
    if (ALLOWED_LOGO_EXTENSIONS.indexOf(extension) === -1) {
        return 'Only PNG, JPG, JPEG, and SVG files are allowed.';
    }
    if (file.size > MAX_LOGO_BYTES) {
        return 'Logo must be 2 MB or smaller.';
    }
    return null;
}

function initLogoUpload() {
    const uploadBtn = document.getElementById('uploadLogoBtn');
    const fileInput = document.getElementById('logo_file');
    const alertBox = document.getElementById('formAlert');
    if (!uploadBtn || !fileInput) {
        return;
    }

    uploadBtn.addEventListener('click', function () {
        const errorEl = document.getElementById('err_logo');
        if (errorEl) {
            errorEl.textContent = '';
        }
        hideAlert(alertBox);

        const file = fileInput.files && fileInput.files[0];
        if (!file) {
            if (errorEl) {
                errorEl.textContent = 'Please choose a logo file to upload.';
            }
            return;
        }

        const validationError = validateLogoFile(file);
        if (validationError) {
            if (errorEl) {
                errorEl.textContent = validationError;
            }
            return;
        }

        const formData = new FormData();
        formData.append('logo', file);
        formData.append('csrf_token', csrfToken());

        uploadBtn.disabled = true;
        uploadBtn.textContent = 'Uploading...';

        fetch('routes/tenant.php?action=upload-logo', {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken() },
            body: formData,
        })
            .then(function (response) {
                return response.json().then(function (data) {
                    return { status: response.status, body: data };
                });
            })
            .then(function (result) {
                if (result.body.success) {
                    const src = result.body.logo + '?t=' + Date.now();
                    setLogoPreview(document.getElementById('logoPreviewImg'), document.getElementById('logoPlaceholderText'), src);
                    setLogoPreview(document.getElementById('previewLogoImg'), document.getElementById('previewPlaceholderText'), src);
                    showAlert(alertBox, result.body.message || 'Logo uploaded successfully.', 'success');
                    fileInput.value = '';
                    return;
                }

                if (result.body.errors && errorEl) {
                    errorEl.textContent = result.body.errors.logo || result.body.message;
                }
                showAlert(alertBox, result.body.message || 'Failed to upload logo.', 'error');
            })
            .catch(function () {
                showAlert(alertBox, 'Network error. Please try again.', 'error');
            })
            .finally(function () {
                uploadBtn.disabled = false;
                uploadBtn.textContent = 'Upload Logo';
            });
    });
}

function initBrandingForm(form) {
    const saveBtn = document.getElementById('saveBrandingBtn');
    const alertBox = document.getElementById('formAlert');
    const replyToInput = document.getElementById('reply_to_email');

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors(form);
        hideAlert(alertBox);

        const values = {
            workspace_name: form.workspace_name.value.trim(),
            support_email: form.support_email.value.trim(),
            // reply_to_email isn't part of this part's UI (see brief); it's
            // kept in sync with support_email so Part 1's existing
            // required-field validation for it keeps working unattended.
            reply_to_email: replyToInput && replyToInput.value.trim() ? replyToInput.value.trim() : form.support_email.value.trim(),
        };

        const errors = validateBrandingForm(values);
        if (Object.keys(errors).length > 0) {
            showErrors(errors);
            return;
        }

        saveBtn.disabled = true;
        saveBtn.textContent = 'Saving...';

        fetch('routes/tenant.php?action=update-branding', {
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
                    if (replyToInput) {
                        replyToInput.value = values.reply_to_email;
                    }
                    showAlert(alertBox, result.body.message || 'Branding settings updated successfully.', 'success');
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
                saveBtn.disabled = false;
                saveBtn.textContent = 'Save';
            });
    });
}

function validateBrandingForm(values) {
    const errors = {};

    if (!values.workspace_name || values.workspace_name.length < 2) {
        errors.workspace_name = 'Workspace name is required (min 2 characters).';
    }

    if (!values.support_email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(values.support_email)) {
        errors.support_email = 'A valid support email is required.';
    }

    return errors;
}
