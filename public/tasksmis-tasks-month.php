<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/tasks_mail.php';
require_login();
if (!user_can('view_tasks_month')) { http_response_code(403); require __DIR__.'/access-denied.php'; exit; }
$canUpdate = user_can('update_tasks_month'); $errors=[]; $success='';
if ($_SERVER['REQUEST_METHOD']==='POST') { verify_csrf(); try { if (!user_can('update_tasks_month')) throw new RuntimeException('You do not have permission to update tasks month.');
 $id=(int)($_POST['id']??0); $month=(int)($_POST['month']??0); $year=(int)($_POST['year']??0); $deadline=trim((string)($_POST['task_deadline']??''));
 $dt = DateTime::createFromFormat('!Y-m-d\TH:i:s', $deadline);
 if (!$dt) { $dt = DateTime::createFromFormat('!Y-m-d\TH:i', $deadline); }
 $dateErrors = DateTime::getLastErrors();
 if ($id < 1 || $month < 1 || $month > 12 || $year < 2000 || $year > 2200 || !$dt || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
   throw new RuntimeException('Enter a valid month, year and deadline date/time.');
 }
 $deadlineValue = $dt->format('Y-m-d H:i:s');
 $q=$pdo->prepare('UPDATE tasksmis_month SET `month`=?,`year`=?,task_deadline=? WHERE id=?'); $q->execute([$month,$year,$deadlineValue,$id]);
 write_audit_log('tasksmis_month_updated','Updated Tasks Month record ID '.$id);
 // a month whose deadline is still ahead: tell every Budget Officer once (e-mail + SMS), see tm_window_open()
 $told = tm_window_open($pdo, (int)(current_user_id() ?? 0));
 $_SESSION['tasksmis_month_flash']='Tasks Month updated successfully.' . ($told ? ' ' . $told . ' Budget Officer(s) were told by e-mail and SMS that task creation is open.' : ''); redirect('tasksmis-tasks-month.php');
 } catch(Throwable $e){$errors[]=$e instanceof PDOException && str_contains($e->getMessage(),'Duplicate entry')?'A Tasks Month record already exists for the selected month and year.':$e->getMessage();} }
if(isset($_SESSION['tasksmis_month_flash'])){$success=(string)$_SESSION['tasksmis_month_flash'];unset($_SESSION['tasksmis_month_flash']);}
$rows=$pdo->query('SELECT tm.id,tm.month,mo.month_name,tm.`year`,tm.task_deadline,tm.is_active,st.status FROM tasksmis_month tm JOIN months mo ON mo.`month`=tm.`month` JOIN activity_statuses st ON st.id=tm.is_active ORDER BY tm.`year` DESC,tm.`month`')->fetchAll();
$monthOptions=$pdo->query('SELECT `month`,month_name FROM months ORDER BY `month`')->fetchAll();
$title='Tasks Month'; require_once __DIR__.'/../includes/header.php'; require __DIR__ . '/../includes/tasksmis_config_tabs.php'; ?>
<section class="page-content management-frame">
<?php foreach($errors as $err): ?><div class="alert alert-danger"><?=e($err)?></div><?php endforeach; ?><?php if($success): ?><div class="alert alert-success"><?=e($success)?></div><?php endif; ?>
<div class="card border-0 shadow-sm"><div class="card-body"><div class="table-responsive"><table id="tasksMonthTable" data-empty-message="No data available in table" class="table table-hover align-middle primis-data-table"><thead><tr><th>S/No.</th><th>Month</th><th>Year</th><th>Status</th><th>Deadline</th><th>Action</th></tr></thead><tbody>
<?php foreach($rows as $i=>$r): ?><tr><td><?=($i+1)?></td><td><?=e($r['month_name'])?></td><td><?= (int)$r['year']?></td><td><span class="badge <?= $r['status']==='Active'?'text-bg-success':'text-bg-secondary' ?>"><?=e($r['status'])?></span></td><td><?=e(date('Y-m-d H:i:s',strtotime($r['task_deadline'])))?></td><td><?php if($canUpdate): ?><button class="btn btn-sm btn-light" data-bs-toggle="modal" data-bs-target="#editTasksMonth<?= (int)$r['id']?>"><i class="fa fa-pencil"></i> Edit</button><?php else: ?><span class="text-muted small">No action allowed</span><?php endif; ?></td></tr>

<?php endforeach; ?><?php if(!$rows): ?><tr class="primis-empty-row"><td colspan="6" class="primis-empty-state">No data available in table</td></tr><?php endif; ?></tbody><tfoot><tr><th>S/No.</th><th>Month</th><th>Year</th><th>Status</th><th>Deadline</th><th>Action</th></tr></tfoot></table></div></div></div></section>

<?php if ($canUpdate): foreach ($rows as $r): ?>
<div class="modal fade" id="editTasksMonth<?= (int)$r['id']?>" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post"><div class="modal-header"><h2 class="modal-title fs-5">Edit Tasks Month</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="id" value="<?= (int)$r['id']?>"><div class="mb-3"><label class="form-label">Month</label><select name="month" class="form-select" required><?php foreach($monthOptions as $m): ?><option value="<?= (int)$m['month']?>" <?= (int)$m['month']===(int)$r['month']?'selected':''?>><?=e($m['month_name'])?></option><?php endforeach; ?></select></div><div class="mb-3"><label class="form-label">Year</label><input class="form-control" type="number" name="year" min="2000" max="2200" value="<?= (int)$r['year']?>" required></div><div class="mb-0"><label class="form-label">Deadline</label><input class="form-control" type="datetime-local" name="task_deadline" value="<?=e(date('Y-m-d\TH:i:s',strtotime($r['task_deadline'])))?>" step="1" required><div class="form-text">Enter both date and time in 24-hour format. Stored as YYYY-MM-DD HH:MM:SS, for example 2026-10-15 18:00:00.</div></div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary">Update</button></div></form></div></div></div>
<?php endforeach; endif; ?>
<?php require_once __DIR__.'/../includes/footer.php'; ?>
