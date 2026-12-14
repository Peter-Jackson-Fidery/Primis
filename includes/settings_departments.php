<?php
declare(strict_types=1);
/**
 * Settings > Departments: sections/units (departments table): add, edit (name, Swahili name, abbreviation),
 * activate / deactivate. System Administrator with manage_organization (departments are organization reference data).
 * The abbreviation is what reports print as the section/unit (e.g. the task-report PDF), so it is required and unique.
 * A deactivated department keeps its employees, fund requests and budgets; it is only left out of selection lists,
 * report filters and the budget-ceiling screens.
 */
const DEPT_PERM = 'manage_organization';

function settings_department_handle(PDO $pdo, string $action, array $in): string {
    if (!user_can(DEPT_PERM)) throw new RuntimeException('You do not have permission to manage departments.');
    $id = (int)($in['dept_id'] ?? 0);
    $clean = static fn(string $k): string => trim(preg_replace('/\s+/u', ' ', (string)($in[$k] ?? '')));

    if ($action === 'toggle_department') {
        $st = $pdo->prepare('SELECT name, is_active FROM departments WHERE id=?'); $st->execute([$id]); $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) throw new RuntimeException('Department not found.');
        $to = (int)$d['is_active'] === 1 ? 0 : 1;
        $pdo->prepare('UPDATE departments SET is_active=? WHERE id=?')->execute([$to, $id]);
        write_audit_log($to ? 'department.activated' : 'department.deactivated', ($to ? 'Activated' : 'Deactivated') . ' department "' . $d['name'] . '"');
        return 'settings.php?tab=departments&saved=dept_' . ($to ? 'activated' : 'deactivated');
    }

    // save_department: add or edit
    $name = $clean('name'); $sw = $clean('swahili_name'); $abbr = $clean('abbreviation');
    if ($name === '' || mb_strlen($name) > 255) throw new RuntimeException('Enter the department name (up to 255 characters).');
    if (mb_strlen($sw) > 255) throw new RuntimeException('The Swahili name can be up to 255 characters.');
    if ($abbr === '' || mb_strlen($abbr) > 30) throw new RuntimeException('Enter the abbreviation (up to 30 characters).');
    $dup = $pdo->prepare('SELECT name FROM departments WHERE name=? AND id<>?'); $dup->execute([$name, $id]);
    if ($dup->fetchColumn() !== false) throw new RuntimeException('The department "' . $name . '" already exists.');
    $dup = $pdo->prepare('SELECT name FROM departments WHERE abbreviation=? AND id<>?'); $dup->execute([$abbr, $id]);
    if (($other = $dup->fetchColumn()) !== false) throw new RuntimeException('The abbreviation "' . $abbr . '" is already used by "' . $other . '".');
    $swVal = $sw !== '' ? $sw : null;

    if ($id > 0) {
        $st = $pdo->prepare('SELECT name, swahili_name, abbreviation FROM departments WHERE id=?'); $st->execute([$id]); $old = $st->fetch(PDO::FETCH_ASSOC);
        if (!$old) throw new RuntimeException('Department not found.');
        $pdo->prepare('UPDATE departments SET name=?, swahili_name=?, abbreviation=? WHERE id=?')->execute([$name, $swVal, $abbr, $id]);
        $chg = [];
        foreach (['Name' => ['name', $name], 'Swahili name' => ['swahili_name', (string)$swVal], 'Abbreviation' => ['abbreviation', $abbr]] as $lab => [$col, $new])
            if ((string)$old[$col] !== $new) $chg[] = $lab . ': ' . ((string)$old[$col] !== '' ? $old[$col] : '-') . ' -> ' . ($new !== '' ? $new : '-');
        write_audit_log('department.updated', 'Updated department "' . $old['name'] . '": ' . ($chg ? implode('; ', $chg) : 'no changes'));
        return 'settings.php?tab=departments&saved=dept_updated';
    }
    $pdo->prepare('INSERT INTO departments (name, swahili_name, abbreviation, is_active) VALUES (?,?,?,1)')->execute([$name, $swVal, $abbr]);
    write_audit_log('department.created', 'Created department "' . $name . '" (' . $abbr . ')');
    return 'settings.php?tab=departments&saved=dept_added';
}
