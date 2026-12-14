<?php
/** Settings > Titles tab (rendered inside public/settings.php). Expects $pdo. */
$canManageTitles = user_can(TITLE_PERM);
$titleRows = [];
try {
    $titleRows = $pdo->query("SELECT t.id, t.title, t.swahili_title, t.abbreviation, t.is_active, (SELECT COUNT(*) FROM employees e WHERE e.title=t.id) AS staff
        FROM titles t ORDER BY t.is_active DESC, t.title")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { echo '<div class="alert alert-warning">Titles could not be loaded. Run database/migration_titles_swahili.sql.</div>'; }
$titleMsgs = ['title_added' => 'Title added.', 'title_updated' => 'Title updated.', 'title_activated' => 'Title activated: it is offered again when choosing an employee\'s title.',
    'title_deactivated' => 'Title deactivated: employees who hold it keep it, but it is no longer offered for new choices.'];
if (isset($titleMsgs[$_GET['saved'] ?? ''])): ?><script>document.addEventListener('DOMContentLoaded',function(){var a=document.querySelector('.alert-success');if(a)a.textContent=<?= json_encode($titleMsgs[$_GET['saved']]) ?>;});</script><?php endif;
if (!$canManageTitles): ?><div class="alert alert-warning">You do not have permission to manage titles.</div><?php return; endif;
$missingSw = count(array_filter($titleRows, static fn($r) => trim((string)$r['swahili_title']) === '')); ?>
<div class="settings-table-frame">
  <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:space-between">
    <div class="small text-muted"><?= count($titleRows) ?> titles<?= $missingSw ? ' &middot; <span class="text-warning-emphasis fw-semibold">' . $missingSw . ' without a Swahili title</span>' : ' &middot; all have a Swahili title' ?></div>
    <div class="page-actions"><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#titleModal"><i class="fa fa-plus me-1"></i> Add Title</button></div>
  </div>
  <div class="row g-2 mb-3"><div class="col-md-6"><input class="form-control" id="titleSearch" placeholder="Search title, Swahili title or abbreviation"></div>
    <div class="col-md-3"><select class="form-select" id="titleSwFilter"><option value="">All Swahili titles</option><option value="missing">Swahili title missing</option><option value="filled">Swahili title filled</option></select></div>
    <div class="col-md-3"><select class="form-select" id="titleStatus"><option value="">All statuses</option><option>Active</option><option>Inactive</option></select></div></div>
  <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="titleTable" data-unified-ready="1" data-export="Titles">
    <thead><tr><th>S/No</th><th>Title</th><th>Swahili Title</th><th>Abbreviation</th><th>Employees</th><th>Status</th><th>Action</th></tr></thead><tbody>
    <?php foreach ($titleRows as $i => $r): $act = (int)$r['is_active'] === 1; $sw = trim((string)$r['swahili_title']);
      $d = ['id' => (int)$r['id'], 'title' => $r['title'], 'swahili_title' => $sw, 'abbreviation' => $r['abbreviation'], 'staff' => (int)$r['staff']]; ?>
    <tr data-status="<?= $act ? 'Active' : 'Inactive' ?>" data-sw="<?= $sw === '' ? 'missing' : 'filled' ?>" data-id="<?= (int)$r['id'] ?>"><td class="title-serial"><?= $i + 1 ?></td><td><?= e($r['title']) ?></td>
      <td><?= $sw !== '' ? e($sw) : '<span class="text-muted fst-italic">Not set</span>' ?></td><td><?= e($r['abbreviation']) ?></td><td class="text-center"><?= (int)$r['staff'] ?></td>
      <td><span class="badge <?= $act ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $act ? 'Active' : 'Inactive' ?></span></td>
      <td class="user-action-cell"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for <?= e($r['title']) ?>"><i class="fa fa-ellipsis-v"></i></button>
        <ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e($r['abbreviation']) ?></li>
          <li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#titleModal" data-title='<?= e(json_encode($d)) ?>'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li>
          <li><button class="dropdown-item <?= $act ? 'task-act-delete' : 'task-act-submit' ?>" type="button" data-title-toggle="<?= $act ? 'deactivate' : 'activate' ?>" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['title']) ?>" data-staff="<?= (int)$r['staff'] ?>"><span class="task-act-icon"><i class="fa <?= $act ? 'fa-ban' : 'fa-check-circle' ?>"></i></span><?= $act ? 'Deactivate' : 'Activate' ?></button></li>
        </ul></div></td></tr>
    <?php endforeach; ?>
    <tr id="titleNoData" <?= $titleRows ? 'hidden' : '' ?>><td colspan="7" class="primis-empty-state">No data available in table</td></tr>
    </tbody><tfoot><tr><th>S/No</th><th>Title</th><th>Swahili Title</th><th>Abbreviation</th><th>Employees</th><th>Status</th><th>Action</th></tr></tfoot></table></div>
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2"><small class="text-muted" id="titleInfo"></small><div class="btn-group" id="titlePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="titleSize"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label></div>
</div>

<div class="modal fade" id="titleModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content"><form method="post" data-no-loading autocomplete="off">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_title"><input type="hidden" name="title_id" id="titleId" value="0">
  <div class="modal-header"><div><h2 class="modal-title fs-5" id="titleModalTitle">Add Title</h2><p class="text-muted mb-0 small" id="titleModalNote">A new title is active and can be chosen for employees straight away.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-12"><label class="form-label" for="titleEn">Title <span class="text-danger">*</span></label><input class="form-control" id="titleEn" name="title" maxlength="180" required placeholder="e.g. Regional Commissioner"></div>
    <div class="col-12"><label class="form-label" for="titleSw">Swahili title</label><input class="form-control" id="titleSw" name="swahili_title" maxlength="180" placeholder="e.g. Mkuu wa Mkoa"></div>
    <div class="col-md-5"><label class="form-label" for="titleAbbr">Abbreviation <span class="text-danger">*</span></label><input class="form-control" id="titleAbbr" name="abbreviation" maxlength="50" required placeholder="e.g. RC"><div class="form-text">Printed on official forms; must be unique.</div></div>
  </div></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit"><i class="fa fa-save me-1"></i> Save</button></div>
</form></div></div></div>

<div class="modal fade" id="titleToggleModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_title"><input type="hidden" name="title_id" id="titleTgId">
  <div class="modal-header"><h2 class="modal-title fs-5" id="titleTgTitle"></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body" id="titleTgBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="titleTgBtn"></button></div>
</form></div></div></div>
<script>
(function(){
  var $=function(i){return document.getElementById(i)}, KEY='primis.titles.view';
  $('titleModal').addEventListener('show.bs.modal',function(ev){
    var t=ev.relatedTarget,raw=t&&t.getAttribute?t.getAttribute('data-title'):null,d=null;if(raw){try{d=JSON.parse(raw)}catch(_){}}
    $('titleId').value=d?d.id:0;$('titleEn').value=d?d.title:'';$('titleSw').value=d?d.swahili_title:'';$('titleAbbr').value=d?d.abbreviation:'';
    $('titleModalTitle').textContent=d?'Edit Title':'Add Title';
    $('titleModalNote').textContent=d?(d.staff?d.staff+' employee(s) hold this title; a change shows for all of them.':'No employee holds this title yet.'):'A new title is active and can be chosen for employees straight away.';
  });
  $('titleModal').addEventListener('shown.bs.modal',function(){ ($('titleId').value!=='0'&&!$('titleSw').value?$('titleSw'):$('titleEn')).focus(); });
  document.addEventListener('click',function(ev){
    var b=ev.target.closest&&ev.target.closest('[data-title-toggle]');if(!b)return;
    var act=b.dataset.titleToggle==='activate', n=Number(b.dataset.staff)||0;
    $('titleTgId').value=b.dataset.id;
    $('titleTgTitle').textContent=(act?'Activate ':'Deactivate ')+'title';
    $('titleTgBody').textContent=act?('Activate "'+b.dataset.name+'"? It will be offered again when choosing an employee\'s title.')
      :('Deactivate "'+b.dataset.name+'"? It will no longer be offered when choosing a title.'+(n?' The '+n+' employee(s) who hold it keep it.':''));
    $('titleTgBtn').textContent=act?'Activate':'Deactivate';$('titleTgBtn').className='btn '+(act?'btn-primary':'btn-danger');
    bootstrap.Modal.getOrCreateInstance($('titleToggleModal')).show();
  });
  var rows=[].slice.call(document.querySelectorAll('#titleTable tbody tr[data-status]')), page=1;
  // keep the search, filters and page across the reload after each save (this browser only)
  try{var sv=JSON.parse(sessionStorage.getItem(KEY)||'null'); if(sv&&/[?&]saved=/.test(location.search)){$('titleSearch').value=sv.q||'';$('titleSwFilter').value=sv.sw||'';$('titleStatus').value=sv.st||'';$('titleSize').value=sv.size||'10';page=sv.page||1;}}catch(_){}
  function remember(){try{sessionStorage.setItem(KEY,JSON.stringify({q:$('titleSearch').value,sw:$('titleSwFilter').value,st:$('titleStatus').value,size:$('titleSize').value,page:page}))}catch(_){}}
  function visible(){var q=$('titleSearch').value.toLowerCase().trim(),sw=$('titleSwFilter').value,st=$('titleStatus').value;
    return rows.filter(function(r){return r.innerText.toLowerCase().indexOf(q)>-1&&(!sw||r.dataset.sw===sw)&&(!st||r.dataset.status===st);});}
  function render(){
    var vis=visible(),size=Number($('titleSize').value)||10,pages=Math.max(1,Math.ceil(vis.length/size));page=Math.min(Math.max(1,page),pages);
    rows.forEach(function(r){r.hidden=true});$('titleNoData').hidden=vis.length>0;
    vis.slice((page-1)*size,page*size).forEach(function(r,i){r.hidden=false;r.querySelector('.title-serial').textContent=(page-1)*size+i+1;});
    $('titleInfo').textContent=vis.length?('Showing '+((page-1)*size+1)+'–'+Math.min(page*size,vis.length)+' of '+vis.length+' titles'):'No matching titles';
    var nav=$('titlePages');nav.innerHTML='';
    function add(label,dis,act,fn){var b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(act?'btn-primary':'btn-outline-secondary');b.textContent=label;b.disabled=dis;b.onclick=fn;nav.appendChild(b);}
    add('Previous',page===1,false,function(){page--;render()});
    for(var i=1;i<=pages;i++){if(pages>7&&Math.abs(i-page)>2&&i!==1&&i!==pages)continue;(function(n){add(String(n),false,n===page,function(){page=n;render()})})(i);}
    add('Next',page===pages,false,function(){page++;render()});
    remember();
  }
  $('titleTable').addEventListener('primis:table-sorted',function(){rows.sort(function(a,b){return a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING?-1:1});page=1;render();});
  ['titleSearch','titleSwFilter','titleStatus','titleSize'].forEach(function(id){['input','change'].forEach(function(ev){$(id).addEventListener(ev,function(){page=1;render()})})});
  render();
})();
</script>
