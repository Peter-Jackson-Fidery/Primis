<?php
declare(strict_types=1);
/** Tab bar shared by the Task Management "Configurations" pages (same look as Help Desk > Configuration). */
$__tmTabs = [
    'tasksmis-cashflow-month.php' => ['Cashflow Month', 'fa-calendar'],
    'tasksmis-tasks-month.php' => ['Tasks Month', 'fa-calendar-check-o'],
    'tasksmis-cashflow.php' => ['Cashflow', 'fa-calculator'],
    'tasksmis-budget-ceiling.php' => ['Budget Ceiling', 'fa-sliders'],
    'tasksmis-budget-deadline.php' => ['Budget Deadline', 'fa-hourglass-end'],
];
$__tmCurrent = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
?>
<div class="settings-tabs nav nav-pills mb-4" role="tablist">
<?php foreach ($__tmTabs as $__href => [$__label, $__icon]): if (!nav_href_allowed($__href)) continue; ?>
  <a class="nav-link <?= $__tmCurrent === $__href ? 'active' : '' ?>" href="<?= e($__href) ?>"><i class="fa <?= e($__icon) ?> me-1"></i> <?= e($__label) ?></a>
<?php endforeach; ?>
</div>
