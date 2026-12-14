<?php
declare(strict_types=1);
/**
 * Settings > Financial Years: create, edit the label, activate / deactivate.
 * financial_years.is_active references activity_statuses.id (1 = Active, 2 = Inactive); a database trigger + unique guard
 * allow only ONE active year, so activating a year first deactivates the current one inside the same transaction.
 */
const FY_PERMS = ['view_financial_years', 'add_financial_years', 'edit_financial_years', 'activate_financial_years'];

function fy_status_ids(PDO $pdo): array {
    $a = (int)$pdo->query("SELECT id FROM activity_statuses WHERE status='Active' ORDER BY id LIMIT 1")->fetchColumn();
    $i = (int)$pdo->query("SELECT id FROM activity_statuses WHERE status='Inactive' ORDER BY id LIMIT 1")->fetchColumn();
    if ($a < 1 || $i < 1) throw new RuntimeException('Activity statuses (Active / Inactive) are missing from the database.');
    return [$a, $i];
}

/** Validates "YYYY/YYYY" where the second year is the first + 1. */
function fy_valid_label(string $label): bool {
    if (!preg_match('/^(\d{4})\/(\d{4})$/', $label, $m)) return false;
    return (int)$m[2] === (int)$m[1] + 1 && (int)$m[1] >= 2000 && (int)$m[1] <= 2100;
}

function settings_fy_handle(PDO $pdo, string $action, array $in): string {
    [$ACTIVE, $INACTIVE] = fy_status_ids($pdo);
    $id = (int)($in['fy_id'] ?? 0);

    if ($action === 'toggle_fy') {
        if (!user_can('activate_financial_years')) throw new RuntimeException('You do not have permission to activate or deactivate financial years.');
        $to = (string)($in['to'] ?? '');
        if ($id < 1 || !in_array($to, ['activate', 'deactivate'], true)) throw new RuntimeException('Invalid request.');
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT id, financial_year, is_active FROM financial_years WHERE id=? FOR UPDATE');
            $st->execute([$id]); $fy = $st->fetch(PDO::FETCH_ASSOC);
            if (!$fy) throw new RuntimeException('Financial year not found.');
            if ($to === 'activate') {
                if ((int)$fy['is_active'] === $ACTIVE) throw new RuntimeException($fy['financial_year'] . ' is already active.');
                $pdo->prepare('UPDATE financial_years SET is_active=? WHERE is_active=? AND id<>?')->execute([$INACTIVE, $ACTIVE, $id]);   // only one active year
                $pdo->prepare('UPDATE financial_years SET is_active=? WHERE id=?')->execute([$ACTIVE, $id]);
            } else {
                if ((int)$fy['is_active'] !== $ACTIVE) throw new RuntimeException($fy['financial_year'] . ' is already inactive.');
                $pdo->prepare('UPDATE financial_years SET is_active=? WHERE id=?')->execute([$INACTIVE, $id]);
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        write_audit_log($to === 'activate' ? 'financial_year.activated' : 'financial_year.deactivated', ($to === 'activate' ? 'Activated' : 'Deactivated') . ' financial year ' . $fy['financial_year']);
        return 'settings.php?tab=financial_years&saved=' . ($to === 'activate' ? 'fy_activated' : 'fy_deactivated');
    }

    // save_fy (add or edit label)
    if ($id > 0 ? !user_can('edit_financial_years') : !user_can('add_financial_years')) throw new RuntimeException('You do not have permission to ' . ($id > 0 ? 'edit' : 'create') . ' financial years.');
    $label = preg_replace('/\s+/', '', (string)($in['financial_year'] ?? ''));
    if (!fy_valid_label($label)) throw new RuntimeException('Enter the financial year as YYYY/YYYY with consecutive years, e.g. 2027/2028.');
    $dup = $pdo->prepare('SELECT id FROM financial_years WHERE financial_year=? AND id<>?'); $dup->execute([$label, $id]);
    if ($dup->fetchColumn()) throw new RuntimeException('Financial year ' . $label . ' already exists.');
    if ($id > 0) {
        $old = $pdo->prepare('SELECT financial_year FROM financial_years WHERE id=?'); $old->execute([$id]); $was = $old->fetchColumn();
        if ($was === false) throw new RuntimeException('Financial year not found.');
        $pdo->prepare('UPDATE financial_years SET financial_year=? WHERE id=?')->execute([$label, $id]);
        write_audit_log('financial_year.updated', 'Changed financial year ' . $was . ' to ' . $label);
        return 'settings.php?tab=financial_years&saved=fy_updated';
    }
    $pdo->prepare('INSERT INTO financial_years (financial_year, is_active) VALUES (?, ?)')->execute([$label, $INACTIVE]);   // new years start inactive; activate deliberately
    write_audit_log('financial_year.created', 'Created financial year ' . $label);
    return 'settings.php?tab=financial_years&saved=fy_added';
}
