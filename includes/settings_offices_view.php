<?php
/** Settings > Office Locations tab (rendered inside public/settings.php). Expects $pdo. */
$canManageOffices = user_can(OFFICE_PERM);
$officeRows = [];
try {
    $officeRows = $pdo->query("SELECT o.id, o.office_no, o.is_active, (SELECT COUNT(*) FROM employees e WHERE e.office_location=o.id) AS staff
        FROM office_locations o ORDER BY o.is_active DESC, o.id")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { echo '<div class="alert alert-warning">Office locations could not be loaded.</div>'; }
$officeMsgs = ['office_added' => 'Office added.', 'office_updated' => 'Office updated.', 'office_activated' => 'Office activated: it is offered again when choosing an employee\'s office.',
    'office_deactivated' => 'Office deactivated: employees who sit there keep it, but it is no longer offered for new choices.'];
if (isset($officeMsgs[$_GET['saved'] ?? ''])): ?><script>document.addEventListener('DOMContentLoaded',function(){var a=document.querySelector('.alert-success');if(a)a.textContent=<?= json_encode($officeMsgs[$_GET['saved']]) ?>;});</script><?php endif;
if (!$canManageOffices): ?><div class="alert alert-warning">You do not have permission to manage office locations.</div><?php return; endif; ?>
<div class="settings-table-frame">
  <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:space-between">
    <div class="small text-muted"><?= count($officeRows) ?> office locations</div>
    <div class="page-actions"><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#officeModal"><i class="fa fa-plus me-1"></i> Add Office</button></div>
  </div>
  <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="officeSearch" placeholder="Search office"></div>
    <div class="col-md-4"><select class="form-select" id="officeStatus"><option value="">All statuses</option><option>Active</option><option>Inactive</option></select></div></div>
  <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="officeTable" data-unified-ready="1" data-export="Office locations">
    <thead><tr><th>S/No</th><th>Office</th><th>Employees</th><th>Status</th><th>Action</th></tr></thead><tbody>
    <?php foreach ($officeRows as $i => $r): $act = (int)$r['is_active'] === 1;
      $d = ['id' => (int)$r['id'], 'office_no' => $r['office_no'], 'staff' => (int)$r['staff']]; ?>
    <tr data-status="<?= $act ? 'Active' : 'Inactive' ?>"><td class="office-serial"><?= $i + 1 ?></td><td><?= e($r['office_no']) ?></td><td class="text-center"><?= (int)$r['staff'] ?></td>
      <td><span class="badge <?= $act ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $act ? 'Active' : 'Inactive' ?></span></td>
      <td class="user-action-cell"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for office <?= e($r['office_no']) ?>"><i class="fa fa-ellipsis-v"></i></button>
        <ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e($r['office_no']) ?></li>
          <li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#officeModal" data-office='<?= e(json_encode($d)) ?>'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li>
          <li><button class="dropdown-item <?= $act ? 'task-act-delete' : 'task-act-submit' ?>" type="button" data-office-toggle="<?= $act ? 'deactivate' : 'activate' ?>" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['office_no']) ?>" data-staff="<?= (int)$r['staff'] ?>"><span class="task-act-icon"><i class="fa <?= $act ? 'fa-ban' : 'fa-check-circle' ?>"></i></span><?= $act ? 'Deactivate' : 'Activate' ?></button></li>
        </ul></div></td></tr>
    <?php endforeach; ?>
    <tr id="officeNoData" <?= $officeRows ? 'hidden' : '' ?>><td colspan="5" class="primis-empty-state">No data available in table</td></tr>
    </tbody><tfoot><tr><th>S/No</th><th>Office</th><th>Employees</th><th>Status</th><th>Action</th></tr></tfoot></table></div>
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2"><small class="text-muted" id="officeInfo"></small><div class="btn-group" id="officePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="officeSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div>

<div class="modal fade" id="officeModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading autocomplete="off">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_office"><input type="hidden" name="office_id" id="officeId" value="0">
  <div class="modal-header"><div><h2 class="modal-title fs-5" id="officeModalTitle">Add Office</h2><p class="text-muted mb-0 small" id="officeModalNote"></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><label class="form-label" for="officeNo">Office number or name <span class="text-danger">*</span></label><input class="form-control" id="officeNo" name="office_no" maxlength="20" required placeholder="e.g. 12A or Reception"><div class="form-text">Up to 20 characters; must be unique.</div></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit"><i class="fa fa-save me-1"></i> Save</button></div>
</form></div></div></div>

<div class="modal fade" id="officeToggleModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_office"><input type="hidden" name="office_id" id="officeTgId">
  <div class="modal-header"><h2 class="modal-title fs-5" id="officeTgTitle"></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body" id="officeTgBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="officeTgBtn"></button></div>
</form></div></div></div>
<script>
(function(){
  var $=function(i){return document.getElementById(i)}, KEY='primis.offices.view';
  $('officeModal').addEventListener('show.bs.modal',function(ev){
    var t=ev.relatedTarget,raw=t&&t.getAttribute?t.getAttribute('data-office'):null,d=null;if(raw){try{d=JSON.parse(raw)}catch(_){}}
    $('officeId').value=d?d.id:0;$('officeNo').value=d?d.office_no:'';
    $('officeModalTitle').textContent=d?'Edit Office':'Add Office';
    $('officeModalNote').textContent=d?(d.staff?d.staff+' employee(s) sit in this office; a change shows for all of them.':'No employee sits in this office yet.'):'A new office is active and can be chosen for employees straight away.';
  });
  $('officeModal').addEventListener('shown.bs.modal',function(){ $('officeNo').focus(); });
  document.addEventListener('click',function(ev){
    var b=ev.target.closest&&ev.target.closest('[data-office-toggle]');if(!b)return;
    var act=b.dataset.officeToggle==='activate', n=Number(b.dataset.staff)||0;
    $('officeTgId').value=b.dataset.id;
    $('officeTgTitle').textContent=(act?'Activate ':'Deactivate ')+'office';
    $('officeTgBody').textContent=act?('Activate office "'+b.dataset.name+'"? It will be offered again when choosing an employee\'s office.')
      :('Deactivate office "'+b.dataset.name+'"? It will no longer be offered when choosing an office.'+(n?' The '+n+' employee(s) who sit there keep it.':''));
    $('officeTgBtn').textContent=act?'Activate':'Deactivate';$('officeTgBtn').className='btn '+(act?'btn-primary':'btn-danger');
    bootstrap.Modal.getOrCreateInstance($('officeToggleModal')).show();
  });
  var rows=[].slice.call(document.querySelectorAll('#officeTable tbody tr[data-status]')), page=1;
  // keep the search, filter and page across the reload after each save (this browser only)
  try{var sv=JSON.parse(sessionStorage.getItem(KEY)||'null'); if(sv&&/[?&]saved=/.test(location.search)){$('officeSearch').value=sv.q||'';$('officeStatus').value=sv.st||'';$('officeSize').value=sv.size||'25';page=sv.page||1;}}catch(_){}
  function remember(){try{sessionStorage.setItem(KEY,JSON.stringify({q:$('officeSearch').value,st:$('officeStatus').value,size:$('officeSize').value,page:page}))}catch(_){}}
  function visible(){var q=$('officeSearch').value.toLowerCase().trim(),st=$('officeStatus').value;
    return rows.filter(function(r){return r.cells[1].innerText.toLowerCase().indexOf(q)>-1&&(!st||r.dataset.status===st);});}
  function render(){
    var vis=visible(),size=Number($('officeSize').value)||25,pages=Math.max(1,Math.ceil(vis.length/size));page=Math.min(Math.max(1,page),pages);
    rows.forEach(function(r){r.hidden=true});$('officeNoData').hidden=vis.length>0;
    vis.slice((page-1)*size,page*size).forEach(function(r,i){r.hidden=false;r.querySelector('.office-serial').textContent=(page-1)*size+i+1;});
    $('officeInfo').textContent=vis.length?('Showing '+((page-1)*size+1)+'–'+Math.min(page*size,vis.length)+' of '+vis.length+' offices'):'No matching offices';
    var nav=$('officePages');nav.innerHTML='';
    function add(label,dis,act,fn){var b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(act?'btn-primary':'btn-outline-secondary');b.textContent=label;b.disabled=dis;b.onclick=fn;nav.appendChild(b);}
    add('Previous',page===1,false,function(){page--;render()});
    for(var i=1;i<=pages;i++){if(pages>7&&Math.abs(i-page)>2&&i!==1&&i!==pages)continue;(function(n){add(String(n),false,n===page,function(){page=n;render()})})(i);}
    add('Next',page===pages,false,function(){page++;render()});
    remember();
  }
  $('officeTable').addEventListener('primis:table-sorted',function(){rows.sort(function(a,b){return a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING?-1:1});page=1;render();});
  ['officeSearch','officeStatus','officeSize'].forEach(function(id){['input','change'].forEach(function(ev){$(id).addEventListener(ev,function(){page=1;render()})})});
  render();
})();
</script>
