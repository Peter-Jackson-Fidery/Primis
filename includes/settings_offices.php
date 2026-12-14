<?php
declare(strict_types=1);
/**
 * Settings > Office Locations: office numbers / rooms (office_locations table): add, edit, activate / deactivate.
 * System Administrator with manage_organization (organization reference data).
 * A deactivated office stays on the employees who sit there; it is only left out of the office lists for new choices.
 */
const OFFICE_PERM = 'manage_organization';

function settings_office_handle(PDO $pdo, string $action, array $in): string {
    if (!user_can(OFFICE_PERM)) throw new RuntimeException('You do not have permission to manage office locations.');
    $id = (int)($in['office_id'] ?? 0);

    if ($action === 'toggle_office') {
        $st = $pdo->prepare('SELECT office_no, is_active FROM office_locations WHERE id=?'); $st->execute([$id]); $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!$o) throw new RuntimeException('Office location not found.');
        $to = (int)$o['is_active'] === 1 ? 0 : 1;
        $pdo->prepare('UPDATE office_locations SET is_active=? WHERE id=?')->execute([$to, $id]);
        write_audit_log($to ? 'office.activated' : 'office.deactivated', ($to ? 'Activated' : 'Deactivated') . ' office "' . $o['office_no'] . '"');
        return 'settings.php?tab=offices&saved=office_' . ($to ? 'activated' : 'deactivated');
    }

    // save_office: add or edit
    $no = trim(preg_replace('/\s+/u', ' ', (string)($in['office_no'] ?? '')));
    if ($no === '' || mb_strlen($no) > 20) throw new RuntimeException('Enter the office number or name (up to 20 characters).');
    $dup = $pdo->prepare('SELECT id FROM office_locations WHERE office_no=? AND id<>?'); $dup->execute([$no, $id]);
    if ($dup->fetchColumn() !== false) throw new RuntimeException('Office "' . $no . '" already exists.');

    if ($id > 0) {
        $st = $pdo->prepare('SELECT office_no FROM office_locations WHERE id=?'); $st->execute([$id]); $was = $st->fetchColumn();
        if ($was === false) throw new RuntimeException('Office location not found.');
        $pdo->prepare('UPDATE office_locations SET office_no=? WHERE id=?')->execute([$no, $id]);
        write_audit_log('office.updated', 'Updated office "' . $was . '"' . ((string)$was !== $no ? ' to "' . $no . '"' : ': no changes'));
        return 'settings.php?tab=offices&saved=office_updated';
    }
    $pdo->prepare('INSERT INTO office_locations (office_no, is_active) VALUES (?,1)')->execute([$no]);
    write_audit_log('office.created', 'Created office "' . $no . '"');
    return 'settings.php?tab=offices&saved=office_added';
}
