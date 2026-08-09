<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Pipeline Settings - DevSpire CRM</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="page page-wide">
    <header class="page-header">
        <h1>DevSpire CRM</h1>
        <p>Pipeline Settings</p>
        <?php $activeNav = 'pipeline'; require __DIR__ . '/../partials/nav.php'; ?>
    </header>

    <main class="card">
        <div class="card-toolbar">
            <h2>Pipeline Stages</h2>
            <a href="index.php?route=deals" class="btn-secondary">&larr; Back to Deals</a>
        </div>
        <p class="subtitle">Drag a row's handle to reorder stages. Deals flow left to right through these stages on the Deals board.</p>

        <div id="formAlert" class="alert" style="display:none;"></div>

        <table class="data-table" id="stagesTable">
            <thead>
                <tr>
                    <th style="width:24px;"></th>
                    <th>Stage Name</th>
                    <th>Probability</th>
                    <th>Color</th>
                    <th>Type</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="stagesTableBody">
                <tr><td colspan="6" class="empty-state">Loading stages&hellip;</td></tr>
            </tbody>
        </table>

        <hr class="divider">

        <h3>Add a Stage</h3>
        <form id="stageForm" novalidate>
            <input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" id="stage_id" value="">

            <div class="form-grid">
                <div class="form-group">
                    <label for="stage_name">Stage Name *</label>
                    <input type="text" id="stage_name" name="stage_name" placeholder="e.g. Demo Scheduled">
                    <span class="field-error" id="err_stage_name"></span>
                </div>

                <div class="form-group">
                    <label for="probability">Win Probability (%)</label>
                    <input type="number" id="probability" name="probability" min="0" max="100" value="0">
                    <span class="field-error" id="err_probability"></span>
                </div>

                <div class="form-group">
                    <label for="color">Color</label>
                    <input type="color" id="color" name="color" value="#0e7c86">
                    <span class="field-error" id="err_color"></span>
                </div>

                <div class="form-group">
                    <label for="stage_type">Stage Type</label>
                    <select id="stage_type" name="stage_type">
                        <option value="open">Open (in-progress)</option>
                        <option value="won">Closed Won (terminal)</option>
                        <option value="lost">Closed Lost (terminal)</option>
                    </select>
                </div>
            </div>

            <button type="submit" class="btn-primary" id="stageSubmitBtn">Add Stage</button>
            <button type="button" class="btn-secondary" id="stageCancelEditBtn" style="display:none;">Cancel</button>
        </form>
    </main>
</div>

<!-- Delete confirmation / reassign modal -->
<div class="modal-overlay" id="deleteStageModal" style="display:none;">
    <div class="modal-box">
        <h3>Delete Stage</h3>
        <p id="deleteStageMessage">Are you sure you want to delete this stage?</p>
        <div class="form-group" id="reassignGroup" style="display:none;">
            <label for="reassign_to_stage_id">Move its deals to</label>
            <select id="reassign_to_stage_id"></select>
        </div>
        <div class="modal-actions">
            <button type="button" class="btn-secondary" id="deleteStageCancelBtn">Cancel</button>
            <button type="button" class="btn-danger" id="deleteStageConfirmBtn">Delete</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/pipeline.js"></script>
</body>
</html>
