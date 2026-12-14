<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/password_ui.php';
require_login();

$user = auth_user() ?? [];
$required = (int)($user['must_change_password'] ?? 0) === 1 || (($_GET['required'] ?? '') === '1');
$expired = $required && (int)($user['must_change_password'] ?? 0) === 1
    && (($_GET['reason'] ?? '') === 'expired' || (!empty($user['password_expires_at']) && strtotime((string)$user['password_expires_at']) <= time()));
$isModal = isset($_GET['modal']) && !$required;
$errors = [];
$changed = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $current = (string)($_POST['current_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    $s = $pdo->prepare('SELECT password FROM users WHERE id=?');
    $s->execute([current_user_id()]);
    $hash = $s->fetchColumn();
    if (!$hash || !password_verify($current, (string)$hash)) $errors[] = 'Current password is incorrect.';
    if ($msg = primis_password_policy_error($new)) $errors[] = $msg;
    if ($new !== $confirm) $errors[] = 'New password and confirmation do not match.';
    if (!$errors && hash_equals($current, $new)) $errors[] = 'The new password must be different from the current password.';
    if (!$errors) {
        try {
            $newHash = primis_hash_password($new);               // Argon2id
            $changedAt = date('Y-m-d H:i:s');
            $expiresAt = date('Y-m-d H:i:s', strtotime($changedAt . ' +90 days'));
            $pdo->prepare('UPDATE users SET password=?,must_change_password=0,password_changed_at=?,password_expires_at=?,auth_version=auth_version+1 WHERE id=?')
                ->execute([$newHash, $changedAt, $expiresAt, current_user_id()]);
            // Every other session is revoked (auth_version + password fingerprint changed); this one stays signed in.
            $av = $pdo->prepare('SELECT auth_version FROM users WHERE id=?');
            $av->execute([current_user_id()]);
            $_SESSION['user']['auth_version'] = (int)$av->fetchColumn();
            $_SESSION['user']['password_fingerprint'] = hash('sha256', $newHash);
            $_SESSION['user']['must_change_password'] = 0;
            $_SESSION['user']['password_expires_at'] = $expiresAt;
            if (function_exists('write_audit_log')) { try { write_audit_log('user.password_changed', 'User changed own password', (int)current_user_id()); } catch (Throwable $e) {} }
            $changed = true;
        } catch (Throwable $e) {
            $errors[] = 'Could not change the password: ' . $e->getMessage();
        }
    }
    if ($changed && !$isModal) { redirect($required ? 'dashboard.php' : 'change-password.php?done=1'); }
}

/** Shared form body: used by the profile modal, the forced-change modal and the standalone page. */
function cp_form(string $action, string $p, bool $modal, array $errors, bool $showCancel): void { ?>
    <?php if ($errors): ?><div class="alert alert-danger py-2"><ul class="mb-0 ps-3"><?php foreach ($errors as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <form method="post" action="<?= e($action) ?>" <?= $modal ? 'data-modal-form' : 'data-no-loading' ?> class="pw-form" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <?= pw_field('current_password', $p . 'current_password', 'Current password') ?>
        <?= pw_field('new_password', $p . 'new_password', 'New password', ['new' => true]) ?>
        <?= pw_meter() ?>
        <?= pw_field('confirm_password', $p . 'confirm_password', 'Confirm new password', ['confirm' => true]) ?>
        <div class="pw-signout">
            <input class="form-check-input" type="checkbox" id="<?= e($p) ?>signout" checked disabled>
            <label for="<?= e($p) ?>signout"><strong>Sign out of all other devices</strong><small>Ends your sessions in other browsers and on other devices.</small></label>
        </div>
        <div class="pw-actions">
            <?php if ($showCancel): ?><button type="button" class="btn btn-link pw-cancel" data-bs-dismiss="modal">Cancel</button><?php endif; ?>
            <button class="btn btn-primary pw-submit" type="submit" data-pw-submit disabled>Change password</button>
        </div>
    </form>
<?php }

if ($isModal) {
    if ($changed): ?>
<div class="modal-header"><h2 class="modal-title fs-5">Password changed</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><div class="alert alert-success mb-3"><i class="fa fa-check-circle me-1"></i> Your password has been changed. Other devices have been signed out, and your next 90-day expiry starts today.</div><div class="text-end"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Done</button></div></div>
<?php else: ?>
<div class="modal-header pw-modal-head"><h2 class="modal-title">Change password</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body pw-modal-body"><?php cp_form('change-password.php?modal=1', 'm_', true, $errors, true); ?></div>
<?php endif; exit; }

$title = $required ? ($expired ? 'Password Expired' : 'Change Initial Password') : 'Change Password';
require __DIR__ . '/../includes/header.php';
if ($required): ?>
<div class="modal fade" id="requiredPasswordModal" tabindex="-1" aria-modal="true" role="dialog" data-bs-backdrop="static" data-bs-keyboard="false"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
<div class="modal-header pw-modal-head"><div><h2 class="modal-title"><?= $expired ? 'Password expired' : 'Change initial password' ?></h2><p class="text-muted mb-0 small"><?= $expired ? 'Your password has expired after 90 days. Change it to continue using PRIMIS.' : 'You must change your initial password before using PRIMIS.' ?></p></div></div>
<div class="modal-body pw-modal-body"><?php cp_form('change-password.php?required=1', 'r_', false, $errors, false); ?></div>
</div></div></div>
<script>document.addEventListener("DOMContentLoaded",function(){var el=document.getElementById("requiredPasswordModal");if(el&&window.bootstrap&&bootstrap.Modal){bootstrap.Modal.getOrCreateInstance(el,{backdrop:"static",keyboard:false,focus:true}).show();}});</script>
<?php else: ?>
<div class="card pw-card"><div class="card-body">
    <h2 class="h4 mb-3">Change password</h2>
    <?php if (($_GET['done'] ?? '') === '1'): ?><div class="alert alert-success"><i class="fa fa-check-circle me-1"></i> Your password has been changed. Other devices have been signed out.</div><?php endif; ?>
    <?php cp_form('change-password.php', 'p_', false, $errors, false); ?>
</div></div>
<?php endif;
require __DIR__ . '/../includes/footer.php'; ?>
