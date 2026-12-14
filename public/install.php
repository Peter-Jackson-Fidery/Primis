<?php
require_once __DIR__ . '/../config/database.php';

$message = '';
$error = '';
$installationBlocked = false;
try {
    $exists = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
    if ($exists) {
        $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($count > 0) {
            $installationBlocked = true;
            $error = 'The installer is disabled because this database already contains user accounts. It cannot be used to modify or overwrite an existing PRIMIS installation.';
        }
    }
} catch (Throwable $e) {
    // A missing users table is expected for a fresh installation.
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$installationBlocked) {
    try {
        $sqlFile = __DIR__ . '/../database/primis.sql';
        if (!is_file($sqlFile)) throw new RuntimeException('Database SQL file was not found.');
        $sql = file_get_contents($sqlFile);
        $pdo->exec($sql);
        $message = 'Database installation completed successfully. You can now sign in with username admin and the default password Admin@123.';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PRIMIS Database Installer</title><style>body{font-family:Arial,sans-serif;background:#f4f7fb;margin:0;padding:40px}.card{max-width:680px;margin:40px auto;background:#fff;padding:32px;border-radius:14px;box-shadow:0 8px 30px #0001}button{background:#1769e0;color:#fff;border:0;padding:12px 20px;border-radius:8px;cursor:pointer}.ok{background:#e9f8ef;padding:14px;border-radius:8px;color:#176b35}.err{background:#fdecec;padding:14px;border-radius:8px;color:#a11}</style></head><body><div class="card"><h1>ICT PRIMIS Database Installer</h1><p>This fresh-install utility recreates PRIMIS tables and loads initial data. Do not use it on a production database containing data you need.</p><?php if($message):?><div class="ok"><?=htmlspecialchars($message)?></div><p><a href="login.php">Go to Login</a></p><?php endif;?><?php if($error):?><div class="err"><strong>Installation failed:</strong><br><?=htmlspecialchars($error)?></div><?php endif;?><?php if(!$installationBlocked): ?><form method="post"><button type="submit">Install Database</button></form><?php else: ?><p><a href="login.php">Go to Login</a></p><?php endif; ?><p><small>Warning: existing PRIMIS tables with the same names will be replaced. Back up important data first.</small></p></div></body></html>
