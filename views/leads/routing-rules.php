<?php if (!defined('DEVSPIRE_LOADED')) exit; ?>

<div class="container mt-5">
    <div class="d-flex justify-content-between mb-3">
        <h1>Lead Routing Rules</h1>
        <button class="btn btn-primary" onclick="document.getElementById('addRuleForm').style.display='block'">+ Add Rule</button>
    </div>
    
    <table class="table table-striped">
        <thead>
            <tr>
                <th>Rule Name</th>
                <th>Assigned To</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rules as $rule): ?>
            <tr>
                <td><?php echo htmlspecialchars($rule['name']); ?></td>
                <td><?php echo htmlspecialchars($rule['assigned_to']); ?></td>
                <td><?php echo $rule['is_active'] ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-danger">Inactive</span>'; ?></td>
                <td>
                    <button class="btn btn-sm btn-warning">Edit</button>
                    <button class="btn btn-sm btn-danger">Delete</button>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div id="addRuleForm" style="display:none;" class="mt-4">
    <h3>Create New Routing Rule</h3>
    <form method="POST" action="routes/routing_rules.php" class="mt-3">
        <input type="hidden" name="action" value="create">
        <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
        
        <div class="form-group">
            <label>Rule Name</label>
            <input type="text" name="name" class="form-control" required>
        </div>
        
        <div class="form-group">
            <label>Assign To</label>
            <select name="assigned_to" class="form-control" required>
                <?php foreach ($teamMembers as $member): ?>
                <option value="<?php echo $member['id']; ?>"><?php echo htmlspecialchars($member['name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        
        <div class="form-group">
            <label>Criteria (JSON)</label>
            <textarea name="criteria" class="form-control" rows="4" placeholder='{"source": "website", "status": "new"}' required></textarea>
        </div>
        
        <button type="submit" class="btn btn-success">Create Rule</button>
        <button type="button" class="btn btn-secondary" onclick="document.getElementById('addRuleForm').style.display='none'">Cancel</button>
    </form>
</div>