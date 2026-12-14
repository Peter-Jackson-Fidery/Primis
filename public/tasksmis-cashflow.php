<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();
if (!user_can('view_cashflow')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$canUpdate = user_can('update_cashflow');
// Whoever sets the cashflow (update_cashflow) or oversees every department (view_all_departmental_budgets: M&E, Internal Auditor ...)
// sees every department; a Budget Officer sees only his/her own department.
$seeAllDepts = $canUpdate || user_can('view_all_departmental_budgets');
$ownDeptStmt = $pdo->prepare('SELECT e.department FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? LIMIT 1');
$ownDeptStmt->execute([(int)current_user_id()]);
$ownDept = (int)($ownDeptStmt->fetchColumn() ?: 0);
$errors = [];

// Only the month/year currently marked Active in Cashflow Month may be edited.
$activeMonthStmt = $pdo->query("SELECT cm.`month`, cm.`year`, mo.month_name
    FROM tasksmis_monthly_cashflow cm
    JOIN activity_statuses st ON st.id = cm.is_active AND st.status = 'Active'
    JOIN months mo ON mo.`month` = cm.`month`
    ORDER BY cm.`year` DESC, cm.`month` DESC, cm.id DESC
    LIMIT 1");
$activeMonth = $activeMonthStmt->fetch() ?: null;
$activeMonthNumber = $activeMonth ? (int)$activeMonth['month'] : null;
$activeMonthYear = $activeMonth ? (int)$activeMonth['year'] : null;
$success = '';

$fyStmt = $pdo->query("SELECT fy.id, fy.financial_year FROM financial_years fy JOIN activity_statuses st ON st.id=fy.is_active WHERE st.status='Active' ORDER BY fy.id DESC LIMIT 1");
$fy = $fyStmt->fetch() ?: null;
$fyId = $fy ? (int)$fy['id'] : 0;
$fyLabel = (string)($fy['financial_year'] ?? '');
$fyStart = null;
$fyEnd = null;
if (preg_match('/^(\d{4})\/(\d{4})$/', $fyLabel, $match)) {
    $fyStart = (int)$match[1];
    $fyEnd = (int)$match[2];
} elseif (preg_match('/^(\d{4})[-\/](\d{4})$/', $fyLabel, $match)) {
    $fyStart = (int)$match[1];
    $fyEnd = (int)$match[2];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (!$canUpdate) throw new RuntimeException('You do not have permission to update cashflow.');
        if (!$fyId) throw new RuntimeException('There is no active financial year.');
        if (!$activeMonth) throw new RuntimeException('There is no active Cashflow Month.');
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $raw = trim((string)($_POST['cashflow_amount'] ?? ''));
        $raw = str_replace([',', ' '], '', $raw);
        if (!$id || $id < 1 || $raw === '' || !is_numeric($raw) || !is_finite((float)$raw) || (float)$raw < 0) {
            throw new RuntimeException('Enter a valid non-negative cashflow amount.');
        }
        $check = $pdo->prepare('SELECT id FROM tasksmis_cashflow WHERE id=? AND financial_year=? AND `month`=? AND `year`=?');
        $check->execute([$id, $fyLabel, $activeMonthNumber, $activeMonthYear]);
        if (!$check->fetchColumn()) throw new RuntimeException('Only the Cashflow record matching the active Cashflow Month (month and year) can be edited.');
        $update = $pdo->prepare('UPDATE tasksmis_cashflow SET cashflow_amount=? WHERE id=? AND financial_year=? AND `month`=? AND `year`=?');
        $update->execute([number_format((float)$raw, 0, '.', ''), $id, $fyLabel, $activeMonthNumber, $activeMonthYear]);
        write_audit_log('tasksmis_cashflow_updated', 'Updated cashflow record ID ' . $id . ' for financial year ' . $fyLabel);
        $_SESSION['cashflow_flash'] = 'Cashflow amount updated successfully.';
        redirect('tasksmis-cashflow.php');
    } catch (Throwable $e) {
        $errors[] = $e instanceof PDOException && str_contains($e->getMessage(), 'Duplicate entry')
            ? 'A cashflow record already exists for this department, month, year and financial year.'
            : $e->getMessage();
    }
}
if (isset($_SESSION['cashflow_flash'])) { $success = (string)$_SESSION['cashflow_flash']; unset($_SESSION['cashflow_flash']); }

$monthOrder = [7,8,9,10,11,12,1,2,3,4,5,6];
$monthNames = [];
foreach ($pdo->query('SELECT `month`, month_name FROM months ORDER BY `month`')->fetchAll() as $m) $monthNames[(int)$m['month']] = (string)$m['month_name'];
$byDept = [];
$records = [];
$budgetByDept = [];

// Show every department; amounts and totals are sourced from database records only.
foreach ($pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll() as $department) {
    $deptId = (int)$department['id'];
    $byDept[$deptId] = ['department' => $deptId, 'name' => (string)$department['name'], 'months' => [], 'records' => []];
}
if ($fy && $fyStart !== null && $fyEnd !== null) {
    $q = $pdo->prepare("SELECT p.id, p.department, p.cashflow_amount, p.`month`, p.`year`, p.financial_year,
                               d.name AS department_name, mo.month_name
                        FROM tasksmis_cashflow p
                        JOIN departments d ON d.id=p.department
                        JOIN months mo ON mo.`month`=p.`month`
                        JOIN financial_years active_fy ON active_fy.financial_year=p.financial_year
                        JOIN activity_statuses active_status ON active_status.id=active_fy.is_active AND active_status.status='Active'
                        WHERE p.financial_year=? AND active_fy.id=?
                          AND ((p.`month` BETWEEN 7 AND 12 AND p.`year`=?) OR (p.`month` BETWEEN 1 AND 6 AND p.`year`=?))
                        ORDER BY d.name, FIELD(p.`month`,7,8,9,10,11,12,1,2,3,4,5,6), p.id");
    $q->execute([$fyLabel, $fyId, $fyStart, $fyEnd]);
    $records = $q->fetchAll();
    foreach ($records as $record) {
        $deptId = (int)$record['department'];
        if (!isset($byDept[$deptId])) $byDept[$deptId] = ['department'=>$deptId, 'name'=>(string)$record['department_name'], 'months'=>[], 'records'=>[]];
        // The fiscal-year filter ensures one correct July-to-June period per month.
        $byDept[$deptId]['months'][(int)$record['month']] = (float)$record['cashflow_amount'];
        $byDept[$deptId]['records'][] = $record;
    }
    // The schema's budget table is `tasksmis_budgets` (not `tasksmis_budget`); scope it by the active FY.
    $q = $pdo->prepare("SELECT t.department_id, COALESCE(SUM(b.budget),0) AS total_budget
                        FROM tasksmis_budgets b
                        JOIN tasksmis_targets t ON t.id=b.target_id
                        JOIN tasksmis_objectives o ON o.id=b.objective_id
                        WHERE o.financial_year=?
                        GROUP BY t.department_id");
    $q->execute([$fyId]);
    foreach ($q->fetchAll() as $row) $budgetByDept[(int)$row['department_id']] = (float)$row['total_budget'];
}
if (!$seeAllDepts) {   // own department only (none when the account is not linked to a department)
    $byDept = array_intersect_key($byDept, [$ownDept => true]);
    $records = array_values(array_filter($records, fn($r) => (int)$r['department'] === $ownDept));
    $budgetByDept = array_intersect_key($budgetByDept, [$ownDept => true]);
}

$title = 'Cashflow';
require_once __DIR__ . '/../includes/header.php'; require __DIR__ . '/../includes/tasksmis_config_tabs.php';
?>
<section class="page-content management-frame">
  <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endforeach; ?>
  <?php if ($success): ?><div class="alert alert-success" role="status"><?=e($success)?></div><?php endif; ?>
  <?php if ($fy && ($fyStart === null || $fyEnd === null)): ?><div class="alert alert-warning">The active financial year must use the format YYYY/YYYY (for example, 2026/2027) for July–June reporting.</div><?php endif; ?>
  <div class="card border-0 shadow-sm"><div class="card-body"><div class="table-responsive">
    <table id="cashflowTable" data-empty-message="No data available in table" class="table table-hover align-middle primis-data-table">
      <thead><tr><th>S/No.</th><th>Department</th><?php foreach ($monthOrder as $month): ?><th class="text-end text-nowrap"><?=e($monthNames[$month] ?? (string)$month)?></th><?php endforeach; ?><th class="text-end text-nowrap">Total Budget</th><th class="text-end text-nowrap">Total Cashflow</th><th class="text-end text-nowrap">Difference</th><th>Action</th></tr></thead>
      <tbody>
      <?php $serial = 0; foreach ($byDept as $department): $serial++; $totalCashflow = array_sum($department['months']); $totalBudget = $budgetByDept[$department['department']] ?? 0.0; $difference = $totalBudget - $totalCashflow; ?>
        <tr>
          <td><?= $serial ?></td><td><?=e($department['name'])?></td>
          <?php foreach ($monthOrder as $month): ?><td class="text-end text-nowrap"><?=array_key_exists($month, $department['months']) ? number_format($department['months'][$month], 0, '.', ',') : '—'?></td><?php endforeach; ?>
          <td class="text-end text-nowrap"><?=number_format($totalBudget, 0, '.', ',')?></td>
          <td class="text-end text-nowrap"><?=number_format($totalCashflow, 0, '.', ',')?></td>
          <td class="text-end text-nowrap <?=abs($difference) < 0.5 ? '' : ($difference < 0 ? 'text-danger' : '')?>"><?=number_format($difference, 0, '.', ',')?></td>
          <td>
            <?php
              $activeRecord = null;
              if ($activeMonthNumber !== null && $activeMonthYear !== null) {
                  foreach ($department['records'] as $candidate) {
                      if ((int)$candidate['month'] === $activeMonthNumber && (int)$candidate['year'] === $activeMonthYear) {
                          $activeRecord = $candidate;
                          break;
                      }
                  }
              }
            ?>
            <?php if (!$canUpdate): ?><span class="text-muted small">No action allowed</span>
            <?php elseif (!$activeMonth): ?><span class="text-muted small">No active Cashflow Month</span>
            <?php elseif ($activeRecord): ?><button type="button" class="btn btn-sm btn-light" data-bs-toggle="modal" data-bs-target="#editCashflow<?= (int)$activeRecord['id']?>" aria-label="Edit cashflow amount for <?=e($department['name'])?>"><i class="fa fa-pencil" aria-hidden="true"></i> Edit</button>
            <?php else: ?><span class="text-muted small">No record matching the active Cashflow Month</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$byDept): ?><tr class="primis-empty-row"><td colspan="18" class="primis-empty-state">No data available in table</td></tr><?php endif; ?>
      </tbody>
      <tfoot><tr><th>S/No.</th><th>Department</th><?php foreach ($monthOrder as $month): ?><th class="text-end text-nowrap"><?=e($monthNames[$month] ?? (string)$month)?></th><?php endforeach; ?><th class="text-end text-nowrap">Total Budget</th><th class="text-end text-nowrap">Total Cashflow</th><th class="text-end text-nowrap">Difference</th><th>Action</th></tr></tfoot>
    </table>
  </div></div></div>
</section>

<?php if ($canUpdate && $fy && $activeMonth): foreach ($records as $record): if ((int)$record['month'] !== $activeMonthNumber || (int)$record['year'] !== $activeMonthYear) continue; ?>
<div class="modal fade" id="editCashflow<?= (int)$record['id']?>" tabindex="-1" aria-labelledby="editCashflowLabel<?= (int)$record['id']?>" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <form method="post">
      <div class="modal-header"><h2 class="modal-title fs-5" id="editCashflowLabel<?= (int)$record['id']?>">Edit Cashflow</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
          <i class="fa fa-info-circle mt-1" aria-hidden="true"></i>
          <div><strong>Important:</strong> Only the Cashflow month that is currently active in the Cashflow Month configuration can be edited. The active month and year are shown below; all other months are not editable.</div>
        </div>
        <input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="id" value="<?= (int)$record['id']?>">
        <div class="row g-3">
          <div class="col-md-6"><label class="form-label" for="cashflowDepartment<?= (int)$record['id']?>">Department</label><input id="cashflowDepartment<?= (int)$record['id']?>" class="form-control" type="text" value="<?=e($record['department_name'])?>" readonly></div>
          <div class="col-md-6"><label class="form-label" for="cashflowMonth<?= (int)$record['id']?>">Month</label><input id="cashflowMonth<?= (int)$record['id']?>" class="form-control" type="text" value="<?=e($record['month_name'])?>" readonly></div>
          <div class="col-md-6"><label class="form-label" for="cashflowYear<?= (int)$record['id']?>">Year</label><input id="cashflowYear<?= (int)$record['id']?>" class="form-control" type="text" value="<?= (int)$record['year']?>" readonly></div>
          <div class="col-md-6"><label class="form-label" for="cashflowFinancialYear<?= (int)$record['id']?>">Financial Year</label><input id="cashflowFinancialYear<?= (int)$record['id']?>" class="form-control" type="text" value="<?=e($record['financial_year'])?>" readonly></div>
          <div class="col-12"><label class="form-label" for="cashflowAmount<?= (int)$record['id']?>">Cashflow Amount</label><input id="cashflowAmount<?= (int)$record['id']?>" class="form-control cashflow-amount-input" type="text" name="cashflow_amount" inputmode="numeric" autocomplete="off" value="<?=e(number_format((float)$record['cashflow_amount'], 0, '.', ','))?>" aria-describedby="cashflowAmountHelp<?= (int)$record['id']?>" required><div class="form-text" id="cashflowAmountHelp<?= (int)$record['id']?>">Enter a whole amount. Thousands are separated with commas.</div></div>
        </div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary">Update Cashflow</button></div>
    </form>
  </div></div>
</div>
<?php endforeach; endif; ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('.cashflow-amount-input').forEach(function (input) {
    function formatThousands(value) {
      var digits = String(value).replace(/\D/g, '');
      return digits.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }
    input.addEventListener('input', function () {
      var start = input.selectionStart;
      var before = input.value;
      var digitsBefore = before.slice(0, start).replace(/\D/g, '').length;
      input.value = formatThousands(before);
      var pos = 0, seen = 0;
      while (pos < input.value.length && seen < digitsBefore) {
        if (/\d/.test(input.value.charAt(pos))) seen++;
        pos++;
      }
      input.setSelectionRange(pos, pos);
    });
    input.value = formatThousands(input.value);
  });
});
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
