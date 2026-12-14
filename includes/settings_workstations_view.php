<?php
/** Settings > Work Stations tab (rendered inside public/settings.php). Expects $pdo. */
$canManageWs = user_can(WS_PERM);
$wsList = [];
try {
    $wsList = $pdo->query("SELECT w.id, w.name, w.swahili_name, w.station_name, w.is_active, (SELECT COUNT(*) FROM employees e WHERE e.work_station=w.id AND e.is_active=1) AS staff
        FROM work_stations w ORDER BY w.is_active DESC, w.id")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { echo '<div class="alert alert-warning">Work stations could not be loaded.</div>'; }
$wsMsgs = ['ws_added' => 'Work station added.', 'ws_updated' => 'Work station updated.', 'ws_activated' => 'Work station activated: it is offered again when choosing an employee\'s work station.',
    'ws_deactivated' => 'Work station deactivated: it is no longer offered when choosing an employee\'s work station.'];
if (isset($wsMsgs[$_GET['saved'] ?? ''])): ?><script>document.addEventListener('DOMContentLoaded',function(){var a=document.querySelector('.alert-success');if(a)a.textContent=<?= json_encode($wsMsgs[$_GET['saved']]) ?>;});</script><?php endif;
if (!$canManageWs): ?><div class="alert alert-warning">You do not have permission to manage work stations.</div><?php return; endif;
$missingSw = count(array_filter($wsList, static fn($r) => trim((string)$r['swahili_name']) === '')); ?>
<div class="settings-table-frame">
  <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:space-between">
    <div class="small text-muted"><?= count($wsList) ?> work stations<?= $missingSw ? ' &middot; <span class="text-warning-emphasis fw-semibold">' . $missingSw . ' without a Swahili name</span>' : ' &middot; all have a Swahili name' ?></div>
    <div class="page-actions"><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#wsModal"><i class="fa fa-plus me-1"></i> Add Work Station</button></div>
  </div>
  <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="wsSearch" placeholder="Search name, Swahili name or station"></div>
    <div class="col-md-4"><select class="form-select" id="wsStatus"><option value="">All statuses</option><option>Active</option><option>Inactive</option></select></div></div>
  <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="wsTable" data-unified-ready="1" data-export="Work stations">
    <thead><tr><th>S/No</th><th>Work Station</th><th>Swahili Name</th><th>Station on Forms</th><th>Active Employees</th><th>Status</th><th>Action</th></tr></thead><tbody>
    <?php foreach ($wsList as $i => $r): $act = (int)$r['is_active'] === 1; $sw = trim((string)$r['swahili_name']); $stn = trim((string)$r['station_name']);
      $d = ['id' => (int)$r['id'], 'name' => $r['name'], 'swahili_name' => $sw, 'station_name' => $stn, 'staff' => (int)$r['staff']];
      $locked = $act && ((int)$r['id'] === WS_DEFAULT_ID || (int)$r['staff'] > 0); ?>
    <tr data-status="<?= $act ? 'Active' : 'Inactive' ?>"><td class="ws-serial"><?= $i + 1 ?></td><td><?= e($r['name']) ?><?= (int)$r['id'] === WS_DEFAULT_ID ? ' <span class="badge text-bg-light border">Default</span>' : '' ?></td>
      <td><?= $sw !== '' ? e($sw) : '<span class="text-muted fst-italic">Not set</span>' ?></td><td><?= $stn !== '' ? e($stn) : '<span class="text-muted fst-italic">Not set</span>' ?></td>
      <td class="text-center"><?= (int)$r['staff'] ?></td>
      <td><span class="badge <?= $act ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $act ? 'Active' : 'Inactive' ?></span></td>
      <td class="user-action-cell"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for <?= e($r['name']) ?>"><i class="fa fa-ellipsis-v"></i></button>
        <ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e($stn !== '' ? $stn : $r['name']) ?></li>
          <li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#wsModal" data-ws='<?= e(json_encode($d)) ?>'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li>
          <?php if ($locked): ?><li><span class="dropdown-item-text small text-muted" style="max-width:240px;white-space:normal"><i class="fa fa-lock me-1"></i><?= (int)$r['id'] === WS_DEFAULT_ID ? 'Default for new employees: cannot be deactivated' : 'Has active employees: move them before deactivating' ?></span></li>
          <?php else: ?><li><button class="dropdown-item <?= $act ? 'task-act-delete' : 'task-act-submit' ?>" type="button" data-ws-toggle="<?= $act ? 'deactivate' : 'activate' ?>" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>"><span class="task-act-icon"><i class="fa <?= $act ? 'fa-ban' : 'fa-check-circle' ?>"></i></span><?= $act ? 'Deactivate' : 'Activate' ?></button></li><?php endif; ?>
        </ul></div></td></tr>
    <?php endforeach; ?>
    <tr id="wsNoData" <?= $wsList ? 'hidden' : '' ?>><td colspan="7" class="primis-empty-state">No data available in table</td></tr>
    </tbody><tfoot><tr><th>S/No</th><th>Work Station</th><th>Swahili Name</th><th>Station on Forms</th><th>Active Employees</th><th>Status</th><th>Action</th></tr></tfoot></table></div>
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2"><small class="text-muted" id="wsInfo"></small><div class="btn-group" id="wsPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="wsSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div>

<div class="modal fade" id="wsModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading autocomplete="off">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_workstation"><input type="hidden" name="ws_id" id="wsId" value="0">
  <div class="modal-header"><div><h2 class="modal-title fs-5" id="wsModalTitle">Add Work Station</h2><p class="text-muted mb-0 small" id="wsModalNote"></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-12"><label class="form-label" for="wsName">Work station <span class="text-danger">*</span></label><input class="form-control" id="wsName" name="name" maxlength="150" required placeholder="e.g. District Commissioners Office - Kibaha"></div>
    <div class="col-12"><label class="form-label" for="wsSw">Swahili name</label><input class="form-control" id="wsSw" name="swahili_name" maxlength="150" placeholder="e.g. Ofisi ya Mkuu wa Wilaya - Kibaha"></div>
    <div class="col-md-7"><label class="form-label" for="wsStn">Station on forms</label><input class="form-control" id="wsStn" name="station_name" maxlength="60" placeholder="e.g. Kibaha"><div class="form-text">The town printed as "Station" on sick sheets.</div></div>
  </div></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit"><i class="fa fa-save me-1"></i> Save</button></div>
</form></div></div></div>

<div class="modal fade" id="wsToggleModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_workstation"><input type="hidden" name="ws_id" id="wsTgId">
  <div class="modal-header"><h2 class="modal-title fs-5" id="wsTgTitle"></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body" id="wsTgBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="wsTgBtn"></button></div>
</form></div></div></div>
<script>
(function(){
  var $=function(i){return document.getElementById(i)}, KEY='primis.workstations.view';
  $('wsModal').addEventListener('show.bs.modal',function(ev){
    var t=ev.relatedTarget,raw=t&&t.getAttribute?t.getAttribute('data-ws'):null,d=null;if(raw){try{d=JSON.parse(raw)}catch(_){}}
    $('wsId').value=d?d.id:0;$('wsName').value=d?d.name:'';$('wsSw').value=d?d.swahili_name:'';$('wsStn').value=d?d.station_name:'';
    $('wsModalTitle').textContent=d?'Edit Work Station':'Add Work Station';
    $('wsModalNote').textContent=d?(d.staff?d.staff+' active employee(s) work here; a change shows for all of them.':'No active employee works here yet.'):'A new work station is active and can be chosen for employees straight away.';
  });
  $('wsModal').addEventListener('shown.bs.modal',function(){ $('wsName').focus(); });
  document.addEventListener('click',function(ev){
    var b=ev.target.closest&&ev.target.closest('[data-ws-toggle]');if(!b)return;
    var act=b.dataset.wsToggle==='activate';
    $('wsTgId').value=b.dataset.id;
    $('wsTgTitle').textContent=(act?'Activate ':'Deactivate ')+'work station';
    $('wsTgBody').textContent=act?('Activate "'+b.dataset.name+'"? It will be offered again when choosing an employee\'s work station.')
      :('Deactivate "'+b.dataset.name+'"? It will no longer be offered when choosing an employee\'s work station.');
    $('wsTgBtn').textContent=act?'Activate':'Deactivate';$('wsTgBtn').className='btn '+(act?'btn-primary':'btn-danger');
    bootstrap.Modal.getOrCreateInstance($('wsToggleModal')).show();
  });
  var rows=[].slice.call(document.querySelectorAll('#wsTable tbody tr[data-status]')), page=1;
  // keep the search, filter and page across the reload after each save (this browser only)
  try{var sv=JSON.parse(sessionStorage.getItem(KEY)||'null'); if(sv&&/[?&]saved=/.test(location.search)){$('wsSearch').value=sv.q||'';$('wsStatus').value=sv.st||'';$('wsSize').value=sv.size||'25';page=sv.page||1;}}catch(_){}
  function remember(){try{sessionStorage.setItem(KEY,JSON.stringify({q:$('wsSearch').value,st:$('wsStatus').value,size:$('wsSize').value,page:page}))}catch(_){}}
  function visible(){var q=$('wsSearch').value.toLowerCase().trim(),st=$('wsStatus').value;
    return rows.filter(function(r){return r.innerText.toLowerCase().indexOf(q)>-1&&(!st||r.dataset.status===st);});}
  function render(){
    var vis=visible(),size=Number($('wsSize').value)||25,pages=Math.max(1,Math.ceil(vis.length/size));page=Math.min(Math.max(1,page),pages);
    rows.forEach(function(r){r.hidden=true});$('wsNoData').hidden=vis.length>0;
    vis.slice((page-1)*size,page*size).forEach(function(r,i){r.hidden=false;r.querySelector('.ws-serial').textContent=(page-1)*size+i+1;});
    $('wsInfo').textContent=vis.length?('Showing '+((page-1)*size+1)+'–'+Math.min(page*size,vis.length)+' of '+vis.length+' work stations'):'No matching work stations';
    var nav=$('wsPages');nav.innerHTML='';
    function add(label,dis,act,fn){var b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(act?'btn-primary':'btn-outline-secondary');b.textContent=label;b.disabled=dis;b.onclick=fn;nav.appendChild(b);}
    add('Previous',page===1,false,function(){page--;render()});
    for(var i=1;i<=pages;i++){if(pages>7&&Math.abs(i-page)>2&&i!==1&&i!==pages)continue;(function(n){add(String(n),false,n===page,function(){page=n;render()})})(i);}
    add('Next',page===pages,false,function(){page++;render()});
    remember();
  }
  $('wsTable').addEventListener('primis:table-sorted',function(){rows.sort(function(a,b){return a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING?-1:1});page=1;render();});
  ['wsSearch','wsStatus','wsSize'].forEach(function(id){['input','change'].forEach(function(ev){$(id).addEventListener(ev,function(){page=1;render()})})});
  render();
})();
</script>
