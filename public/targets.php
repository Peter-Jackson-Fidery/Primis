<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_control.php';
require_login();

if (!user_can_any(['view_targets','manage_targets','create_target','update_target','delete_target','view_budget','view_budget_tasks','manage_budget_tasks'])) {
    http_response_code(403); require __DIR__ . '/access-denied.php'; exit;
}

$user = auth_user();
$userId = current_user_id();
$employeeStmt = $pdo->prepare('SELECT e.department FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? LIMIT 1');
$employeeStmt->execute([$userId]);
$departmentId = (int)($employeeStmt->fetchColumn() ?: 0);
$isBudgetOfficer = user_can_any(['view_targets','create_target','update_target','delete_target']);
$canCreate = user_can_any(['create_target','manage_targets']);
$canUpdate = user_can_any(['update_target','manage_targets']);
$canDelete = user_can_any(['delete_target','manage_targets']);
$canViewBudget = user_can_any(['view_budget','view_budget_tasks','manage_budget_tasks']);
// Budget creation control: once the creation deadline is reached (or the department is locked) targets and activities can no longer be created, edited or deleted.
$bcFy = bc_active_fy($pdo);
$bcStatus = ($bcFy && $departmentId > 0) ? bc_status($pdo, $departmentId, (int)$bcFy['id']) : null;
$bcClosed = $bcStatus !== null && !$bcStatus['open'];
$errors = [];
$success = '';

function target_status_id(PDO $pdo, string $status): int {
    $st=$pdo->prepare('SELECT id FROM activity_statuses WHERE status=? ORDER BY id LIMIT 1');
    $st->execute([$status]); return (int)$st->fetchColumn();
}
function target_objective_exists(PDO $pdo, int $id): bool {
    $st=$pdo->prepare("SELECT COUNT(*) FROM tasksmis_objectives o JOIN activity_statuses os ON os.id=o.is_active JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses fys ON fys.id=fy.is_active WHERE o.id=? AND os.status='Active' AND fys.status='Active'");
    $st->execute([$id]); return (int)$st->fetchColumn()>0;
}

if ($_SERVER['REQUEST_METHOD']==='POST') {
    verify_csrf();
    $action=(string)($_POST['action']??'');
    try {
        if ($action==='create_targets') {
            if (!$canCreate) throw new RuntimeException('You do not have permission to create targets.');
            if ($bcFy) bc_assert_open($pdo, $departmentId, $bcFy, 'create a target');
            if ($departmentId<1) throw new RuntimeException('Your employee account is not linked to a department. Contact the system administrator.');
            $objectiveId=(int)($_POST['objective_id']??0);
            if (!target_objective_exists($pdo,$objectiveId)) throw new RuntimeException('Select a valid active objective.');
            $codes=$_POST['target_code']??[]; $names=$_POST['target_name']??[];
            if (!is_array($codes)||!is_array($names)||count($codes)<1||count($codes)!==count($names)) throw new RuntimeException('Enter at least one target code and target name.');
            $activeId=target_status_id($pdo,'Active'); if (!$activeId) throw new RuntimeException('The Active value is missing from activity_statuses.');
            $rows=[]; $seen=[];
            foreach ($codes as $i=>$rawCode) {
                $code=trim((string)$rawCode); $name=trim((string)($names[$i]??''));
                if ($code===''||$name==='') throw new RuntimeException('Fill in every target code and target name before saving.');
                if (mb_strlen($code)>50||mb_strlen($name)>255) throw new RuntimeException('Target code must be at most 50 characters and target name at most 255 characters.');
                $rows[]=[$code,$name];
            }
            $pdo->beginTransaction();
            $ins=$pdo->prepare('INSERT INTO tasksmis_targets(target_code,target_name,objective_id,department_id,is_active) VALUES(?,?,?,?,?)');
            foreach ($rows as [$code,$name]) $ins->execute([$code,$name,$objectiveId,$departmentId,$activeId]);
            $pdo->commit(); write_audit_log('targets_created','Created '.count($rows).' target(s) for objective ID '.$objectiveId);
            $_SESSION['target_flash']='Successfully saved '.count($rows).' target(s).'; redirect('targets.php');
        } elseif ($action==='update_target') {
            if (!$canUpdate) throw new RuntimeException('You do not have permission to update targets.');
            if ($bcFy) bc_assert_open($pdo, $departmentId, $bcFy, 'edit a target');
            $id=(int)($_POST['target_id']??0); $objectiveId=(int)($_POST['objective_id']??0); $code=trim((string)($_POST['target_code']??'')); $name=trim((string)($_POST['target_name']??''));
            if ($id<1||!target_objective_exists($pdo,$objectiveId)||$code===''||$name==='') throw new RuntimeException('Complete all target fields using a valid active objective.');
            if (mb_strlen($code)>50||mb_strlen($name)>255) throw new RuntimeException('Target code must be at most 50 characters and target name at most 255 characters.');
            $st=$pdo->prepare("UPDATE tasksmis_targets t JOIN tasksmis_objectives old_o ON old_o.id=t.objective_id JOIN financial_years old_fy ON old_fy.id=old_o.financial_year JOIN activity_statuses old_fys ON old_fys.id=old_fy.is_active SET t.target_code=?,t.target_name=?,t.objective_id=? WHERE t.id=? AND t.department_id=? AND old_fys.status='Active'"); $st->execute([$code,$name,$objectiveId,$id,$departmentId]);
            if (!$st->rowCount()) { $check=$pdo->prepare('SELECT id FROM tasksmis_targets WHERE id=? AND department_id=?');$check->execute([$id,$departmentId]);if(!$check->fetchColumn())throw new RuntimeException('Target not found in your department.'); }
            write_audit_log('target_updated','Updated target '.$code); $_SESSION['target_flash']='Target updated successfully.'; redirect('targets.php');
        } elseif ($action==='delete_target') {
            if (!$canDelete) throw new RuntimeException('You do not have permission to delete targets.');
            if ($bcFy) bc_assert_open($pdo, $departmentId, $bcFy, 'delete a target');
            $id=(int)($_POST['target_id']??0);
            if ($id<1 || $departmentId<1) throw new RuntimeException('Invalid target or department.');
            $pdo->beginTransaction();
            $owned=$pdo->prepare("SELECT t.id,t.target_code FROM tasksmis_targets t JOIN tasksmis_objectives o ON o.id=t.objective_id JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses fys ON fys.id=fy.is_active WHERE t.id=? AND t.department_id=? AND fys.status='Active' FOR UPDATE");
            $owned->execute([$id,$departmentId]); $target=$owned->fetch(PDO::FETCH_ASSOC);
            if (!$target) throw new RuntimeException('Target not found in your department or it is already deleted.');
            // A target cannot be deleted while child activities remain because of the FK.
            // The confirmation modal explicitly warns that those child records will also be deleted.
            $delActivities=$pdo->prepare('DELETE FROM tasksmis_activities WHERE target_id=?');
            $delActivities->execute([$id]); $activityCount=$delActivities->rowCount();
            $delTarget=$pdo->prepare('DELETE FROM tasksmis_targets WHERE id=? AND department_id=?');
            $delTarget->execute([$id,$departmentId]);
            if (!$delTarget->rowCount()) throw new RuntimeException('Target could not be deleted.');
            $pdo->commit();
            write_audit_log('target_deleted','Deleted target '.$target['target_code'].' (ID '.$id.') and '.$activityCount.' linked activity record(s)');
            $_SESSION['target_flash']='Target and '.$activityCount.' linked activity record(s) deleted permanently.'; redirect('targets.php');
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[]=$ex instanceof PDOException && str_contains($ex->getMessage(),'Duplicate entry') ? 'A record conflicts with a database uniqueness rule. Target codes may be reused; check the financial year or other unique fields.' : $ex->getMessage();
    }
}
if ($bcClosed) { $canCreate = $canUpdate = $canDelete = false; }
if (isset($_SESSION['target_flash'])) { $success=(string)$_SESSION['target_flash']; unset($_SESSION['target_flash']); }

$activeFinancialYearStmt=$pdo->query("SELECT fy.financial_year FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1");
$activeFinancialYear=(string)($activeFinancialYearStmt->fetchColumn() ?: 'active financial year not set');
$objectives=$pdo->query("SELECT o.id,o.objective_code,o.objective_name FROM tasksmis_objectives o JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses os ON os.id=o.is_active JOIN activity_statuses fys ON fys.id=fy.is_active WHERE os.status='Active' AND fys.status='Active' ORDER BY fy.financial_year DESC,o.objective_code")->fetchAll(PDO::FETCH_ASSOC);
if ($departmentId>0) {
    $st=$pdo->prepare("SELECT t.id,t.target_code,t.target_name,t.objective_id,o.objective_code,o.objective_name,t.created_at FROM tasksmis_targets t JOIN tasksmis_objectives o ON o.id=t.objective_id JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses os ON os.id=o.is_active JOIN activity_statuses fys ON fys.id=fy.is_active WHERE t.department_id=? AND os.status='Active' AND fys.status='Active' ORDER BY o.objective_code,t.created_at DESC,t.id DESC");
    $st->execute([$departmentId]); $targets=$st->fetchAll(PDO::FETCH_ASSOC);
} else $targets=[];
$title='Targets';
require_once __DIR__ . '/../includes/header.php';
?>
<div class="page-content">
  <?php foreach($errors as $error): ?><div class="alert alert-danger alert-dismissible fade show" role="alert"><?=e($error)?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
  <?php if($success): ?><div class="alert alert-success alert-dismissible fade show" role="alert"><?=e($success)?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endif; ?>
  <?php if($departmentId<1): ?><div class="alert alert-warning">Your employee account is not linked to a department. Targets cannot be created or displayed until this is corrected.</div><?php endif; ?>
  <?php if($bcStatus): ?><div class="mb-2"><?=bc_control_alerts_html($bcStatus,bc_department_name($pdo,$departmentId),(string)$bcFy['financial_year'])?></div><?php endif; ?>
  <div class="settings-table-frame targets-table-frame">
    <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end"><?php if($canCreate): ?><div class="page-actions"><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#targetCreateModal"><i class="fa fa-plus me-1"></i> Add New Target</button></div><?php endif; ?></div>
    <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisTargetExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisTargetExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisTargetExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisTargetExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisTargetExport('print')">Print</button></div></div>
    <div class="row g-2 mb-3"><div class="col-md-6"><input class="form-control" id="targetSearch" placeholder="Search" data-table-search="targetTable"></div><div class="col-md-6"><select class="form-select" id="targetObjectiveFilter"><option value="">All objectives</option><?php foreach($objectives as $o): ?><option value="<?=e($o['objective_code'])?>"><?=e($o['objective_code'].' — '.$o['objective_name'])?></option><?php endforeach; ?></select></div></div>
    <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="targetTable"><thead><tr><th>S/No.</th><th>Objectives</th><th>Target code</th><th>Target Name</th><th>Action</th></tr></thead><tbody>
    <?php foreach($targets as $i=>$t): ?><tr data-objective="<?=e($t['objective_code'])?>"><td class="target-serial"><?=$i+1?></td><td><?=e($t['objective_code'].' — '.$t['objective_name'])?></td><td><?=e($t['target_code'])?></td><td><?=e($t['target_name'])?></td><td class="user-action-cell"><div class="dropdown user-action-dropdown target-action-dropdown"><button class="btn btn-sm task-action-trigger user-action-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for <?=e($t['target_code'])?>"><i class="fa fa-ellipsis-v"></i></button><ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?=e($t['target_code'])?></li><?php if($canViewBudget): ?><li><a class="dropdown-item task-act-view" href="activities.php?target_id=<?=(int)$t['id']?>"><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</a></li><?php endif; ?><?php if($canUpdate): ?><li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#targetEditModal" onclick='primisEditTarget(<?=json_encode(['id'=>(int)$t['id'],'objective_id'=>(int)$t['objective_id'],'target_code'=>$t['target_code'],'target_name'=>$t['target_name']],JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP)?>)'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li><?php endif; ?><?php if($canDelete): ?><?php if($canViewBudget||$canUpdate):?><li><hr class="dropdown-divider"></li><?php endif;?><li><button class="dropdown-item task-act-delete target-delete-action" type="button" data-target-id="<?=(int)$t['id']?>" data-target-code="<?=e($t['target_code'])?>" data-target-name="<?=e($t['target_name'])?>"><span class="task-act-icon"><i class="fa fa-trash"></i></span>Delete</button></li><?php endif; ?><?php if(!$canViewBudget&&!$canUpdate&&!$canDelete): ?><li><span class="dropdown-item-text text-muted">No actions available</span></li><?php endif; ?></ul></div></td></tr><?php endforeach; ?>
    <tr class="target-no-data" <?=count($targets)?'hidden':''?>><td colspan="5" class="primis-empty-state">No data available in table</td></tr>
    </tbody><tfoot><tr><th>S/No.</th><th>Objectives</th><th>Target code</th><th>Target Name</th><th>Action</th></tr></tfoot></table></div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2"><small class="text-muted" id="targetTableInfo"></small><div class="btn-group" id="targetTablePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="targetTableSize"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label></div>
  </div>
</div>
<?php if($canCreate): ?><div class="modal fade" id="targetCreateModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable target-create-dialog"><div class="modal-content target-modal-content"><form method="post" data-no-loading class="target-modal-form"><div class="modal-header"><div><h2 class="modal-title fs-5">Add New Target</h2><p class="text-muted mb-0 small">Select one objective and add one or more targets. All rows save together.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="create_targets"><div class="mb-3"><label class="form-label" for="newTargetObjective">Objective *</label><select class="form-select" id="newTargetObjective" name="objective_id" required><option value="">Select objective</option><?php foreach($objectives as $o): ?><option value="<?=(int)$o['id']?>"><?=e($o['objective_code'].' — '.$o['objective_name'])?></option><?php endforeach; ?></select></div><div class="d-flex justify-content-between align-items-center mb-2"><h3 class="h6 mb-0">Target entries</h3><button type="button" class="btn btn-sm btn-outline-primary" id="addTargetRow"><i class="fa fa-plus me-1"></i> Add another target</button></div><div id="targetEntryRows"><div class="row g-2 align-items-end target-entry-row mb-2"><div class="col-3"><label class="form-label">Target code *</label><input class="form-control" name="target_code[]" maxlength="50" required></div><div class="col-8"><label class="form-label">Target Name *</label><input class="form-control" name="target_name[]" maxlength="255" required></div><div class="col-1"><button type="button" class="btn btn-outline-danger target-remove-row" aria-label="Remove target row" disabled><i class="fa fa-trash"></i></button></div></div></div><div class="form-text">Target codes may be reused. All targets are saved in one transaction.</div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary"><i class="fa fa-save me-1"></i> Save</button></div></form></div></div></div><?php endif; ?>
<?php if($canUpdate): ?><div class="modal fade" id="targetEditModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content"><form method="post" data-no-loading><div class="modal-header"><h2 class="modal-title fs-5">Edit Target</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="update_target"><input type="hidden" name="target_id" id="editTargetId"><div class="mb-3"><label class="form-label" for="editTargetObjective">Objective *</label><select class="form-select" name="objective_id" id="editTargetObjective" required><?php foreach($objectives as $o): ?><option value="<?=(int)$o['id']?>"><?=e($o['objective_code'].' — '.$o['objective_name'])?></option><?php endforeach; ?></select></div><div class="mb-3"><label class="form-label" for="editTargetCode">Target code *</label><input class="form-control" name="target_code" id="editTargetCode" maxlength="50" required></div><div><label class="form-label" for="editTargetName">Target Name *</label><input class="form-control" name="target_name" id="editTargetName" maxlength="255" required></div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary">Save Changes</button></div></form></div></div></div><?php endif; ?>
<?php if($canDelete): ?><div class="modal fade" id="targetDeleteModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" id="deleteTargetForm" data-no-loading><div class="modal-header"><h2 class="modal-title fs-5">Confirm Delete Target</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete_target"><input type="hidden" name="target_id" id="deleteTargetId"><p class="mb-2">Are you sure you want to permanently delete this target (<strong id="deleteTargetLabel"></strong>)?</p><div class="alert alert-warning mb-0 small">Any activities linked to this target will also be permanently deleted. This action cannot be undone.</div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger"><i class="fa fa-trash me-1"></i> Delete Permanently</button></div></form></div></div></div><?php endif; ?>
<script>
(function(){
 const rows=document.getElementById('targetEntryRows'), add=document.getElementById('addTargetRow');
 function refreshRemove(){const all=[...rows.querySelectorAll('.target-remove-row')];all.forEach(b=>b.disabled=all.length===1);}
 add?.addEventListener('click',()=>{const row=rows.querySelector('.target-entry-row').cloneNode(true);row.querySelectorAll('input').forEach(i=>i.value='');row.querySelector('.target-remove-row').disabled=false;rows.appendChild(row);refreshRemove();row.querySelector('input')?.focus();});
 rows?.addEventListener('click',e=>{const b=e.target.closest('.target-remove-row');if(b&&!b.disabled){b.closest('.target-entry-row').remove();refreshRemove();}});

 document.getElementById('targetObjectiveFilter')?.addEventListener('change',()=>{targetPage=1;renderTargetTable();});
 document.getElementById('targetSearch')?.addEventListener('input',()=>{targetPage=1;renderTargetTable();});
 document.getElementById('targetTableSize')?.addEventListener('change',()=>{targetPage=1;renderTargetTable();});
})();
function primisEditTarget(t){document.getElementById('editTargetId').value=t.id;document.getElementById('editTargetObjective').value=t.objective_id;document.getElementById('editTargetCode').value=t.target_code;document.getElementById('editTargetName').value=t.target_name;}
function primisDeleteTarget(id,name,code){
 const idField=document.getElementById('deleteTargetId');
 const labelField=document.getElementById('deleteTargetLabel');
 const modalEl=document.getElementById('targetDeleteModal');
 if(!idField||!labelField||!modalEl){console.error('Target delete confirmation modal is missing.');return;}
 if(!window.bootstrap?.Modal||!window.bootstrap?.Dropdown){console.error('Bootstrap modal/dropdown components are unavailable.');return;}
 idField.value=String(id);
 labelField.textContent=String(name)+' - '+String(code);
 // Close any open target dropdown first. Floating menus may have been moved to body.
 document.querySelectorAll('.target-action-dropdown [data-bs-toggle="dropdown"]').forEach(toggle=>{
   const instance=window.bootstrap.Dropdown.getInstance(toggle);
   if(instance) instance.hide();
 });
 const modal=window.bootstrap.Modal.getOrCreateInstance(modalEl);
 window.setTimeout(()=>modal.show(),80);
}
function primisTargetExport(kind){
 const table=document.getElementById('targetTable');if(!table)return;
 const trs=[...table.querySelectorAll('thead tr,tbody tr')].filter(r=>!r.hidden&&!r.classList.contains('target-no-data')&&r.offsetParent!==null);
 const data=trs.map(r=>[...r.querySelectorAll('th,td')].slice(0,4).map(c=>c.innerText.trim()));
 if(kind==='copy'){navigator.clipboard?.writeText(data.map(r=>r.join('\t')).join('\n'));return;}
 const escCell=v=>String(v).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
 if(kind==='print'||kind==='pdf'){
   const w=window.open('','_blank');if(!w)return;
   w.document.write('<!doctype html><html><head><meta charset="UTF-8"><title>Targets</title><style>body{font:12px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:6px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>Targets</h2><table>'+data.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+escCell(c)+'</th>':'<td>'+escCell(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>');
   w.document.close();w.focus();setTimeout(()=>w.print(),300);return;
 }
 const csv=data.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');
 const html='<html><head><meta charset="UTF-8"></head><body><table>'+data.map(r=>'<tr>'+r.map(c=>'<td>'+escCell(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>';
 const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([kind==='excel'?html:'\ufeff'+csv],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download=kind==='excel'?'primis-targets.xls':'primis-targets.csv';a.click();URL.revokeObjectURL(a.href);
}
function esc(s){return String(s).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#39;');}
let targetPage=1;
function renderTargetTable(){
 const table=document.getElementById('targetTable');if(!table)return;
 const body=table.tBodies[0],all=[...body.querySelectorAll('tr:not(.target-no-data)')].filter(r=>r.querySelector('.target-serial'));
 const q=(document.getElementById('targetSearch')?.value||'').toLowerCase().trim(),objective=document.getElementById('targetObjectiveFilter')?.value||'',size=Number(document.getElementById('targetTableSize')?.value)||10;
 const filtered=all.filter(r=>(!q||r.innerText.toLowerCase().includes(q))&&(!objective||r.dataset.objective===objective));
 const pages=Math.max(1,Math.ceil(filtered.length/size));targetPage=Math.min(targetPage,pages);
 all.forEach(r=>r.hidden=true);
 filtered.slice((targetPage-1)*size,targetPage*size).forEach((r,i)=>{r.hidden=false;r.querySelector('.target-serial').textContent=String((targetPage-1)*size+i+1)});
 const empty=body.querySelector('.target-no-data');if(empty)empty.hidden=filtered.length>0;
 document.getElementById('targetTableInfo').textContent=filtered.length?`Showing ${(targetPage-1)*size+1}–${Math.min(targetPage*size,filtered.length)} of ${filtered.length} targets`:'No matching targets';
 const nav=document.getElementById('targetTablePages');nav.replaceChildren();
 const add=(label,disabled,active,fn)=>{const b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(active?'btn-primary':'btn-outline-secondary');b.textContent=label;b.disabled=disabled;b.onclick=fn;nav.appendChild(b)};
 add('Previous',targetPage===1,false,()=>{targetPage--;renderTargetTable()});
 for(let n=1;n<=pages;n++)add(String(n),false,n===targetPage,()=>{targetPage=n;renderTargetTable()});
 add('Next',targetPage===pages,false,()=>{targetPage++;renderTargetTable()});
}
document.addEventListener('DOMContentLoaded',()=>{
 renderTargetTable();
 document.addEventListener('click',e=>{const btn=e.target.closest('.target-delete-action');if(!btn)return;e.preventDefault();e.stopPropagation();primisDeleteTarget(btn.dataset.targetId,btn.dataset.targetName,btn.dataset.targetCode);});
 // Use the same floating action-menu treatment as User Management so the last row is never clipped.
 document.querySelectorAll('.target-action-dropdown').forEach(dd=>{
   const btn=dd.querySelector('[data-bs-toggle="dropdown"]'),menu=dd.querySelector('.dropdown-menu');if(!btn||!menu)return;
   const position=()=>{if(!menu.classList.contains('target-dropdown-floating'))return;const r=btn.getBoundingClientRect();menu.style.position='fixed';menu.style.zIndex='1090';menu.style.display='block';menu.style.width='max-content';menu.style.minWidth='150px';menu.style.left='0px';menu.style.top='0px';const w=Math.min(Math.max(menu.scrollWidth,150),Math.max(150,window.innerWidth-16)),h=menu.offsetHeight||100,left=Math.max(8,Math.min(window.innerWidth-w-8,r.right-w)),below=window.innerHeight-r.bottom-8,above=r.top-8,top=(h+8<=below||below>=above)?Math.min(window.innerHeight-h-8,r.bottom+4):Math.max(8,r.top-h-4);menu.style.width=w+'px';menu.style.left=Math.round(left)+'px';menu.style.top=Math.round(top)+'px';};
   dd.addEventListener('show.bs.dropdown',()=>{document.body.appendChild(menu);menu.classList.add('target-dropdown-floating');position();});
   dd.addEventListener('shown.bs.dropdown',position);
   dd.addEventListener('hidden.bs.dropdown',()=>{menu.classList.remove('target-dropdown-floating');menu.style.cssText='';dd.appendChild(menu);});
   window.addEventListener('resize',position);window.addEventListener('scroll',position,true);
 });
});
</script>
<?php echo pm_countdown_js(); require_once __DIR__ . '/../includes/footer.php'; ?>
