<?php
/** Settings > Employees tab (rendered inside public/settings.php). Expects $pdo, $departments, $offices. */
$canView = user_can('view_employees'); $canAdd = user_can('add_employees'); $canEdit = user_can('edit_employees'); $canToggle = user_can('deactivate_employees');
$canUploadFiles = primis_is_admin();   // only an administrator (Super or System Administrator) uploads signatures and passport photos
$me = (int)(current_user_id() ?? 0);
$titles = []; $stations = []; $empRows = [];
try {
    $titles = $pdo->query('SELECT id,title,abbreviation FROM titles WHERE is_active=1 ORDER BY title')->fetchAll(PDO::FETCH_ASSOC);
    $stations = $pdo->query('SELECT id,name FROM work_stations WHERE is_active=1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $empRows = $pdo->query("SELECT e.*, TRIM(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname)) AS full_name, ti.title AS title_name, d.name AS dept_name, ws.name AS station_name, o.office_no, u.id AS user_id, u.username
        FROM employees e LEFT JOIN titles ti ON ti.id=e.title LEFT JOIN departments d ON d.id=e.department LEFT JOIN work_stations ws ON ws.id=e.work_station LEFT JOIN office_locations o ON o.id=e.office_location
        LEFT JOIN users u ON u.employee_id=e.id ORDER BY e.is_active ASC, e.firstname, e.surname")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { echo '<div class="alert alert-warning">Employees could not be loaded. Import the latest database/primis.sql or run database/migration_employees_roles.sql.</div>'; $empRows = []; }
$msgs = ['added'=>'Employee added.','updated'=>'Employee details updated.','deactivated'=>'Employee deactivated. Any linked user account was closed and signed out.','activated'=>'Employee reactivated. Re-enable the user account from Users if the person needs to sign in.','signature'=>'Signature saved. Forms already signed keep the signature they were signed with.','passport'=>'Passport photo saved.'];
if (isset($msgs[$_GET['saved'] ?? ''])): ?><script>document.addEventListener('DOMContentLoaded',function(){var a=document.querySelector('.alert-success');if(a)a.textContent=<?= json_encode($msgs[$_GET['saved']]) ?>;});</script><?php endif;
if (!$canView): ?><div class="alert alert-warning">You do not have permission to view employees.</div><?php return; endif; ?>
<div class="settings-table-frame">
  <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
    <?php if ($canAdd): ?><div class="page-actions"><button class="btn btn-primary" type="button" onclick="empOpen('add')"><i class="fa fa-plus me-1"></i> Add Employee</button></div><?php endif; ?>
  </div>
  <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="empExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="empExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="empExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="empExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="empExport('print')">Print</button></div></div>
  <div class="row g-2 mb-3"><div class="col-md-6"><input class="form-control" id="empSearch" placeholder="Search"></div>
    <div class="col-md-3"><select class="form-select" id="empStatus"><option value="">All employee statuses</option><option>Active</option><option>Inactive</option></select></div>
    <div class="col-md-3"><select class="form-select" id="empDeptFilter"><option value="">All departments</option><?php foreach ($departments as $d): ?><option><?= e($d['name']) ?></option><?php endforeach; ?></select></div></div>
  <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="empTable" data-unified-ready="1">
    <thead><tr><th>S/No</th><th>Check Number</th><th>Full Name</th><th>Title</th><th>Department</th><th>Work Station</th><th>Phone</th><th>Status</th><th>Action</th></tr></thead><tbody>
    <?php foreach ($empRows as $i => $r): $act = (int)$r['is_active'] === 1;
      $data = ['id'=>(int)$r['id'],'check_no'=>$r['check_no'],'firstname'=>$r['firstname'],'middlename'=>$r['middlename']??'','surname'=>$r['surname'],'full_name'=>$r['full_name'],'email'=>$r['email_address']??'','phone'=>$r['phone_number']??'','title'=>(int)$r['title'],'department'=>(int)$r['department'],'station'=>(int)$r['work_station'],'office'=>(int)$r['office_location'],'title_name'=>$r['title_name']??'','dept_name'=>$r['dept_name']??'','office_no'=>$r['office_no']??'','username'=>$r['username']??'','active'=>$act,'self_updated'=>$r['self_updated_at']??''];
      $hasPhoto = emp_photo_path((int)$r['id']) !== ''; $hasSignature = $r['user_id'] && is_file(dirname(__DIR__) . '/storage/signatures/' . (int)$r['user_id'] . '.png');
      $data['has_photo'] = $hasPhoto; $data['has_signature'] = (bool)$hasSignature; $data['user_id'] = (int)($r['user_id'] ?? 0); ?>
    <tr data-status="<?= $act ? 'Active' : 'Inactive' ?>" data-dept="<?= e($r['dept_name'] ?? '') ?>"><td class="emp-serial"><?= $i + 1 ?></td><td><?= e($r['check_no']) ?></td><td><?= e($r['full_name']) ?></td><td><?= e($r['title_name'] ?? '—') ?></td><td><?= e($r['dept_name'] ?? '—') ?></td><td><?= e($r['station_name'] ?? '—') ?></td><td><?= e($r['phone_number'] ?: '—') ?></td>
      <td><span class="badge <?= $act ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $act ? 'Active' : 'Inactive' ?></span></td>
      <td class="user-action-cell"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for <?= e($r['check_no']) ?>"><i class="fa fa-ellipsis-v"></i></button>
        <ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e($r['check_no']) ?></li>
          <li><button class="dropdown-item task-act-view" type="button" data-emp='<?= e(json_encode($data)) ?>' onclick="empOpen('view',this)"><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
          <?php if ($canEdit): ?><li><button class="dropdown-item task-act-edit" type="button" data-emp='<?= e(json_encode($data)) ?>' onclick="empOpen('edit',this)"><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li><?php endif; ?>
          <?php if ($canUploadFiles): ?><li><button class="dropdown-item task-act-view" type="button" data-emp='<?= e(json_encode($data)) ?>' onclick="empFile('passport',this)"><span class="task-act-icon"><i class="fa fa-user-circle-o"></i></span><?= $hasPhoto ? 'Replace Passport Photo' : 'Upload Passport Photo' ?></button></li>
          <li><button class="dropdown-item task-act-view" type="button" data-emp='<?= e(json_encode($data)) ?>' onclick="empFile('signature',this)"><span class="task-act-icon"><i class="fa fa-pencil-square-o"></i></span><?= $hasSignature ? 'Replace Signature' : 'Upload Signature' ?></button></li><?php endif; ?>
          <?php if ($canToggle && !($act && (int)($r['user_id'] ?? 0) === $me)): ?><li><button class="dropdown-item <?= $act ? 'task-act-delete' : 'task-act-edit' ?>" type="button" data-id="<?= (int)$r['id'] ?>" data-to="<?= $act ? 2 : 1 ?>" data-name="<?= e($r['full_name']) ?>" data-linked="<?= $r['user_id'] ? 1 : 0 ?>" onclick="empToggle(this)"><span class="task-act-icon"><i class="fa <?= $act ? 'fa-ban' : 'fa-check-circle' ?>"></i></span><?= $act ? 'Deactivate' : 'Reactivate' ?></button></li><?php endif; ?>
        </ul></div></td></tr>
    <?php endforeach; ?>
    <tr id="empNoData" hidden><td colspan="9" class="primis-empty-state">No data available in table</td></tr>
    </tbody><tfoot><tr><th>S/No</th><th>Check Number</th><th>Full Name</th><th>Title</th><th>Department</th><th>Work Station</th><th>Phone</th><th>Status</th><th>Action</th></tr></tfoot></table></div>
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2"><small class="text-muted" id="empInfo"></small><div class="btn-group" id="empPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="empSize"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label></div>
</div>

<div class="modal fade" id="empModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable user-modal-dialog"><div class="modal-content">
  <form method="post" id="empForm" data-no-loading autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_employee"><input type="hidden" name="employee_id" id="empId" value="0">
    <div class="modal-header"><div><h2 class="modal-title fs-5" id="empTitle">Employee</h2><p class="text-muted mb-0 small" id="empSub"></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><div class="alert alert-info py-2 small" id="empTopNote" hidden><i class="fa fa-info-circle me-1"></i><span id="empTopNoteText"></span></div>
      <!-- passport photo and signature, centred at the top of View and Edit -->
      <div class="emp-media d-none" id="empFilesRow">
        <div class="emp-media-tile"><div class="emp-media-label">Passport photo</div>
          <div class="emp-media-frame"><img id="empViewPhoto" class="emp-media-photo" alt="Passport photo" hidden><div class="emp-media-empty" id="empNoPhoto"><i class="fa fa-user-circle-o"></i><span>No photo</span></div></div></div>
        <div class="emp-media-tile"><div class="emp-media-label">Signature</div>
          <div class="emp-media-frame"><img id="empViewSig" class="emp-media-sig" alt="Signature" hidden><div class="emp-media-empty" id="empNoSig"><i class="fa fa-pencil-square-o"></i><span id="empSigState">No signature</span></div></div></div>
      </div>
      <div class="row g-3">
      <div class="col-md-3"><label class="form-label" for="empCheck">Check number <span class="text-danger">*</span></label><input class="form-control" id="empCheck" name="check_no" maxlength="50" required pattern="[A-Za-z0-9._\/\-]{3,50}"></div>
      <div class="col-md-3"><label class="form-label" for="empFirst">First name <span class="text-danger">*</span></label><input class="form-control" id="empFirst" name="firstname" maxlength="100" required></div>
      <div class="col-md-3"><label class="form-label" for="empMid">Middle name</label><input class="form-control" id="empMid" name="middlename" maxlength="100"></div>
      <div class="col-md-3"><label class="form-label" for="empSur">Surname <span class="text-danger">*</span></label><input class="form-control" id="empSur" name="surname" maxlength="100" required></div>
      <div class="col-md-7"><label class="form-label" for="empEmail">Email</label><input class="form-control" type="email" id="empEmail" name="email_address" maxlength="180"></div>
      <div class="col-md-5"><label class="form-label" for="empPhone">Phone</label><input class="form-control" id="empPhone" name="phone_number" maxlength="20" pattern="\+?[0-9 ()\-]{7,20}"></div>
      <div class="col-md-6"><label class="form-label" for="empTitleSel">Title <span class="text-danger">*</span></label><select class="form-select" id="empTitleSel" name="title" required><option value="">Select the title</option><?php foreach ($titles as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e($t['title']) ?></option><?php endforeach; ?></select></div>
      <div class="col-md-6"><label class="form-label" for="empDept">Department <span class="text-danger">*</span></label><select class="form-select" id="empDept" name="department" required><option value="">Select department</option><?php foreach ($departments as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-md-8"><label class="form-label" for="empStation">Work station <span class="text-danger">*</span></label><select class="form-select" id="empStation" name="work_station" required><option value="">Select work station</option><?php foreach ($stations as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-md-4"><label class="form-label" for="empOffice">Office</label><select class="form-select" id="empOffice" name="office_location"><option value="">Select office</option><?php foreach ($offices as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['office_no']) ?></option><?php endforeach; ?></select></div>
      <div class="col-12 small text-muted" id="empLockNote" hidden><i class="fa fa-lock me-1"></i>Check number, first name, middle name and surname are fixed once the employee is added.</div>
      <div class="col-12" id="empSelfRow" hidden><div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border rounded px-3 py-2 bg-light"><span class="small" id="empSelfState"></span><div class="form-check m-0" id="empSelfAllowWrap"><input class="form-check-input" type="checkbox" id="empSelfAllow" name="allow_self_update" value="1"><label class="form-check-label small" for="empSelfAllow">Allow the employee to update his/her details once more</label></div></div></div>
      <div class="col-12 small" id="empUserRow" hidden><span class="text-muted">User account:</span> <strong id="empUser"></strong></div>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button class="btn btn-primary" type="submit" id="empSave"><i class="fa fa-save me-1"></i>Save</button></div>
  </form></div></div></div>

<div class="modal fade" id="empFileModal" tabindex="-1" aria-labelledby="empFileTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" enctype="multipart/form-data" data-no-loading>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" id="empFileAction" value=""><input type="hidden" name="employee_id" id="empFileId" value="0">
  <div class="modal-header"><h2 class="modal-title fs-5" id="empFileTitle"></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><div class="alert alert-warning small" id="empFileBlocked" hidden><i class="fa fa-exclamation-triangle me-1"></i>This employee has no user account yet. Create the account in Users first: the signature belongs to the account that signs.</div>
    <div id="empFileBody"><div id="empFileCurrent" class="mb-3 text-center" hidden><div class="emp-media-label">Current</div><div class="emp-media-frame mx-auto"><img id="empFilePreview" alt="Current file"></div></div>
    <label class="form-label" id="empFileLabel" for="empFileInput"></label><input class="form-control" type="file" id="empFileInput" required><div class="form-text" id="empFileHelp"></div></div></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="empFileSave"><i class="fa fa-upload me-1"></i>Save</button></div>
</form></div></div></div>

<div class="modal fade" id="empToggleModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_employee"><input type="hidden" name="employee_id" id="tgId"><input type="hidden" name="to_status" id="tgTo">
  <div class="modal-header"><h2 class="modal-title fs-5" id="tgTitle"></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body" id="tgBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="tgBtn"></button></div>
</form></div></div></div>

<script>
(function(){
  var $=function(i){return document.getElementById(i)};
  var ids={check:'empCheck',first:'empFirst',mid:'empMid',sur:'empSur'};
  window.empOpen=function(mode,btn){
    var d=btn?JSON.parse(btn.getAttribute('data-emp')):{id:0,check_no:'',firstname:'',middlename:'',surname:'',email:'',phone:'',title:'',department:'',station:1,office:'',username:''};   // a new employee starts at the Regional Commissioners Office
    $('empId').value=d.id||0; $('empCheck').value=d.check_no; $('empFirst').value=d.firstname; $('empMid').value=d.middlename; $('empSur').value=d.surname;
    $('empEmail').value=d.email; $('empPhone').value=d.phone; $('empTitleSel').value=d.title||''; $('empDept').value=d.department||''; $('empStation').value=d.station||''; $('empOffice').value=d.office||'';
    var view=mode==='view', edit=mode==='edit', add=mode==='add';
    // Check number and names: editable only when adding; readonly (never submitted as editable) in edit/view.
    ['empCheck','empFirst','empMid','empSur'].forEach(function(k){var el=$(k);el.readOnly=!add;el.disabled=false;el.classList.toggle('bg-light',!add);});
    ['empEmail','empPhone'].forEach(function(k){$(k).readOnly=view});
    ['empTitleSel','empDept','empStation','empOffice'].forEach(function(k){$(k).disabled=view});
    $('empLockNote').hidden=add; $('empSave').hidden=view;
    $('empTopNote').hidden=view; $('empTopNoteText').innerHTML=add?'Check the check number and names carefully: they <strong>cannot be changed</strong> after saving.':'Changes are saved immediately and recorded in the audit log.';
    $('empTitle').textContent=add?'Add Employee':(edit?'Edit Employee':'Employee Details');
    $('empSub').textContent=add?'Check number and names cannot be changed after saving.':(d.full_name||'');
    $('empUserRow').hidden=!(view&&d.username); $('empUser').textContent=d.username||'';
    // one-time self-update (Profile > Update my information): show whether it was used; when editing, the administrator may allow one more
    var self=d.self_updated||''; $('empSelfRow').hidden=add; $('empSelfAllow').checked=false; $('empSelfAllowWrap').hidden=!(edit&&self);
    $('empSelfState').innerHTML=self?'<i class=\"fa fa-lock me-1\"></i>The employee updated his/her own details on <strong>'+self.replace(/:\d\d$/,'')+'</strong>. Further changes are made here.':'<i class=\"fa fa-unlock me-1\"></i>The employee has <strong>not yet</strong> used the one-time update of his/her own details (Profile).';
    // photo and signature at the top: View and Edit (a new employee has none yet)
    var showFiles=!add, t='&t='+Date.now();
    $('empFilesRow').classList.toggle('d-none',!showFiles);
    $('empViewPhoto').hidden=!d.has_photo; $('empNoPhoto').hidden=!!d.has_photo; $('empViewPhoto').src=showFiles&&d.has_photo?'employee-photo.php?id='+d.id+t:'';
    $('empViewSig').hidden=!d.has_signature; $('empNoSig').hidden=!!d.has_signature; $('empViewSig').src=showFiles&&d.has_signature?'official-permission-file.php?signature=1&user='+d.user_id+t:'';
    $('empSigState').textContent=d.user_id?'No signature':'No user account yet';
    bootstrap.Modal.getOrCreateInstance($('empModal')).show();
  };
  window.empFile=function(kind,btn){
    var d=JSON.parse(btn.getAttribute('data-emp')), sig=kind==='signature', has=sig?d.has_signature:d.has_photo, blocked=sig&&!d.user_id, input=$('empFileInput');
    $('empFileAction').value=sig?'save_signature':'save_passport'; $('empFileId').value=d.id;
    $('empFileTitle').textContent=(sig?'Signature of ':'Passport photo of ')+d.full_name;
    $('empFileLabel').textContent=sig?'Signature in PNG format *':'Passport photo, JPG or PNG *';
    $('empFileHelp').textContent=sig?'PNG only, up to 1 MB. A transparent background prints best. Forms already signed keep the signature they were signed with.':'JPG or PNG, up to 2 MB, upright, at least 150 x 150 pixels.';
    input.name=sig?'signature':'passport'; input.accept=sig?'.png,image/png':'.jpg,.jpeg,.png,image/jpeg,image/png'; input.value=''; input.required=!blocked;
    $('empFileBlocked').hidden=!blocked; $('empFileBody').hidden=blocked; $('empFileSave').hidden=blocked;
    $('empFileCurrent').hidden=!has; $('empFilePreview').src=has?(sig?'official-permission-file.php?signature=1&user='+d.user_id:'employee-photo.php?id='+d.id)+'&t='+Date.now():'';
    bootstrap.Modal.getOrCreateInstance($('empFileModal')).show();
  };
  window.empToggle=function(b){
    var to=b.dataset.to==='1';
    $('tgId').value=b.dataset.id; $('tgTo').value=b.dataset.to;
    $('tgTitle').textContent=to?'Reactivate employee':'Deactivate employee';
    $('tgBody').textContent=to?('Reactivate '+b.dataset.name+'? The linked user account (if any) stays disabled until re-enabled from Users.')
      :('Deactivate '+b.dataset.name+'?'+(b.dataset.linked==='1'?' Their user account will be closed and all sessions signed out.':'')+' The record is kept for history.');
    $('tgBtn').textContent=to?'Reactivate':'Deactivate'; $('tgBtn').className='btn '+(to?'btn-primary':'btn-danger');
    bootstrap.Modal.getOrCreateInstance($('empToggleModal')).show();
  };
  var rows=[].slice.call(document.querySelectorAll('#empTable tbody tr[data-status]')), page=1;
  function visible(){var q=$('empSearch').value.toLowerCase().trim(),st=$('empStatus').value,dp=$('empDeptFilter').value;
    return rows.filter(function(r){return r.innerText.toLowerCase().indexOf(q)>-1&&(!st||r.dataset.status===st)&&(!dp||r.dataset.dept===dp);});}
  function render(){
    var vis=visible(),size=Number($('empSize').value)||10,pages=Math.max(1,Math.ceil(vis.length/size));page=Math.min(page,pages);
    rows.forEach(function(r){r.hidden=true});$('empNoData').hidden=vis.length>0;
    vis.slice((page-1)*size,page*size).forEach(function(r,i){r.hidden=false;r.querySelector('.emp-serial').textContent=(page-1)*size+i+1;});
    $('empInfo').textContent=vis.length?('Showing '+((page-1)*size+1)+'\u2013'+Math.min(page*size,vis.length)+' of '+vis.length+' employees'):'No matching employees';
    var nav=$('empPages');nav.innerHTML='';
    function add(label,dis,act,fn){var b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(act?'btn-primary':'btn-outline-secondary');b.textContent=label;b.disabled=dis;b.onclick=fn;nav.appendChild(b);}
    add('Previous',page===1,false,function(){page--;render()});
    for(var i=1;i<=pages;i++){if(pages>7&&Math.abs(i-page)>2&&i!==1&&i!==pages)continue;(function(n){add(String(n),false,n===page,function(){page=n;render()})})(i);}
    add('Next',page===pages,false,function(){page++;render()});
  }
  $('empTable').addEventListener('primis:table-sorted',function(){rows.sort(function(a,b){return a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING?-1:1});page=1;render();});
  ['input','change'].forEach(function(ev){$('empSearch').addEventListener(ev,function(){page=1;render()});$('empStatus').addEventListener(ev,function(){page=1;render()});$('empDeptFilter').addEventListener(ev,function(){page=1;render()});$('empSize').addEventListener(ev,function(){page=1;render()});});
  window.empExport=function(kind){
    var t=$('empTable');var rws=[].slice.call(t.querySelectorAll('thead tr, tbody tr')).filter(function(r){return r.closest('thead')||(!r.hidden&&r.id!=='empNoData')});
    var clean=rws.map(function(r){return [].slice.call(r.querySelectorAll('th,td')).slice(0,8).map(function(c){return c.innerText.trim()})});
    var esc=function(v){return v.replace(/&/g,'&amp;').replace(/</g,'&lt;')};
    if(kind==='copy'){if(navigator.clipboard)navigator.clipboard.writeText(clean.map(function(r){return r.join('\t')}).join('\n'));return;}
    if(kind==='print'||kind==='pdf'){var w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><title>PRIMIS Employees</title><style>body{font:12px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:6px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>PRIMIS Employees</h2><table>'+clean.map(function(r,i){return '<tr>'+r.map(function(c){return (i?'<td>':'<th>')+esc(c)+(i?'</td>':'</th>')}).join('')+'</tr>'}).join('')+'</table></body></html>');w.document.close();w.focus();setTimeout(function(){w.print()},300);return;}
    var body=kind==='excel'?'<html><head><meta charset="UTF-8"></head><body><table>'+clean.map(function(r){return '<tr>'+r.map(function(c){return '<td>'+esc(c)+'</td>'}).join('')+'</tr>'}).join('')+'</table></body></html>':clean.map(function(r){return r.map(function(c){return '"'+c.replace(/"/g,'""')+'"'}).join(',')}).join('\n');
    var a=document.createElement('a');a.href=URL.createObjectURL(new Blob([body],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download='employees.'+(kind==='excel'?'xls':'csv');a.click();
  };
  render();
})();
</script>
