<?php
require_once __DIR__ . '/../includes/auth.php'; require_login();
require_once __DIR__ . '/../includes/settings_employees.php';
/*
 * User Profile (shown in the shared pop-up window, profile.php?modal=1, or as a page).
 * Profile > Update my information: the employee corrects his/her own details ONCE; afterwards only the administrator can
 * (Settings > Employees, which can also allow one more update). See employee_self_update().
 */
$userId = (int)(current_user_id() ?? 0);
$isModal = isset($_GET['modal']);
$notice = ''; $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'self_update') {
    verify_csrf();
    try {
        employee_self_update($pdo, $userId, $_POST); $notice = 'Your information has been saved. Any further changes are made by the administrator.';
        if (!$isModal) { flash('success', 'Thank you. ' . $notice); redirect('dashboard.php'); }   // the compulsory full-page form: go on into PRIMIS
    }
    catch (RuntimeException $e) { $error = $e->getMessage(); }
    catch (Throwable $e) { error_log('PRIMIS self update: ' . $e->getMessage()); $error = 'Your information could not be saved. Please try again.'; }
}
$u=$pdo->prepare("SELECT u.username,e.id AS employee_id,e.check_no,e.firstname,e.middlename,e.surname,e.email_address,e.phone_number,e.title AS title_id,e.department AS department_id,e.work_station AS station_id,e.office_location AS office_id,e.self_updated_at,(SELECT GROUP_CONCAT(r.role ORDER BY r.role SEPARATOR ', ') FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND ur.is_active=1 AND r.is_active=1) AS role,t.title,d.name department,ws.name work_station,o.office_no FROM users u LEFT JOIN employees e ON e.id=u.employee_id LEFT JOIN titles t ON t.id=e.title LEFT JOIN departments d ON d.id=e.department LEFT JOIN work_stations ws ON ws.id=e.work_station LEFT JOIN office_locations o ON o.id=e.office_location WHERE u.id=?");
$u->execute([$userId]); $p=$u->fetch() ?: [];
$hasEmployee = !empty($p['employee_id']);
$canSelfUpdate = $hasEmployee && $p['self_updated_at'] === null;
// In the pop-up the form opens on request; as a page (where every other page leads until it is done) it is always the form.
$editing = $canSelfUpdate && (!$isModal || $error !== '' || isset($_GET['edit']));
$fullName = trim(preg_replace('/\s+/', ' ', ($p['firstname']??'').' '.($p['middlename']??'').' '.($p['surname']??'')));
$items = [['Username','fa-user',$p['username']??''],['Check Number','fa-id-badge',$p['check_no']??''],['Title','fa-briefcase',$p['title']??''],['Department','fa-sitemap',$p['department']??''],['Work Station','fa-map-marker',$p['work_station']??''],['Office','fa-building-o',$p['office_no']??''],['Email','fa-envelope-o',$p['email_address']??''],['Phone','fa-phone',$p['phone_number']??'']];

/** The read-only details, the update status and (once) the button to update. */
$view = static function () use ($p, $items, $fullName, $canSelfUpdate, $hasEmployee, $notice): void { ?>
<?php if ($notice): ?><div class="alert alert-success py-2"><i class="fa fa-check-circle me-1"></i><?=e($notice)?></div><?php endif; ?>
<?php $photo = !empty($p['employee_id']) ? emp_photo_url((int)$p['employee_id']) : ''; ?>
<div class="d-flex align-items-center gap-3 mb-3"><?php if ($photo !== ''): ?><img class="profile-photo" src="<?=e($photo)?>" alt="Passport photo of <?=e($fullName)?>"><?php else: ?><div class="avatar profile-avatar"><?=e(strtoupper(substr($p['firstname']??'U',0,1)))?></div><?php endif; ?><div><h3 class="h5 mb-1"><?=e($fullName)?></h3><div class="text-muted"><?=e($p['role']??'')?></div></div></div>
<div class="row g-2">
<?php foreach ($items as $item): ?>
<div class="col-md-6 col-lg-4"><div class="border rounded p-2 px-3 h-100"><div class="small text-muted mb-1"><i class="fa <?=e($item[1])?> me-1"></i><?=e($item[0])?></div><div class="fw-semibold text-break"><?=e((string)$item[2] !== '' ? (string)$item[2] : '—')?></div></div></div>
<?php endforeach; ?>
</div>
<?php if ($canSelfUpdate): ?>
<div class="alert alert-info d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3 mb-0 py-2"><span><i class="fa fa-info-circle me-1"></i>Please check your details. You can correct them <strong>once</strong>; after that, changes are made by the administrator.</span>
<a class="btn btn-primary btn-sm" href="profile.php?modal=1&amp;edit=1" data-ajax-modal="profile.php?modal=1&amp;edit=1" data-modal-size="xl"><i class="fa fa-pencil me-1"></i>Update my information</a></div>
<?php elseif ($hasEmployee): ?>
<div class="alert alert-secondary mt-3 mb-0 py-2 small"><i class="fa fa-lock me-1"></i>You updated your information on <strong><?=e(date('d M Y, H:i', strtotime((string)$p['self_updated_at'])))?></strong>. Any further changes are made by the administrator.</div>
<?php endif;
};

/** The one-time update form. */
$form = static function (bool $modal) use ($pdo, $p, $error): void {
    [$titles, $depts, $stations, $offices] = emp_lookups($pdo, true);
    $v = static fn(string $k): string => (string)($_POST[$k] ?? ($p[$k] ?? ''));
    $sel = static fn(string $k, string $dbKey): string => (string)($_POST[$k] ?? ($p[$dbKey] ?? ''));
    $opts = static function (array $list, string $cur, string $blank): string { $h = '<option value="">' . e($blank) . '</option>'; foreach ($list as $id => $name) $h .= '<option value="' . (int)$id . '"' . ((string)$id === $cur ? ' selected' : '') . '>' . e((string)$name) . '</option>'; return $h; };
    ?>
<form method="post" action="<?= $modal ? 'profile.php?modal=1' : 'profile.php' ?>"<?= $modal ? ' data-modal-form' : '' ?> autocomplete="off">
<input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="self_update">
<?php if ($error): ?><div class="alert alert-danger py-2"><i class="fa fa-exclamation-triangle me-1"></i><?=e($error)?></div><?php endif; ?>
<div class="alert alert-warning py-2 small"><i class="fa fa-exclamation-circle me-1"></i>All fields are required. You can save these details <strong>only once</strong>. After saving, only the administrator can change them, so check everything carefully.</div>
<div class="row g-3">
  <div class="col-md-3"><label class="form-label">Check number</label><input class="form-control" value="<?=e((string)$p['check_no'])?>" disabled></div>
  <div class="col-md-3"><label class="form-label">First name</label><input class="form-control" value="<?=e((string)$p['firstname'])?>" disabled></div>
  <div class="col-md-3"><label class="form-label" for="suMid">Middle name <span class="text-danger">*</span></label><input class="form-control" id="suMid" name="middlename" maxlength="100" required value="<?=e($v('middlename'))?>"></div>
  <div class="col-md-3"><label class="form-label">Surname</label><input class="form-control" value="<?=e((string)$p['surname'])?>" disabled></div>
  <div class="col-md-7"><label class="form-label" for="suEmail">Email <span class="text-danger">*</span></label><input class="form-control" type="email" id="suEmail" name="email_address" maxlength="180" required value="<?=e($v('email_address'))?>"></div>
  <div class="col-md-5"><label class="form-label" for="suPhone">Phone <span class="text-danger">*</span></label><input class="form-control" id="suPhone" name="phone_number" maxlength="20" required pattern="\+?[0-9 ()\-]{7,20}" placeholder="e.g. 0712 345 678" value="<?=e($v('phone_number'))?>"></div>
  <div class="col-md-6"><label class="form-label" for="suTitle">Title <span class="text-danger">*</span></label><select class="form-select" id="suTitle" name="title" required><?=$opts($titles, $sel('title', 'title_id'), 'Select your title')?></select></div>
  <div class="col-md-6"><label class="form-label" for="suDept">Department <span class="text-danger">*</span></label><select class="form-select" id="suDept" name="department" required><?=$opts($depts, $sel('department', 'department_id'), 'Select your department')?></select></div>
  <div class="col-md-8"><label class="form-label" for="suStation">Work station <span class="text-danger">*</span></label><select class="form-select" id="suStation" name="work_station" required><?=$opts($stations, $sel('work_station', 'station_id'), 'Select your work station')?></select></div>
  <div class="col-md-4"><label class="form-label" for="suOffice">Office <span class="text-danger">*</span></label><select class="form-select" id="suOffice" name="office_location" required><?=$opts($offices, $sel('office_location', 'office_id'), 'Select your office')?></select></div>
  <div class="col-12 small text-muted"><i class="fa fa-lock me-1"></i>Check number, first name and surname can only be corrected by the administrator.</div>
</div>
<div class="d-flex justify-content-end gap-2 mt-3"><?php if ($modal): ?><a class="btn btn-light" href="profile.php?modal=1" data-ajax-modal="profile.php?modal=1" data-modal-size="xl">Cancel</a><?php else: ?><a class="btn btn-light" href="logout.php" data-no-loading><i class="fa fa-sign-out me-1"></i>Log out</a><?php endif; ?><button class="btn btn-primary" type="submit"><i class="fa fa-save me-1"></i>Save my information</button></div>
</form>
<?php };

if (isset($_GET['modal'])):
?>
<div class="modal-header"><div><h2 class="modal-title fs-5"><?= $editing ? 'Update my information' : 'User Profile' ?></h2><p class="text-muted mb-0"><?= $editing ? 'Correct your details. You can do this once.' : 'Your PRIMIS account information.' ?></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><?php $editing ? $form(true) : $view(); ?></div>
<?php if (!$editing): ?><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div><?php endif; ?>
<?php exit; endif;
$title='User Profile';
require __DIR__ . '/../includes/header.php';
?>
<?php if ($editing): ?>
<div class="card profile-card"><div class="card-body">
<div class="d-flex align-items-start gap-3 mb-3"><span class="fs-3 text-primary"><i class="fa fa-id-card-o"></i></span><div><h2 class="h5 mb-1">Please update your personal information</h2><div class="text-muted small">Before you continue in PRIMIS, check your details and correct anything that is wrong. This is required once for every user.</div></div></div>
<?php $form(false); ?></div></div>
<?php else: ?>
<div class="card profile-card"><div class="card-body"><?php $view(); ?></div></div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
