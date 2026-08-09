<?php if (!defined('DEVSPIRE_LOADED')) exit; ?>

<div class="container mt-5">
    <h1>Pipeline Stages</h1>
    <button class="btn btn-primary" onclick="document.getElementById('addStageForm').style.display='block'">+ Add Stage</button>
    
    <table class="table table-striped mt-3">
        <thead>
            <tr>
                <th>Position</th>
                <th>Stage Name</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($stages as $stage): ?>
            <tr>
                <td><?php echo $stage['position']; ?></td>
                <td><?php echo htmlspecialchars($stage['name']); ?></td>
                <td><?php echo $stage['is_active'] ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-danger">Inactive</span>'; ?></td>
                <td>
                    <button class="btn btn-sm btn-warning">Edit</button>
                    <button class="btn btn-sm btn-danger">Delete</button>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div id="addStageForm" style="display:none;" class="mt-3">
    <form method="POST" action="routes/pipeline.php">
        <input type="hidden" name="action" value="add_stage">
        <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
        <input type="text" name="name" placeholder="Stage Name" required class="form-control mb-2">
        <button type="submit" class="btn btn-success">Add Stage</button>
    </form>
</div>