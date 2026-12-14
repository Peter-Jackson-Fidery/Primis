<?php
require_once __DIR__ . '/../includes/auth.php'; require_login();
http_response_code(403);
$title = 'Access Denied';
require __DIR__ . '/../includes/header.php';
?>
<section class="container py-5 text-center"><div class="card border-0 shadow-sm mx-auto" style="max-width:620px"><div class="card-body p-5"><i class="fa fa-shield text-danger" style="font-size:3rem" aria-hidden="true"></i><h1 class="h3 mt-3">Access Denied</h1><p class="text-muted">You do not have permission to access this page.</p><a class="btn btn-primary" href="dashboard.php">Return to Dashboard</a></div></div></section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
