<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_control.php';
require_login();
if (!user_can_any(['view_budget','view_budget_tasks','manage_budget_tasks'])) { http_response_code(403); require __DIR__.'/access-denied.php'; exit; }
$userId=current_user_id();
$deptStmt=$pdo->prepare('SELECT e.department FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? LIMIT 1');$deptStmt->execute([$userId]);$departmentId=(int)($deptStmt->fetchColumn()?:0);
$canCreate=user_can_any(['create_budget','manage_budget_tasks']);$canUpdate=user_can_any(['update_budget','manage_budget_tasks']);$canDelete=user_can_any(['delete_budget','manage_budget_tasks']);
$errors=[];$success='';
function budget_active_id(PDO $pdo): int {$s=$pdo->query("SELECT id FROM activity_statuses WHERE status='Active' ORDER BY id LIMIT 1");return (int)$s->fetchColumn();}
function budget_valid_selection(PDO $pdo,int $objective,int $target,int $activity,int $dept): bool {$q=$pdo->prepare("SELECT COUNT(*) FROM tasksmis_activities a JOIN tasksmis_targets t ON t.id=a.target_id JOIN tasksmis_objectives o ON o.id=a.objective_id AND o.id=t.objective_id JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses os ON os.id=o.is_active JOIN activity_statuses fs ON fs.id=fy.is_active JOIN activity_statuses ts ON ts.id=t.is_active JOIN activity_statuses asx ON asx.id=a.is_active WHERE o.id=? AND t.id=? AND a.id=? AND t.department_id=? AND os.status='Active' AND fs.status='Active' AND ts.status='Active' AND asx.status='Active'");$q->execute([$objective,$target,$activity,$dept]);return (int)$q->fetchColumn()>0;}
if($_SERVER['REQUEST_METHOD']==='POST') {verify_csrf();$action=(string)($_POST['action']??'');try {
 if($action==='create_budgets') {if(!$canCreate)throw new RuntimeException('You do not have permission to create budgets.');if($departmentId<1)throw new RuntimeException('Your account is not linked to a department.');$objective=(int)($_POST['objective_id']??0);$target=(int)($_POST['target_id']??0);$activity=(int)($_POST['activity_id']??0);if(!budget_valid_selection($pdo,$objective,$target,$activity,$departmentId))throw new RuntimeException('Select an active objective, its target, and an activity belonging to that target in the active financial year.');$codes=$_POST['gfs_code']??[];$descs=$_POST['description']??[];$amounts=$_POST['budget']??[];$balances=$_POST['balance']??[];if(!is_array($codes)||!count($codes)||count($codes)!==count($descs)||count($codes)!==count($amounts)||count($codes)!==count($balances))throw new RuntimeException('Enter at least one complete budget row.');$rows=[];foreach($codes as $i=>$v){$code=trim((string)$v);$desc=trim((string)($descs[$i]??''));$rawB=str_replace(',', '', trim((string)($amounts[$i]??'')));$rawBal=str_replace(',', '', trim((string)($balances[$i]??'')));if($code===''||$desc===''||$rawB===''||$rawBal==='')throw new RuntimeException('Complete GFS Code, Description, Budget and Balance in every row.');if(!is_numeric($rawB)||!is_numeric($rawBal)||(float)$rawB<0||(float)$rawBal<0)throw new RuntimeException('Budget and Balance must be valid non-negative amounts.');if(mb_strlen($code)>80||mb_strlen($desc)>1000)throw new RuntimeException('GFS Code or Description exceeds the allowed length.');$rows[]=[$code,$desc,number_format((float)$rawB,0,'.',''),number_format((float)$rawBal,0,'.','')];}$active=budget_active_id($pdo);if(!$active)throw new RuntimeException('Active status is not configured.');$bcFy=bc_active_fy($pdo);if(!$bcFy)throw new RuntimeException('No active financial year is configured.');bc_assert_open($pdo,$departmentId,$bcFy,'create budget lines');$newTotal=0.0;foreach($rows as $rw)$newTotal+=(float)$rw[2];$pdo->beginTransaction();bc_assert_ceiling($pdo,$departmentId,$bcFy,$newTotal);$ins=$pdo->prepare('INSERT INTO tasksmis_budgets(objective_id,target_id,activity_id,gfs_code,description,budget,balance,is_active) VALUES(?,?,?,?,?,?,?,?)');foreach($rows as $r)$ins->execute([$objective,$target,$activity,$r[0],$r[1],$r[2],$r[3],$active]);$pdo->commit();if(function_exists('write_audit_log'))write_audit_log('budgets_created','Created '.count($rows).' budget line(s) for activity ID '.$activity);$_SESSION['budget_flash']='Successfully saved '.count($rows).' budget line(s).';redirect('budget-tasks.php');}
} catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$errors[]=$e->getMessage();}}
if(isset($_SESSION['budget_flash'])){$success=(string)$_SESSION['budget_flash'];unset($_SESSION['budget_flash']);}
$fy=(string)($pdo->query("SELECT fy.financial_year FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1")->fetchColumn()?:'active financial year not set');
$objectives=[];$targets=[];$activities=[];$rows=[];
if($departmentId>0){$q=$pdo->prepare("SELECT DISTINCT o.id,o.objective_code,o.objective_name FROM tasksmis_objectives o JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses os ON os.id=o.is_active JOIN activity_statuses fs ON fs.id=fy.is_active JOIN tasksmis_targets t ON t.objective_id=o.id AND t.department_id=? JOIN activity_statuses ts ON ts.id=t.is_active WHERE os.status='Active' AND fs.status='Active' AND ts.status='Active' ORDER BY o.objective_code");$q->execute([$departmentId]);$objectives=$q->fetchAll(PDO::FETCH_ASSOC);
$q=$pdo->prepare("SELECT t.id,t.objective_id,t.target_code,t.target_name FROM tasksmis_targets t JOIN tasksmis_objectives o ON o.id=t.objective_id JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses os ON os.id=o.is_active JOIN activity_statuses fs ON fs.id=fy.is_active JOIN activity_statuses ts ON ts.id=t.is_active WHERE t.department_id=? AND os.status='Active' AND fs.status='Active' AND ts.status='Active' ORDER BY t.target_code");$q->execute([$departmentId]);$targets=$q->fetchAll(PDO::FETCH_ASSOC);
$q=$pdo->prepare("SELECT a.id,a.objective_id,a.target_id,a.activity_code,a.activity_name FROM tasksmis_activities a JOIN tasksmis_targets t ON t.id=a.target_id JOIN tasksmis_objectives o ON o.id=a.objective_id AND o.id=t.objective_id JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses os ON os.id=o.is_active JOIN activity_statuses fs ON fs.id=fy.is_active JOIN activity_statuses ts ON ts.id=t.is_active JOIN activity_statuses acs ON acs.id=a.is_active WHERE t.department_id=? AND os.status='Active' AND fs.status='Active' AND ts.status='Active' AND acs.status='Active' ORDER BY a.activity_code,a.activity_name");$q->execute([$departmentId]);$activities=$q->fetchAll(PDO::FETCH_ASSOC);}
$q=$pdo->prepare("SELECT a.id activity_id,a.activity_code,a.activity_name,MIN(o.objective_code) objective_code,MIN(t.target_code) target_code,COALESCE(SUM(b.budget),0) total_budget,COALESCE(SUM(b.balance),0) total_balance,COUNT(b.id) line_count FROM tasksmis_budgets b JOIN tasksmis_activities a ON a.id=b.activity_id JOIN tasksmis_targets t ON t.id=b.target_id JOIN tasksmis_objectives o ON o.id=b.objective_id AND o.id=a.objective_id AND o.id=t.objective_id JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses fs ON fs.id=fy.is_active JOIN activity_statuses bs ON bs.id=b.is_active WHERE t.department_id=? AND fs.status='Active' AND bs.status='Active' GROUP BY a.id,a.activity_code,a.activity_name ORDER BY a.activity_code,a.activity_name");$q->execute([$departmentId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
$budgetLines=[];
if($rows){$ids=array_map(static fn($r)=>(int)$r['activity_id'],$rows);$marks=implode(',',array_fill(0,count($ids),'?'));$lq=$pdo->prepare("SELECT b.activity_id,b.gfs_code,b.description,b.budget,b.balance FROM tasksmis_budgets b JOIN tasksmis_targets t ON t.id=b.target_id JOIN tasksmis_objectives o ON o.id=b.objective_id JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses fs ON fs.id=fy.is_active JOIN activity_statuses bs ON bs.id=b.is_active WHERE t.department_id=? AND fs.status='Active' AND bs.status='Active' AND b.activity_id IN ($marks) ORDER BY b.activity_id,b.gfs_code,b.id");$lq->execute(array_merge([$departmentId],$ids));foreach($lq->fetchAll(PDO::FETCH_ASSOC) as $line){$budgetLines[(int)$line['activity_id']][]=$line;}}
$summaryQ=$pdo->prepare("SELECT COALESCE(SUM(b.budget),0),COALESCE(SUM(b.balance),0) FROM tasksmis_budgets b JOIN tasksmis_targets t ON t.id=b.target_id JOIN tasksmis_objectives o ON o.id=b.objective_id JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses fs ON fs.id=fy.is_active JOIN activity_statuses bs ON bs.id=b.is_active WHERE t.department_id=? AND fs.status='Active' AND bs.status='Active'");$summaryQ->execute([$departmentId]);[$departmentBudgetTotal,$departmentBalanceTotal]=$summaryQ->fetch(PDO::FETCH_NUM);
$departmentName='Your Department';$dn=$pdo->prepare('SELECT d.name FROM departments d WHERE d.id=? LIMIT 1');$dn->execute([$departmentId]);$departmentName=(string)($dn->fetchColumn()?:$departmentName);
$bcFy=bc_active_fy($pdo);$bcStatus=($bcFy&&$departmentId>0)?bc_status($pdo,$departmentId,(int)$bcFy['id']):null;$title='Budget';require_once __DIR__.'/../includes/header.php';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame">
<div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end"><?php if($canCreate):?><div class="page-actions"><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#budgetCreateModal" type="button"<?=($bcStatus&&!$bcStatus['open'])?' disabled title="Budget creation is locked"':''?>><i class="fa fa-plus me-1"></i> Add Budget</button></div><?php endif;?></div>
<div class="alert alert-primary m-3 mb-2" role="status"><strong><?=e($departmentName)?></strong> budget for financial year <strong><?=e($fy)?></strong>: Total Budget <strong><?=number_format((float)$departmentBudgetTotal,0,'.',',')?></strong>. Total Balance <strong><?=number_format((float)$departmentBalanceTotal,0,'.',',')?></strong>.</div>
<?php if($bcStatus):?><div class="m-3 mb-2"><?=bc_control_alerts_html($bcStatus,$departmentName,(string)$bcFy['financial_year'])?>
<?php if($bcStatus['ceiling']!==null):$bcPct=pm_percent($bcStatus['total'],$bcStatus['ceiling']);?><div class="alert alert-light border" role="status"><strong>Departmental budget ceiling:</strong> Tsh <?=bc_money($bcStatus['ceiling'])?>/= · created <strong>Tsh <?=bc_money($bcStatus['total'])?>/=</strong> · remaining <strong>Tsh <?=bc_money(max(0,$bcStatus['ceiling']-$bcStatus['total']))?>/=</strong><?=pm_bar($bcPct)?></div><?php endif;?></div><style>.pm-bar-row{display:flex;align-items:center;gap:.6rem;margin-top:.4rem}.pm-bar{flex:1 1 auto;height:1.1rem;border-radius:999px;background:#e6ecf5}.pm-pct{font-weight:700;min-width:3.4rem;text-align:right}</style><?php endif;?>
<?php foreach($errors as $error):?><div class="alert alert-danger alert-dismissible fade show m-3"><?=e($error)?><button class="btn-close" data-bs-dismiss="alert"></button></div><?php endforeach;?><?php if($success):?><div class="alert alert-success alert-dismissible fade show m-3"><?=e($success)?><button class="btn-close" data-bs-dismiss="alert"></button></div><?php endif;?>
<div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisBudgetExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisBudgetExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisBudgetExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisBudgetExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisBudgetExport('print')">Print</button></div></div>
<div class="row g-2 mb-3"><div class="col-12"><input class="form-control" id="budgetSearch" placeholder="Search"></div></div>
<div class="table-responsive user-table-responsive budget-table-scroll"><table class="table align-middle table-hover budget-grouped-table" id="budgetTable"><colgroup><col class="bg-c-sn"><col class="bg-c-act"><col class="bg-c-code"><col class="bg-c-gfs"><col class="bg-c-desc"><col class="bg-c-amt"><col class="bg-c-amt"><col class="bg-c-action" style="width:78px"></colgroup><thead><tr><th>S/No.</th><th>ACTIVITY</th><th>ACTIVITY CODE</th><th>GFS CODE</th><th>DESCRIPTION</th><th class="text-end">BUDGET</th><th class="text-end">BALANCE</th><th class="text-center budget-action-heading">ACTION</th></tr></thead><tbody>
<?php foreach($rows as $r):$lines=$budgetLines[(int)$r['activity_id']]??[];if(!$lines)continue;?>
<tr class="budget-activity-row"><td class="budget-serial"></td><td class="budget-activity-name"><?=e($r['activity_name'])?></td><td class="budget-activity-code"><?=e($r['activity_code'])?></td><td colspan="4" class="budget-stack-cell"><div class="budget-stack"><?php foreach($lines as $line):?><div class="budget-stack-line" data-gfs="<?=e($line['gfs_code'])?>" data-desc="<?=e($line['description'])?>" data-budget="<?=number_format((float)$line['budget'],0,'.',',')?>" data-balance="<?=number_format((float)$line['balance'],0,'.',',')?>"><div class="budget-gfs"><?=e($line['gfs_code'])?></div><div class="budget-desc"><?=e($line['description'])?></div><div class="budget-amt"><?=number_format((float)$line['budget'],0,'.',',')?></div><div class="budget-amt"><?=number_format((float)$line['balance'],0,'.',',')?></div></div><?php endforeach;?><div class="budget-stack-line budget-total-line"><div class="budget-gfs"></div><div class="budget-desc text-end">Total</div><div class="budget-amt"><?=number_format((float)array_sum(array_column($lines,'budget')),0,'.',',')?></div><div class="budget-amt"><?=number_format((float)array_sum(array_column($lines,'balance')),0,'.',',')?></div></div></div></td><td class="budget-action-cell budget-action-cell-fixed"><?php if($canUpdate||$canDelete||user_can_any(['view_budget','view_budget_tasks','manage_budget_tasks'])):?><div class="dropdown budget-action-dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for <?=e($r['activity_code'])?>"><i class="fa fa-ellipsis-v"></i></button><ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?=e($r['activity_code'])?></li><?php if(user_can_any(['view_budget','view_budget_tasks','manage_budget_tasks'])):?><li><a class="dropdown-item task-act-view" href="budget-details.php?activity_id=<?=(int)$r['activity_id']?>"><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</a></li><?php endif;?><?php if($canUpdate):?><li><a class="dropdown-item task-act-edit" href="budget-details.php?activity_id=<?=(int)$r['activity_id']?>&amp;mode=edit"><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</a></li><?php endif;?><?php if($canDelete):?><?php if($canUpdate||user_can_any(['view_budget','view_budget_tasks','manage_budget_tasks'])):?><li><hr class="dropdown-divider"></li><?php endif;?><li><a class="dropdown-item task-act-delete" href="budget-details.php?activity_id=<?=(int)$r['activity_id']?>&amp;mode=delete"><span class="task-act-icon"><i class="fa fa-trash"></i></span>Delete</a></li><?php endif;?></ul></div><?php else:?><span class="text-muted">—</span><?php endif;?></td></tr>
<?php endforeach;?>
<tr class="budget-no-data" <?=count($rows)?'hidden':''?>><td colspan="8" class="primis-empty-state">No data available in table</td></tr>
</tbody><tfoot><tr><th>S/No.</th><th>ACTIVITY</th><th>ACTIVITY CODE</th><th>GFS CODE</th><th>DESCRIPTION</th><th class="text-end">BUDGET</th><th class="text-end">BALANCE</th><th class="text-center budget-action-heading">ACTION</th></tr></tfoot></table></div>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="budgetTableInfo"></small><div class="btn-group" id="budgetTablePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="budgetTableSize"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label></div></div></div>
<?php if($canCreate):?><div class="modal fade" id="budgetCreateModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-xl"><div class="modal-content"><form method="post" id="budgetCreateForm"><div class="modal-header"><h2 class="modal-title fs-5">Add Budget</h2><button class="btn-close" type="button" data-bs-dismiss="modal"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="create_budgets"><div class="row g-3 mb-3"><div class="col-12"><label class="form-label">Objective <span class="text-danger">*</span></label><select id="budgetObjective" name="objective_id" class="form-select" required><option value="">Select objective</option><?php foreach($objectives as $o):?><option value="<?=$o['id']?>"><?=e($o['objective_code'].' — '.$o['objective_name'])?></option><?php endforeach;?></select></div></div><div class="row g-3 mb-3"><div class="col-12"><label class="form-label">Target <span class="text-danger">*</span></label><select id="budgetTarget" name="target_id" class="form-select" required disabled><option value="">Select objective first</option></select></div></div><div class="row g-3 mb-3"><div class="col-12"><label class="form-label">Activity <span class="text-danger">*</span></label><select id="budgetActivity" name="activity_id" class="form-select" required disabled><option value="">Select target first</option></select></div></div><div class="d-flex justify-content-end mb-2"><button class="btn btn-sm btn-outline-primary" type="button" id="addBudgetLine"><i class="fa fa-plus me-1"></i>Add another row</button></div><div class="budget-entry-scroll"><div id="budgetEntryRows"><div class="row g-2 align-items-end budget-entry-row mb-2"><div class="col-12 col-md-2"><label class="form-label">Code <span class="text-danger">*</span></label><input name="gfs_code[]" class="form-control" maxlength="80" required></div><div class="col-12 col-md-5"><label class="form-label">Description <span class="text-danger">*</span></label><input name="description[]" class="form-control" maxlength="1000" required></div><div class="col-6 col-md-2"><label class="form-label">Budget <span class="text-danger">*</span></label><input name="budget[]" type="text" inputmode="numeric" class="form-control budget-amount-input" autocomplete="off" required></div><div class="col-6 col-md-2"><label class="form-label">Balance <span class="text-danger">*</span></label><input name="balance[]" type="text" inputmode="numeric" class="form-control budget-amount-input" autocomplete="off" required></div><div class="col-12 col-md-1 text-end"><button class="btn btn-outline-danger budget-remove-line" type="button" aria-label="Remove row" disabled><i class="fa fa-trash"></i></button></div></div></div></div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary"><i class="fa fa-save me-1"></i>Save</button></div></form></div></div></div><?php endif;?>
<style>@media(min-width:768px){#budgetCreateModal .modal-dialog{max-width:1100px}.budget-table-scroll{overflow:visible!important}.budget-table-scroll .dropdown-menu{z-index:1090}}@media(max-width:767.98px){#budgetCreateModal .modal-dialog{width:calc(100% - 1rem);max-width:none;margin:.5rem auto;max-height:calc(100dvh - 1rem)}#budgetCreateModal .modal-content{max-height:calc(100dvh - 1rem)}#budgetCreateModal .modal-body{overflow:auto}.budget-entry-scroll{overflow-x:auto}.budget-entry-row{min-width:680px}#budgetCreateModal .modal-footer{position:sticky;bottom:0;background:#fff;z-index:2}.budget-table-scroll{overflow-x:auto!important;overflow-y:visible!important}.budget-table-scroll .dropdown-menu{z-index:1090}}.budget-action-heading{width:78px;min-width:78px;max-width:78px;white-space:nowrap;padding-left:.4rem!important;padding-right:.4rem!important}.budget-action-cell-fixed{width:78px;min-width:78px;max-width:78px;white-space:nowrap;text-align:center;padding-left:.4rem!important;padding-right:.4rem!important}.budget-action-cell-fixed .dropdown>button{padding:.25rem .45rem}
/* Remove Bootstrap blue highlight from Edit/Delete action menu items. */
#budgetTable .budget-action-dropdown .dropdown-item,
.budget-action-dropdown .dropdown-item{--bs-dropdown-link-hover-bg:transparent;--bs-dropdown-link-active-bg:transparent;--bs-dropdown-link-hover-color:inherit;--bs-dropdown-link-active-color:inherit;background-color:transparent!important;background-image:none!important;box-shadow:none!important;outline:none!important}
#budgetTable .budget-action-dropdown .dropdown-item:hover,
#budgetTable .budget-action-dropdown .dropdown-item:focus,
#budgetTable .budget-action-dropdown .dropdown-item:focus-visible,
#budgetTable .budget-action-dropdown .dropdown-item:active,
.budget-action-dropdown .dropdown-item:hover,
.budget-action-dropdown .dropdown-item:focus,
.budget-action-dropdown .dropdown-item:focus-visible,
.budget-action-dropdown .dropdown-item:active{background:transparent!important;background-color:transparent!important;background-image:none!important;box-shadow:none!important;outline:none!important;color:inherit!important}
.budget-action-dropdown .dropdown-item.text-danger,
.budget-action-dropdown .dropdown-item.text-danger:hover,
.budget-action-dropdown .dropdown-item.text-danger:focus,
.budget-action-dropdown .dropdown-item.text-danger:focus-visible,
.budget-action-dropdown .dropdown-item.text-danger:active{color:#dc3545!important}
/* Match activities.php menu states without Bootstrap blue selection. */
.budget-action-dropdown .dropdown-menu .dropdown-item:not(.text-danger){color:#17243a!important;-webkit-text-fill-color:#17243a!important}
.budget-action-dropdown .dropdown-menu .dropdown-item:is(:hover,:focus,:focus-visible,:active){background:#f1f5f9!important;background-color:#f1f5f9!important;background-image:none!important;box-shadow:none!important;outline:none!important}
.budget-action-dropdown .dropdown-menu .dropdown-item.text-danger{color:#dc3545!important;-webkit-text-fill-color:#dc3545!important}
</style>
<script>const budgetTargets=<?=json_encode($targets,JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP)?>;const budgetActivities=<?=json_encode($activities,JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP)?>;function budgetFill(sel,items,placeholder){sel.replaceChildren();let op=document.createElement('option');op.value='';op.textContent=placeholder;sel.appendChild(op);items.forEach(x=>{let o=document.createElement('option');o.value=x.id;o.textContent=x.label;sel.appendChild(o)});sel.disabled=!items.length;}document.getElementById('budgetObjective')?.addEventListener('change',e=>{const t=budgetTargets.filter(x=>String(x.objective_id)===e.target.value).map(x=>({id:x.id,label:x.target_code+' — '+x.target_name}));budgetFill(document.getElementById('budgetTarget'),t,t.length?'Select target':'No targets for this objective');budgetFill(document.getElementById('budgetActivity'),[],'Select target first')});document.getElementById('budgetTarget')?.addEventListener('change',e=>{const a=budgetActivities.filter(x=>String(x.target_id)===e.target.value).map(x=>({id:x.id,label:x.activity_code+' — '+x.activity_name}));budgetFill(document.getElementById('budgetActivity'),a,a.length?'Select activity':'No activities for this target')});(function(){const rows=document.getElementById('budgetEntryRows');document.getElementById('addBudgetLine')?.addEventListener('click',()=>{const r=rows.querySelector('.budget-entry-row').cloneNode(true);r.querySelectorAll('input').forEach(i=>i.value='');r.querySelector('.budget-remove-line').disabled=false;rows.appendChild(r)});rows?.addEventListener('click',e=>{const b=e.target.closest('.budget-remove-line');if(b&&!b.disabled){b.closest('.budget-entry-row').remove();const all=rows.querySelectorAll('.budget-remove-line');if(all.length===1)all[0].disabled=true}})})();function formatBudgetAmount(input){let raw=input.value.replace(/,/g,'').replace(/[^0-9.]/g,'');const parts=raw.split('.');if(parts.length>2)raw=parts.shift()+'.'+parts.join('');const seg=raw.split('.');seg[0]=(seg[0]||'').replace(/\B(?=(\d{3})+(?!\d))/g,',');input.value=seg.join('.')}document.addEventListener('input',e=>{if(e.target.matches('.budget-amount-input'))formatBudgetAmount(e.target)});document.getElementById('budgetCreateForm')?.addEventListener('submit',()=>document.querySelectorAll('#budgetCreateForm .budget-amount-input').forEach(i=>i.value=i.value.replace(/,/g,'')));</script>
<script>
document.addEventListener('DOMContentLoaded',function(){
 document.querySelectorAll('.budget-action-dropdown').forEach(function(dd){
  const button=dd.querySelector('[data-bs-toggle="dropdown"]'),menu=dd.querySelector('.dropdown-menu');if(!button||!menu)return;
  const place=()=>{if(!menu.classList.contains('budget-menu-floating'))return;const r=button.getBoundingClientRect();menu.style.position='fixed';menu.style.zIndex='1090';menu.style.display='block';menu.style.left='0px';menu.style.top='0px';menu.style.minWidth='150px';const w=Math.max(150,menu.scrollWidth),h=menu.offsetHeight||100,left=Math.max(8,Math.min(innerWidth-w-8,r.right-w)),below=innerHeight-r.bottom,top=(below>=h+8)?r.bottom+4:Math.max(8,r.top-h-4);menu.style.left=Math.round(left)+'px';menu.style.top=Math.round(Math.min(innerHeight-h-8,top))+'px';};
  dd.addEventListener('show.bs.dropdown',()=>{document.body.appendChild(menu);menu.classList.add('budget-menu-floating');place()});
  dd.addEventListener('shown.bs.dropdown',place);
  dd.addEventListener('hidden.bs.dropdown',()=>{menu.classList.remove('budget-menu-floating');menu.style.cssText='';dd.appendChild(menu)});
  window.addEventListener('scroll',place,true);window.addEventListener('resize',place);
 });
});
</script>
<style>
/* Grouped table: one <tr> per activity; its GFS records are stacked, aligned lines inside one cell. */
#budgetTable{table-layout:fixed;width:100%;margin-bottom:0}
#budgetTable .bg-c-sn{width:6%}#budgetTable .bg-c-act{width:19%}#budgetTable .bg-c-code{width:11%}
#budgetTable .bg-c-gfs{width:11%}#budgetTable .bg-c-desc{width:28%}#budgetTable .bg-c-amt{width:10%}#budgetTable .bg-c-action{width:5%}
#budgetTable thead th,#budgetTable tfoot th{white-space:normal}
#budgetTable tbody tr.budget-activity-row>td{vertical-align:middle;border-top:0;border-bottom:1px solid var(--bs-border-color,#dee2e6);transition:background-color .12s ease}
#budgetTable tbody tr.budget-activity-row:hover>td{background-color:var(--bs-table-hover-bg,rgba(0,0,0,.045))}
#budgetTable .budget-activity-name{overflow-wrap:anywhere}
#budgetTable .budget-activity-code{overflow-wrap:anywhere}
#budgetTable td.budget-stack-cell{padding:0}
/* Same grid columns as the header widths (11 : 28 : 10 : 10) keep GFS / description / budget / balance aligned line by line */
#budgetTable .budget-stack-line{display:grid;grid-template-columns:11fr 28fr 10fr 10fr;align-items:start}
#budgetTable .budget-stack-line>div{padding:.3rem .75rem;overflow-wrap:anywhere}
#budgetTable .budget-stack{padding:.45rem 0}
#budgetTable .budget-total-line{font-weight:700}#budgetTable .budget-total-line .budget-amt{white-space:normal}
#budgetTable .budget-amt{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
#budgetTable .budget-action-cell{text-align:center;white-space:nowrap}
#budgetTable .budget-action-dropdown{position:relative;display:inline-block}
@media(max-width:991.98px){#budgetTable{min-width:900px}.budget-table-scroll{overflow-x:auto!important}}
</style>
<script>
(function(){
let page=1;
const esc=s=>String(s).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#39;');
function rowsAll(){const t=document.getElementById('budgetTable');return t?[...t.tBodies[0].querySelectorAll('tr.budget-activity-row')]:[];}
// header/footer click-to-sort (app.js) reorders the rows: show the first page in the new order
document.getElementById('budgetTable')?.addEventListener('primis:table-sorted',()=>{page=1;render()});
function render(){
 const t=document.getElementById('budgetTable');if(!t)return;
 const q=(document.getElementById('budgetSearch')?.value||'').toLowerCase().trim(),size=Number(document.getElementById('budgetTableSize')?.value)||10,
 all=rowsAll(),filtered=all.filter(r=>!q||r.textContent.toLowerCase().includes(q)),pages=Math.max(1,Math.ceil(filtered.length/size));
 page=Math.min(page,pages);all.forEach(r=>r.hidden=true);
 filtered.slice((page-1)*size,page*size).forEach((r,i)=>{r.hidden=false;r.querySelector('.budget-serial').textContent=String((page-1)*size+i+1)});
 const empty=t.tBodies[0].querySelector('.budget-no-data');if(empty)empty.hidden=filtered.length>0;
 document.getElementById('budgetTableInfo').textContent=filtered.length?`Showing ${(page-1)*size+1}–${Math.min(page*size,filtered.length)} of ${filtered.length} activities`:'No matching activities';
 const nav=document.getElementById('budgetTablePages');nav.replaceChildren();
 const btn=(label,disabled,active,fn)=>{const b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(active?'btn-primary':'btn-outline-secondary');b.textContent=label;b.disabled=disabled;b.onclick=fn;nav.appendChild(b)};
 btn('Previous',page===1,false,()=>{page--;render()});
 const max=7,start=Math.max(1,Math.min(page-Math.floor(max/2),pages-max+1));
 for(let n=start;n<start+Math.min(max,pages);n++)btn(String(n),false,n===page,()=>{page=n;render()});
 btn('Next',page===pages,false,()=>{page++;render()});
}
/* Exports flatten each activity into one line per GFS record (the visible, filtered rows). */
window.primisBudgetExport=function(kind){
 const q=(document.getElementById('budgetSearch')?.value||'').toLowerCase().trim(),data=[['S/No.','Activity','Activity Code','GFS Code','Description','Budget','Balance']];
 rowsAll().filter(r=>!q||r.textContent.toLowerCase().includes(q)).forEach((r,i)=>{
  const name=r.querySelector('.budget-activity-name').textContent.trim(),code=r.querySelector('.budget-activity-code').textContent.trim();
  r.querySelectorAll('.budget-stack-line[data-gfs]').forEach((l,j)=>data.push([j===0?String(i+1):'',j===0?name:'',j===0?code:'',l.dataset.gfs,l.dataset.desc,l.dataset.budget,l.dataset.balance]));
 });
 if(kind==='copy'){navigator.clipboard?.writeText(data.map(r=>r.join('\t')).join('\n'));return}
 if(kind==='print'||kind==='pdf'){const w=window.open('','_blank');if(!w)return;
  w.document.write('<!doctype html><html><head><title>Budget</title><style>body{font:12px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:6px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>Budget</h2><table>'+data.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+esc(c)+'</th>':'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>');
  w.document.close();w.focus();setTimeout(()=>w.print(),300);return}
 const csv=data.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');
 const html='<html><head><meta charset="UTF-8"></head><body><table>'+data.map(r=>'<tr>'+r.map(c=>'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>';
 const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([kind==='excel'?html:'\ufeff'+csv],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));
 a.download=kind==='excel'?'primis-budget.xls':'primis-budget.csv';a.click();URL.revokeObjectURL(a.href);
};
document.addEventListener('DOMContentLoaded',()=>{
 document.getElementById('budgetSearch')?.addEventListener('input',()=>{page=1;render()});
 document.getElementById('budgetTableSize')?.addEventListener('change',()=>{page=1;render()});
 render();
});
})();
</script>
<?php echo pm_countdown_js();require_once __DIR__.'/../includes/footer.php';?>


<style>
/* The budget action dropdown is moved to <body> while open to avoid table clipping.
   These rules deliberately target the floating menu itself so Bootstrap's blue
   .dropdown-item:active background cannot reappear after it is moved. */
.budget-menu-floating.dropdown-menu {
  --bs-dropdown-link-hover-bg: #f1f5f9 !important;
  --bs-dropdown-link-active-bg: #f1f5f9 !important;
  --bs-dropdown-link-hover-color: #17243a !important;
  --bs-dropdown-link-active-color: #17243a !important;
}
.budget-menu-floating.dropdown-menu .dropdown-item,
.budget-menu-floating.dropdown-menu .dropdown-item:hover,
.budget-menu-floating.dropdown-menu .dropdown-item:focus,
.budget-menu-floating.dropdown-menu .dropdown-item:focus-visible,
.budget-menu-floating.dropdown-menu .dropdown-item:active,
.budget-menu-floating.dropdown-menu .dropdown-item.active,
.budget-menu-floating.dropdown-menu .dropdown-item.show {
  background: #f1f5f9 !important;
  background-color: #f1f5f9 !important;
  background-image: none !important;
  box-shadow: none !important;
  outline: none !important;
  color: #17243a !important;
  -webkit-text-fill-color: #17243a !important;
}
.budget-menu-floating.dropdown-menu .dropdown-item.text-danger,
.budget-menu-floating.dropdown-menu .dropdown-item.text-danger:hover,
.budget-menu-floating.dropdown-menu .dropdown-item.text-danger:focus,
.budget-menu-floating.dropdown-menu .dropdown-item.text-danger:focus-visible,
.budget-menu-floating.dropdown-menu .dropdown-item.text-danger:active,
.budget-menu-floating.dropdown-menu .dropdown-item.text-danger.active {
  color: #dc3545 !important;
  -webkit-text-fill-color: #dc3545 !important;
}
</style>
