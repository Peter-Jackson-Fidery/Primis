<?php
/** Settings > Financial Years tab. Expects $pdo. */
$canAddFy = user_can('add_financial_years'); $canEditFy = user_can('edit_financial_years'); $canToggleFy = user_can('activate_financial_years');
$fyRows = [];
try {
    $fyRows = $pdo->query("SELECT fy.id, fy.financial_year, fy.is_active, st.status, fy.created_at FROM financial_years fy JOIN activity_statuses st ON st.id=fy.is_active ORDER BY fy.financial_year DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { echo '<div class="alert alert-warning">Financial years could not be loaded.</div>'; }
$fyMsgs = ['fy_added'=>'Financial year created (inactive until you activate it).','fy_updated'=>'Financial year updated.','fy_activated'=>'Financial year activated. Any previously active year was deactivated.','fy_deactivated'=>'Financial year deactivated. No year is active until you activate one.'];
if (isset($fyMsgs[$_GET['saved'] ?? ''])): ?><script>document.addEventListener('DOMContentLoaded',function(){var a=document.querySelector('.alert-success');if(a)a.textContent=<?= json_encode($fyMsgs[$_GET['saved']]) ?>;});</script><?php endif;
if (!user_can('view_financial_years')): ?><div class="alert alert-warning">You do not have permission to view financial years.</div><?php return; endif; ?>
<div class="settings-table-frame">
  <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
    <?php if ($canAddFy): ?><div class="page-actions"><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#fyModal"><i class="fa fa-plus me-1"></i> Add Financial Year</button></div><?php endif; ?>
  </div>
  <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="fySearch" placeholder="Search"></div><div class="col-md-4"><select class="form-select" id="fyStatus"><option value="">All statuses</option><option>Active</option><option>Inactive</option></select></div></div>
  <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="fyTable" data-unified-ready="1" data-export="Financial years">
    <thead><tr><th>S/No</th><th>Financial Year</th><th>Status</th><th>Created</th><th>Action</th></tr></thead><tbody>
    <?php foreach ($fyRows as $i => $r): $act = $r['status'] === 'Active'; ?>
    <tr data-status="<?= e($r['status']) ?>"><td class="fy-serial"><?= $i + 1 ?></td><td><?= e($r['financial_year']) ?></td>
      <td><span class="badge <?= $act ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= e($r['status']) ?></span></td><td><?= e(date('d M Y', strtotime((string)$r['created_at']))) ?></td>
      <td class="user-action-cell"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for <?= e($r['financial_year']) ?>"><i class="fa fa-ellipsis-v"></i></button>
        <ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e($r['financial_year']) ?></li>
          <?php if ($canEditFy): ?><li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#fyModal" data-fy='<?= e(json_encode(['id'=>(int)$r['id'],'label'=>$r['financial_year']])) ?>'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li><?php endif; ?>
          <?php if ($canToggleFy): ?><li><button class="dropdown-item <?= $act ? 'task-act-delete' : 'task-act-submit' ?>" type="button" data-fy-toggle="<?= $act ? 'deactivate' : 'activate' ?>" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['financial_year']) ?>"><span class="task-act-icon"><i class="fa <?= $act ? 'fa-ban' : 'fa-check-circle' ?>"></i></span><?= $act ? 'Deactivate' : 'Activate' ?></button></li><?php endif; ?>
          <?php if (!$canEditFy && !$canToggleFy): ?><li><span class="dropdown-item-text small text-muted">No actions available</span></li><?php endif; ?>
        </ul></div></td></tr>
    <?php endforeach; ?>
    <tr id="fyNoData" <?= $fyRows ? 'hidden' : '' ?>><td colspan="5" class="primis-empty-state">No data available in table</td></tr>
    </tbody><tfoot><tr><th>S/No</th><th>Financial Year</th><th>Status</th><th>Created</th><th>Action</th></tr></tfoot></table></div>
</div>

<div class="modal fade" id="fyModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading autocomplete="off">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_fy"><input type="hidden" name="fy_id" id="fyId" value="0">
  <div class="modal-header"><div><h2 class="modal-title fs-5" id="fyTitle">Add Financial Year</h2><p class="text-muted mb-0 small">New years start inactive. Activate one from the table.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><label class="form-label" for="fyLabel">Financial year *</label><input class="form-control" id="fyLabel" name="financial_year" placeholder="2027/2028" maxlength="9" pattern="\d{4}/\d{4}" required><div class="form-text">Format YYYY/YYYY with consecutive years, e.g. 2027/2028.</div></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit">Save</button></div>
</form></div></div></div>

<div class="modal fade" id="fyToggleModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_fy"><input type="hidden" name="fy_id" id="fyTgId"><input type="hidden" name="to" id="fyTgTo">
  <div class="modal-header"><h2 class="modal-title fs-5" id="fyTgTitle"></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body" id="fyTgBody"></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="fyTgBtn"></button></div>
</form></div></div></div>
<script>
(function(){
  var $=function(i){return document.getElementById(i)};
  $('fyModal').addEventListener('show.bs.modal',function(ev){
    var t=ev.relatedTarget,raw=t&&t.getAttribute?t.getAttribute('data-fy'):null,d=null;if(raw){try{d=JSON.parse(raw)}catch(_){}}
    $('fyId').value=d?d.id:0;$('fyLabel').value=d?d.label:'';$('fyTitle').textContent=d?'Edit Financial Year':'Add Financial Year';
  });
  document.addEventListener('click',function(ev){
    var b=ev.target.closest&&ev.target.closest('[data-fy-toggle]');if(!b)return;
    var act=b.dataset.fyToggle==='activate';
    $('fyTgId').value=b.dataset.id;$('fyTgTo').value=b.dataset.fyToggle;
    $('fyTgTitle').textContent=(act?'Activate ':'Deactivate ')+b.dataset.name;
    $('fyTgBody').textContent=act?('Activate '+b.dataset.name+'? The currently active financial year will be deactivated and TasksMIS will work against '+b.dataset.name+'.'):('Deactivate '+b.dataset.name+'? No financial year will be active until you activate one, and TasksMIS pages that need the active year will have nothing to work on.');
    $('fyTgBtn').textContent=act?'Activate':'Deactivate';$('fyTgBtn').className='btn '+(act?'btn-primary':'btn-danger');
    bootstrap.Modal.getOrCreateInstance($('fyToggleModal')).show();
  });
  var rows=[].slice.call(document.querySelectorAll('#fyTable tbody tr[data-status]'));
  function filt(){var q=$('fySearch').value.toLowerCase().trim(),s=$('fyStatus').value,n=0;
    rows.forEach(function(r){var ok=r.innerText.toLowerCase().indexOf(q)>-1&&(!s||r.dataset.status===s);r.hidden=!ok;if(ok){n++;r.querySelector('.fy-serial').textContent=n;}});
    $('fyNoData').hidden=n>0;}
  $('fySearch').addEventListener('input',filt);$('fyStatus').addEventListener('change',filt);
})();
</script>
