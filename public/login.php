<?php
require_once __DIR__ . '/../includes/functions.php';
if (auth_user()) {
    if (time() - (int)($_SESSION['last_activity'] ?? time()) >= 900) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) { $cookie = session_get_cookie_params(); setcookie(session_name(), '', time()-42000, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']); }
        session_destroy();
        redirect('login.php?reason=timeout');
    }
    redirect('dashboard.php');
}

$error = '';
$reason = (string)($_GET['reason'] ?? '');
$timedOut = ($reason === 'timeout');
$sessionInvalidated = in_array($reason, ['session_invalid','account_changed','permissions_changed','password_changed','account_removed'], true);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $pdo->beginTransaction();
    try {
        // Lock the user row during authentication so concurrent requests cannot bypass the five-attempt threshold.
        $stmt = $pdo->prepare("SELECT u.id,u.username,u.password,u.auth_version,u.must_change_password,u.password_changed_at,u.password_expires_at,u.created_at,u.updated_at,u.is_active,u.lock_status,u.failed_login_attempts,u.login_locked_until,CONCAT_WS(' ',e.firstname,e.middlename,e.surname) full_name, (SELECT r.role FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND ur.is_active=1 AND r.is_active=1 ORDER BY CASE r.role WHEN 'Super Administrator' THEN 0 WHEN 'System Administrator' THEN 0 WHEN 'Help Desk Manager/HICT' THEN 1 WHEN 'HICT' THEN 2 WHEN 'HICT Officer' THEN 3 ELSE 4 END, r.role LIMIT 1) AS role FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.username=? LIMIT 1 FOR UPDATE");
        // Sign in with the check number only (the username is always the employee's check number).
        $stmt->execute([$username]);
        $u = $stmt->fetch();

        if (!$u) {
            $pdo->commit();
            $error = 'danger:Access Denied: - Invalid check number or password.';
        } elseif (!empty($u['login_locked_until']) && strtotime((string)$u['login_locked_until']) > time()) {
            $pdo->commit();
            $error = 'warning:Your account has been temporarily locked due to multiple failed login attempts. Please wait 15 minutes before trying again.';
        } else {
            // An expired temporary lock automatically clears when the next login is attempted.
            if (!empty($u['login_locked_until']) && strtotime((string)$u['login_locked_until']) <= time()) {
                $pdo->prepare('UPDATE users SET failed_login_attempts=0, login_locked_until=NULL WHERE id=?')->execute([(int)$u['id']]);
                $u['failed_login_attempts'] = 0;
                $u['login_locked_until'] = null;
            }

            if (!password_verify($password, (string)$u['password'])) {
                $attempts = (int)($u['failed_login_attempts'] ?? 0) + 1;
                if ($attempts >= 5) {
                    $lockedUntil = date('Y-m-d H:i:s', time() + 15 * 60);
                    $pdo->prepare('UPDATE users SET failed_login_attempts=5, login_locked_until=? WHERE id=?')->execute([$lockedUntil, (int)$u['id']]);
                    $error = 'warning:Your account has been temporarily locked due to multiple failed login attempts. Please wait 15 minutes before trying again.';
                } else {
                    $pdo->prepare('UPDATE users SET failed_login_attempts=?, login_locked_until=NULL WHERE id=?')->execute([$attempts, (int)$u['id']]);
                    $error = 'danger:Access Denied: - Invalid check number or password.';
                }
                $pdo->commit();
            } else {
                // A correct password resets the consecutive-failure counter. A still-active lock was checked above,
                // so even a correct password cannot be used during the lockout window.
                $pdo->prepare('UPDATE users SET failed_login_attempts=0, login_locked_until=NULL WHERE id=?')->execute([(int)$u['id']]);
                if ((int)$u['is_active'] !== 1 || (int)($u['lock_status'] ?? 1) !== 1) {
                    $pdo->commit();
                    $error = 'warning:Access Denied: - Your account is locked or inactive. Please contact the System Administrator to request access.';
                } elseif (empty($u['role'])) {
                    $pdo->commit();
                    $error = 'warning:Access Denied: - Your account has no active role assigned. Please contact the System Administrator to request access.';
                } else {
                    $expiry = $u['password_expires_at'] ?: date('Y-m-d H:i:s', strtotime(($u['password_changed_at'] ?: $u['updated_at'] ?: $u['created_at']) . ' +90 days'));
                    $mustChange = ((int)($u['must_change_password'] ?? 0) === 1) || (strtotime((string)$expiry) <= time());
                    if ($mustChange && (int)($u['must_change_password'] ?? 0) !== 1) {
                        $pdo->prepare('UPDATE users SET must_change_password=1, password_expires_at=? WHERE id=?')->execute([$expiry, (int)$u['id']]);
                    } elseif (empty($u['password_expires_at']) && (int)($u['must_change_password'] ?? 0) !== 1) {
                        $pdo->prepare('UPDATE users SET password_changed_at=COALESCE(password_changed_at, updated_at, created_at), password_expires_at=? WHERE id=?')->execute([$expiry, (int)$u['id']]);
                    }
                    $pdo->commit();
                    // Transparent upgrade: legacy (bcrypt) hashes are re-hashed with Argon2id after a successful login.
                    try {
                        if (primis_password_needs_rehash((string)$u['password'])) {
                            $newHash = primis_hash_password($password);
                            $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([$newHash, (int)$u['id']]);
                            $u['password'] = $newHash;
                        }
                    } catch (Throwable $e) { error_log('PRIMIS Argon2id rehash skipped: ' . $e->getMessage()); }
                    session_regenerate_id(true);
                    $_SESSION['last_activity'] = time();
                    $_SESSION['user'] = [
                        'id'=>(int)$u['id'], 'full_name'=>$u['full_name'],
                        'username'=>$u['username'], 'role'=>$u['role'], 'auth_version'=>(int)($u['auth_version'] ?? 1), 'password_fingerprint'=>hash('sha256', (string)$u['password']), 'must_change_password'=>$mustChange ? 1 : 0,
                        'password_expires_at'=>$expiry,
                        'authorization_fingerprint'=>primis_authorization_fingerprint((int)$u['id'])
                    ];
                    redirect($mustChange ? 'change-password.php?required=1' : 'dashboard.php');
                }
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('PRIMIS login authentication error: ' . $e->getMessage());
        http_response_code(503);
        exit('Login is temporarily unavailable. Please try again shortly.');
    }
}
$title='Login';
require __DIR__ . '/../includes/header.php';
?>
<div class="auth-layout container-fluid p-0">
    <section class="auth-brand p-0">
        <div class="login-slideshow" aria-label="ICT Help Desk slideshow">
            <div class="login-slide active"><img src="assets/img/login-slides/slide-1.jpg" alt="ICT support"></div>
            <div class="login-slide"><img src="assets/img/login-slides/slide-2.jpg" alt="Network services"></div>
            <div class="login-slide"><img src="assets/img/login-slides/slide-3.jpg" alt="Service desk operations"></div>
            <div class="login-slide"><img src="assets/img/login-slides/slide-4.jpg" alt="Digital workplace"></div>
            <div class="login-slide"><img src="assets/img/login-slides/slide-5.jpg" alt="Regional ICT services"></div>
            <div class="login-slide-overlay"></div>
            <div class="auth-brand-inner">
                <div class="auth-brand-badge"><span>✦</span> Shinyanga Regional Integrated Management Information System</div>
                <h1>Simplifying Management, <span>Improving Service Delivery.</span><br>Keep work moving.</h1>
                <p style="font-style: italic; text-align: center; font-size: 0.9rem;">
    Building a more efficient, integrated and responsive Shinyanga Regional Secretariat through digital innovation, effective management and excellence in service delivery.
</p>
                <div class="feature-row">
                    <div class="feature"><span class="feature-icon">＋</span><span>Integrated Services</span></div>
                    <div class="feature"><span class="feature-icon">✓</span><span>Efficient Management</span></div>
                    <div class="feature"><span class="feature-icon">⌕</span><span>Enhanced Digital Services</span></div>
                </div>
                <div class="login-slide-dots" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span></div>
            </div>
        </div>
    </section>
    <section class="auth-form-panel">
        <button type="button" class="theme-toggle theme-toggle-auth" data-theme-toggle aria-label="Switch to dark theme" title="Switch to dark theme" aria-pressed="false"><i class="fa fa-moon-o" aria-hidden="true"></i></button>
        <div class="login-card">
           
            
            
            
            
            <div class="login-logo">
    <img src="assets/img/login-logo/government.png" alt="Government of Tanzania Logo">
</div>
<p class="login-subtitle text-center fw-semibold">(PRIMIS)</p>

            <?php if ($timedOut): ?><div class="alert alert-warning">Your session expired after 15 minutes of inactivity. Please sign in again.</div><?php elseif ($sessionInvalidated): ?><div class="alert alert-warning">Your session was ended because your account details or access permissions changed. Please sign in again.</div><?php endif; ?>
            <?php if ($error): [$alertType,$alertMessage]=array_pad(explode(':',$error,2),2,$error); ?><div class="alert alert-<?= e($alertType==='warning'?'warning':'danger') ?> alert-dismissible fade show auth-error" role="alert"><?= e($alertMessage) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endif; ?>
            <form method="post" autocomplete="on">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <div class="mb-3"><label class="form-label" for="username">Check number</label><div class="input-wrap"><span class="input-icon" aria-hidden="true"><i class="fa fa-id-badge"></i></span><input id="username" class="form-control" name="username" placeholder="Enter your check number" autocomplete="username" required autofocus></div></div>
                <div class="mb-3"><label class="form-label" for="password">Password</label><div class="input-wrap"><span class="input-icon" aria-hidden="true"><i class="fa fa-lock"></i></span><input id="password" class="form-control" type="password" name="password" placeholder="Enter your password" autocomplete="current-password" required><button type="button" class="password-toggle" data-password-toggle="#password" aria-label="Show password"><i class="fa fa-eye" aria-hidden="true"></i></button></div></div>
                <div class="d-flex justify-content-between align-items-center small mb-3"><label class="remember"><input type="checkbox" name="remember" value="1"> Remember me</label><a class="forgot" href="#" onclick="return false;">Forgot password?</a></div>
                <button class="btn btn-primary w-100 py-2 fw-semibold" type="submit">Sign in</button>
            </form>
            <div class="help-note">For account or password assistance, contact the Regional Secretariat ICT Unit.</div>
        </div>
    </section>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
