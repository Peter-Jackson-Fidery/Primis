<?php
/** Settings > Departments tab (rendered inside public/settings.php). Expects $pdo. */
$canManageDepts = user_can(DEPT_PERM);
$deptRows = [];
try {
    $deptRows = $pdo->query("SELECT d.id, d.name, d.swahili_name, d.abbreviation, d.is_active,
            (SELECT COUNT(*) FROM employees e WHERE e.department=d.id) AS staff,
            (SELECT COUNT(DISTINCT t.task_code) FROM tasksmis_tasks t WHERE t.department=d.id) AS requests
        FROM departments d ORDER BY d.is_active DESC, d.name")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { echo '<div class="alert alert-warning">Departments could not be loaded. Run database/migration_departments_swahili.sql.</div>'; }
$deptMsgs = ['dept_added' => 'Department added.', 'dept_updated' => 'Department updated.',
    'dept_activated' => 'Department activated: it appears again in selection lists, report filters and budget screens.',
    'dept_deactivated' => 'Department deactivated: its employees, fund requests and budgets are kept, but it no longer appears in selection lists, report filters or budget screens.'];
if (isset($deptMsgs[$_GET['saved'] ?? ''])): ?><script>document.addEventListener('DOMContentLoaded',function(){var a=document.querySelector('.alert-success');if(a)a.textContent=<?= json_encode($deptMsgs[$_GET['saved']]) ?>;});</script><?php endif;
if (!$canManageDepts): ?><div class="alert alert-warning">You do not have permission to manage departments.</div><?php return; endif;
$missingSw = count(array_filter($deptRows, static fn($r) => trim((string)$r['swahili_name']) === '')); ?>
<div class="settings-table-frame">
  <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:space-between">
    <div class="small text-muted"><?= count($deptRows) ?> departments<?= $missingSw ? ' &middot; <span class="text-warning-emphasis fw-semibold">' . $missingSw . ' without a Swahili name</span>' : ' &middot; all have a Swahili name' ?></div>
    <div class="page-actions"><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#deptModal"><i class="fa fa-plus me-1"></i> Add Department</button></div>
  </div>
  <div class="row g-2 mb-3"><div class="col-md-6"><input class="form-control" id="deptSearch" placeholder="Search name, Swahili name or abbreviation"></div>
    <div class="col-md-3"><select class="form-select" id="deptSwFilter"><option value="">All Swahili names</option><option value="missing">Swahili name missing</option><option value="filled">Swahili name filled</option></select></div>
    <div class="col-md-3"><select class="form-select" id="deptStatus"><option value="">All statuses</option><option>Active</option><option>Inactive</option></select></div></div>
  <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="deptTable" data-unified-ready="1" data-export="Departments">
    <thead><tr><th>S/No</th><th>Department</th><th>Swahili Name</th><th>Abbreviation</th><th>Employees</th><th>Status</th><th>Action</th></tr></thead><tbody>
    <?php foreach ($deptRows as $i => $r): $act = (int)$r['is_active'] === 1; $sw = trim((string)$r['swahili_name']);
      $d = ['id' => (int)$r['id'], 'name' => $r['name'], 'swahili_name' => $sw, 'abbreviation' => (string)$r['abbreviation'], 'staff' => (int)$r['staff']]; ?>
    <tr data-status="<?= $act ? 'Active' : 'Inactive' ?>" data-sw="<?= $sw === '' ? 'missing' : 'filled' ?>"><td class="dept-serial"><?= $i + 1 ?></td><td><?= e($r['name']) ?></td>
      <td><?= $sw !== '' ? e($sw) : '<span class="text-muted fst-italic">Not set</span>' ?></td><td><?= e((string)$r['abbreviation']) ?: '<span class="text-muted fst-italic">Not set</span>' ?></td>
      <td class="text-center"><?= (int)$r['staff'] ?></td>
      <td><span class="badge <?= $act ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $act ? 'Active' : 'Inactive' ?></span></td>
      <td class="user-action-cell"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for <?= e($r['name']) ?>"><i class="fa fa-ellipsis-v"></i></button>
        <ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e((string)$r['abbreviation'] ?: $r['name']) ?></li>
          <li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#deptModal" data-dept='<?= e(json_encode($d)) ?>'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li>
          <li><button class="dropdown-item <?= $act ? 'task-act-delete' : 'task-act-submit' ?>" type="button" data-dept-toggle="<?= $act ? 'deactivate' : 'activate' ?>" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>" data-staff="<?= (int)$r['staff'] ?>" data-requests="<?= (int)$r['requests'] ?>"><span class="task-act-icon"><i class="fa <?= $act ? 'fa-ban' : 'fa-check-circle' ?>"></i></span><?= $act ? 'Deactivate' : 'Activate' ?></button></li>
        </ul></div></td></tr>
    <?php endforeach; ?>
    <tr id="deptNoData" <?= $deptRows ? 'hidden' : '' ?>><td colspan="7" class="primis-empty-state">No data available in table</td></tr>
    </tbody><tfoot><tr><th>S/No</th><th>Department</th><th>Swahili Name</th><th>Abbreviation</th><th>Employees</th><th>Status</th><th>Action</th></tr></tfoot></table></div>
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2"><small class="text-muted" id="deptInfo"></small><div class="btn-group" id="deptPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="deptSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div>

<div class="modal fade" id="deptModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading autocomplete="off">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_department"><input type="hidden" name="dept_id" id="deptId" value="0">
  <div class="modal-header"><div><h2 class="modal-title fs-5" id="deptModalTitle">Add Department</h2><p class="text-muted mb-0 small" id="deptModalNote"></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-12"><label class="form-label" for="deptName">Department <span class="text-danger">*</span></label><input class="form-control" id="deptName" name="name" maxlength="255" required placeholder="e.g. Information and Communication Technology Unit"></div>
    <div class="col-12"><label class="form-label" for="deptSw">Swahili name</label><input class="form-control" id="deptSw" name="swahili_name" maxlength="255" placeholder="e.g. Kitengo cha Teknolojia ya Habari na Mawasiliano"></div>
    <div class="col-md-7"><label class="form-label" for="deptAbbr">Abbreviation <span class="text-danger">*</span></label><input class="form-control" id="deptAbbr" name="abbreviation" maxlength="30" required placeholder="e.g. ICT"><div class="form-text">Shown as the section/unit in reports; must be unique.</div></div>
  </div></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit"><i class="fa fa-save me-1"></i> Save</button></div>
</form></div></div></div>

<div class="modal fade" id="deptToggleModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_department"><input type="hidden" name="dept_id" id="deptTgId">
  <div class="modal-header"><h2 class="modal-title fs-5" id="deptTgTitle"></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body" id="deptTgBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="deptTgBtn"></button></div>
</form></div></div></div>
<script>
(function(){
  var $=function(i){return document.getElementById(i)}, KEY='primis.departments.view';
  $('deptModal').addEventListener('show.bs.modal',function(ev){
    var t=ev.relatedTarget,raw=t&&t.getAttribute?t.getAttribute('data-dept'):null,d=null;if(raw){try{d=JSON.parse(raw)}catch(_){}}
    $('deptId').value=d?d.id:0;$('deptName').value=d?d.name:'';$('deptSw').value=d?d.swahili_name:'';$('deptAbbr').value=d?d.abbreviation:'';
    $('deptModalTitle').textContent=d?'Edit Department':'Add Department';
    $('deptModalNote').textContent=d?(d.staff?d.staff+' employee(s) belong to this department; a change shows everywhere it is used.':'No employee belongs to this department yet.'):'A new department is active straight away.';
  });
  $('deptModal').addEventListener('shown.bs.modal',function(){ ($('deptId').value!=='0'&&!$('deptSw').value?$('deptSw'):$('deptName')).focus(); });
  document.addEventListener('click',function(ev){
    var b=ev.target.closest&&ev.target.closest('[data-dept-toggle]');if(!b)return;
    var act=b.dataset.deptToggle==='activate', n=Number(b.dataset.staff)||0, q=Number(b.dataset.requests)||0;
    $('deptTgId').value=b.dataset.id;
    $('deptTgTitle').textContent=(act?'Activate ':'Deactivate ')+'department';
    $('deptTgBody').textContent=act?('Activate "'+b.dataset.name+'"? It will appear again in selection lists, report filters and budget screens.')
      :('Deactivate "'+b.dataset.name+'"? It will no longer appear in selection lists, report filters or budget screens.'+((n||q)?' Its '+n+' employee(s) and '+q.toLocaleString()+' fund request(s) are kept.':''));
    $('deptTgBtn').textContent=act?'Activate':'Deactivate';$('deptTgBtn').className='btn '+(act?'btn-primary':'btn-danger');
    bootstrap.Modal.getOrCreateInstance($('deptToggleModal')).show();
  });
  var rows=[].slice.call(document.querySelectorAll('#deptTable tbody tr[data-status]')), page=1;
  // keep the search, filters and page across the reload after each save (this browser only)
  try{var sv=JSON.parse(sessionStorage.getItem(KEY)||'null'); if(sv&&/[?&]saved=/.test(location.search)){$('deptSearch').value=sv.q||'';$('deptSwFilter').value=sv.sw||'';$('deptStatus').value=sv.st||'';$('deptSize').value=sv.size||'25';page=sv.page||1;}}catch(_){}
  function remember(){try{sessionStorage.setItem(KEY,JSON.stringify({q:$('deptSearch').value,sw:$('deptSwFilter').value,st:$('deptStatus').value,size:$('deptSize').value,page:page}))}catch(_){}}
  function visible(){var q=$('deptSearch').value.toLowerCase().trim(),sw=$('deptSwFilter').value,st=$('deptStatus').value;
    return rows.filter(function(r){return r.innerText.toLowerCase().indexOf(q)>-1&&(!sw||r.dataset.sw===sw)&&(!st||r.dataset.status===st);});}
  function render(){
    var vis=visible(),size=Number($('deptSize').value)||25,pages=Math.max(1,Math.ceil(vis.length/size));page=Math.min(Math.max(1,page),pages);
    rows.forEach(function(r){r.hidden=true});$('deptNoData').hidden=vis.length>0;
    vis.slice((page-1)*size,page*size).forEach(function(r,i){r.hidden=false;r.querySelector('.dept-serial').textContent=(page-1)*size+i+1;});
    $('deptInfo').textContent=vis.length?('Showing '+((page-1)*size+1)+'–'+Math.min(page*size,vis.length)+' of '+vis.length+' departments'):'No matching departments';
    var nav=$('deptPages');nav.innerHTML='';
    function add(label,dis,act,fn){var b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(act?'btn-primary':'btn-outline-secondary');b.textContent=label;b.disabled=dis;b.onclick=fn;nav.appendChild(b);}
    add('Previous',page===1,false,function(){page--;render()});
    for(var i=1;i<=pages;i++){if(pages>7&&Math.abs(i-page)>2&&i!==1&&i!==pages)continue;(function(n){add(String(n),false,n===page,function(){page=n;render()})})(i);}
    add('Next',page===pages,false,function(){page++;render()});
    remember();
  }
  $('deptTable').addEventListener('primis:table-sorted',function(){rows.sort(function(a,b){return a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING?-1:1});page=1;render();});
  ['deptSearch','deptSwFilter','deptStatus','deptSize'].forEach(function(id){['input','change'].forEach(function(ev){$(id).addEventListener(ev,function(){page=1;render()})})});
  render();
})();
</script>
