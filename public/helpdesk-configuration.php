<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpdesk_config.php';
require_login();

$tab = (string)($_GET['tab'] ?? '');
if (!isset(HDC_TABS[$tab])) {   // default to the first tab the user may view
    $tab = '';
    foreach (array_keys(HDC_TABS) as $k) if (hdc_can($k, 'view')) { $tab = $k; break; }
}
if ($tab === '' || !hdc_can($tab, 'view')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$cfg = HDC_TABS[$tab];
$canAdd = hdc_can($tab, 'add'); $canEdit = hdc_can($tab, 'edit'); $canToggle = hdc_can($tab, 'deactivate');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if (!in_array($action, ['save_item', 'toggle_item'], true)) throw new RuntimeException('Unsupported action.');
        redirect(hdc_handle($pdo, $tab, $action, $_POST));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'The change could not be saved.';
        if (!($e instanceof RuntimeException)) error_log('PRIMIS helpdesk config: ' . $e->getMessage());
    }
}
$msgs = ['added' => $cfg['label'] . ' added.', 'updated' => $cfg['label'] . ' updated.', 'activated' => $cfg['label'] . ' activated.', 'deactivated' => $cfg['label'] . ' deactivated. It no longer appears when raising tickets; existing tickets are unchanged.'];
$message = $msgs[$_GET['saved'] ?? ''] ?? '';

$rows = [];
try {
    $rows = $pdo->query("SELECT id, `{$cfg['col']}` AS name, is_active, created_at FROM `{$cfg['table']}` ORDER BY is_active DESC, `{$cfg['col']}`")->fetchAll(PDO::FETCH_ASSOC);
    if ($tab === 'categories') {
        $use = $pdo->query('SELECT category_id AS k, COUNT(*) n FROM hd_tickets GROUP BY category_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    } else {
        $use = $pdo->query('SELECT preferred_contact_method AS k, COUNT(*) n FROM hd_tickets WHERE preferred_contact_method IS NOT NULL GROUP BY preferred_contact_method')->fetchAll(PDO::FETCH_KEY_PAIR);
    }
} catch (Throwable $e) { $use = []; $error = $error ?: 'The configuration data could not be loaded.'; }

$title = 'Help Desk ' . $cfg['plural'];
require __DIR__ . '/../includes/header.php';
?>
<div class="settings-tabs nav nav-pills mb-4" role="tablist">
<?php foreach (HDC_TABS as $k => $c): if (!hdc_can($k, 'view')) continue; ?>
  <a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="helpdesk-configuration.php?tab=<?= e($k) ?>"><i class="fa <?= $k === 'categories' ? 'fa-tags' : 'fa-phone' ?> me-1"></i> <?= e($c['plural']) ?></a>
<?php endforeach; ?>
</div>
<?php if ($message): ?><div class="alert alert-success"><?= e($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<div class="settings-table-frame">
  <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
    <?php if ($canAdd): ?><div class="page-actions"><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#itemModal"><i class="fa fa-plus me-1"></i> Add <?= e($cfg['label']) ?></button></div><?php endif; ?>
  </div>
  <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="itemSearch" placeholder="Search"></div><div class="col-md-4"><select class="form-select" id="itemStatus"><option value="">All statuses</option><option>Active</option><option>Inactive</option></select></div></div>
  <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="itemTable" data-unified-ready="1" data-export="Help Desk <?= e($cfg['plural']) ?>">
    <thead><tr><th>S/No</th><th><?= e($cfg['label']) ?></th><th>Tickets using it</th><th>Status</th><th>Action</th></tr></thead><tbody>
    <?php foreach ($rows as $i => $r): $act = (int)$r['is_active'] === 1; $n = (int)($use[$tab === 'categories' ? $r['id'] : $r['name']] ?? 0); ?>
    <tr data-status="<?= $act ? 'Active' : 'Inactive' ?>"><td class="item-serial"><?= $i + 1 ?></td><td><?= e($r['name']) ?></td><td><?= $n ?></td>
      <td><span class="badge <?= $act ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $act ? 'Active' : 'Inactive' ?></span></td>
      <td class="user-action-cell"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for <?= e($r['name']) ?>"><i class="fa fa-ellipsis-v"></i></button>
        <ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e(mb_strimwidth((string)$r['name'], 0, 28, '…')) ?></li>
          <?php if ($canEdit): ?><li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#itemModal" data-item='<?= e(json_encode(['id' => (int)$r['id'], 'name' => $r['name']])) ?>'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li><?php endif; ?>
          <?php if ($canToggle): ?><li><form method="post" class="m-0"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_item"><input type="hidden" name="item_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="to" value="<?= $act ? 0 : 1 ?>"><button class="dropdown-item <?= $act ? 'task-act-delete' : 'task-act-submit' ?>" type="submit"><span class="task-act-icon"><i class="fa <?= $act ? 'fa-ban' : 'fa-check-circle' ?>"></i></span><?= $act ? 'Deactivate' : 'Activate' ?></button></form></li><?php endif; ?>
          <?php if (!$canEdit && !$canToggle): ?><li><span class="dropdown-item-text small text-muted">No actions available</span></li><?php endif; ?>
        </ul></div></td></tr>
    <?php endforeach; ?>
    <tr id="itemNoData" <?= $rows ? 'hidden' : '' ?>><td colspan="5" class="primis-empty-state">No data available in table</td></tr>
    </tbody><tfoot><tr><th>S/No</th><th><?= e($cfg['label']) ?></th><th>Tickets using it</th><th>Status</th><th>Action</th></tr></tfoot></table></div>
</div>

<div class="modal fade" id="itemModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading autocomplete="off">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_item"><input type="hidden" name="item_id" id="itemId" value="0">
  <div class="modal-header"><h2 class="modal-title fs-5" id="itemTitle">Add <?= e($cfg['label']) ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><label class="form-label" for="itemName"><?= e($cfg['label']) ?> *</label><input class="form-control" id="itemName" name="name" maxlength="<?= (int)$cfg['max'] ?>" required>
    <?php if ($tab === 'contacts'): ?><div class="form-text">Renaming updates existing tickets that use this contact method.</div><?php endif; ?></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit">Save</button></div>
</form></div></div></div>
<script>
(function(){
  var $=function(i){return document.getElementById(i)},label=<?= json_encode($cfg['label']) ?>;
  $('itemModal').addEventListener('show.bs.modal',function(ev){
    var t=ev.relatedTarget,raw=t&&t.getAttribute?t.getAttribute('data-item'):null,d=null;if(raw){try{d=JSON.parse(raw)}catch(_){}}
    $('itemId').value=d?d.id:0;$('itemName').value=d?d.name:'';$('itemTitle').textContent=(d?'Edit ':'Add ')+label;
  });
  var rows=[].slice.call(document.querySelectorAll('#itemTable tbody tr[data-status]'));
  function filt(){var q=$('itemSearch').value.toLowerCase().trim(),s=$('itemStatus').value,n=0;
    rows.forEach(function(r){var ok=r.innerText.toLowerCase().indexOf(q)>-1&&(!s||r.dataset.status===s);r.hidden=!ok;if(ok){n++;r.querySelector('.item-serial').textContent=n;}});
    $('itemNoData').hidden=n>0;}
  $('itemSearch').addEventListener('input',filt);$('itemStatus').addEventListener('change',filt);
  <?php if ($error && ($_POST['action'] ?? '') === 'save_item'): ?>
  document.addEventListener('DOMContentLoaded',function(){var m=$('itemModal');m.addEventListener('shown.bs.modal',function(){$('itemName').value=<?= json_encode((string)($_POST['name'] ?? '')) ?>;$('itemId').value=<?= (int)($_POST['item_id'] ?? 0) ?>;},{once:true});bootstrap.Modal.getOrCreateInstance(m).show();});
  <?php endif; ?>
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
