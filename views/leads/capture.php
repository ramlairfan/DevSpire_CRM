<?php if (!defined('DEVSPIRE_LOADED')) exit; ?>

<div class="container mt-5">
    <div class="row justify-content-center">
        <div class="col-md-6">
            <h2>Get in Touch</h2>
            <form method="POST" action="routes/lead_capture.php" class="mt-4">
                <input type="hidden" name="tenant_id" value="<?php echo htmlspecialchars($_GET['tenant']); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                
                <div class="form-group">
                    <label>Full Name *</label>
                    <input type="text" name="name" class="form-control" required>
                </div>
                
                <div class="form-group">
                    <label>Email *</label>
                    <input type="email" name="email" class="form-control" required>
                </div>
                
                <div class="form-group">
                    <label>Phone</label>
                    <input type="tel" name="phone" class="form-control">
                </div>
                
                <div class="form-group">
                    <label>Company</label>
                    <input type="text" name="company" class="form-control">
                </div>
                
                <div class="form-group">
                    <label>Message</label>
                    <textarea name="message" class="form-control" rows="5"></textarea>
                </div>
                
                <button type="submit" class="btn btn-primary btn-block">Send</button>
            </form>
        </div>
    </div>
</div>