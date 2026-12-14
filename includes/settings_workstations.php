<?php
declare(strict_types=1);
/**
 * Settings > Work Stations: where employees work (work_stations table): add, edit (name, Swahili name, station on forms),
 * activate / deactivate. System Administrator with manage_organization (organization reference data).
 * The work station also limits Staff Permissions approvals to the approver's own station.
 * Saving an employee requires an ACTIVE work station, so a station that still has active employees cannot be deactivated
 * (move them first), and station 1, where a new employee starts, is never deactivated.
 */
const WS_PERM = 'manage_organization';
const WS_DEFAULT_ID = 1;   // Regional Commissioners Office - Pwani: the default for a new employee (Settings > Employees > Add)

function settings_workstation_handle(PDO $pdo, string $action, array $in): string {
    if (!user_can(WS_PERM)) throw new RuntimeException('You do not have permission to manage work stations.');
    $id = (int)($in['ws_id'] ?? 0);
    $clean = static fn(string $k): string => trim(preg_replace('/\s+/u', ' ', (string)($in[$k] ?? '')));

    if ($action === 'toggle_workstation') {
        $st = $pdo->prepare('SELECT name, is_active FROM work_stations WHERE id=?'); $st->execute([$id]); $w = $st->fetch(PDO::FETCH_ASSOC);
        if (!$w) throw new RuntimeException('Work station not found.');
        $to = (int)$w['is_active'] === 1 ? 0 : 1;
        if ($to === 0) {
            if ($id === WS_DEFAULT_ID) throw new RuntimeException('"' . $w['name'] . '" is where new employees start, so it cannot be deactivated.');
            $n = $pdo->prepare('SELECT COUNT(*) FROM employees WHERE work_station=? AND is_active=1'); $n->execute([$id]); $n = (int)$n->fetchColumn();
            if ($n > 0) throw new RuntimeException('"' . $w['name'] . '" still has ' . $n . ' active employee(s). Move them to another work station in Employees first.');
        }
        $pdo->prepare('UPDATE work_stations SET is_active=? WHERE id=?')->execute([$to, $id]);
        write_audit_log($to ? 'work_station.activated' : 'work_station.deactivated', ($to ? 'Activated' : 'Deactivated') . ' work station "' . $w['name'] . '"');
        return 'settings.php?tab=workstations&saved=ws_' . ($to ? 'activated' : 'deactivated');
    }

    // save_workstation: add or edit
    $name = $clean('name'); $sw = $clean('swahili_name'); $stn = $clean('station_name');
    if ($name === '' || mb_strlen($name) > 150) throw new RuntimeException('Enter the work station name (up to 150 characters).');
    if (mb_strlen($sw) > 150) throw new RuntimeException('The Swahili name can be up to 150 characters.');
    if (mb_strlen($stn) > 60) throw new RuntimeException('The station on forms can be up to 60 characters.');
    $dup = $pdo->prepare('SELECT id FROM work_stations WHERE name=? AND id<>?'); $dup->execute([$name, $id]);
    if ($dup->fetchColumn() !== false) throw new RuntimeException('The work station "' . $name . '" already exists.');
    $swVal = $sw !== '' ? $sw : null; $stnVal = $stn !== '' ? $stn : null;

    if ($id > 0) {
        $st = $pdo->prepare('SELECT name, swahili_name, station_name FROM work_stations WHERE id=?'); $st->execute([$id]); $old = $st->fetch(PDO::FETCH_ASSOC);
        if (!$old) throw new RuntimeException('Work station not found.');
        $pdo->prepare('UPDATE work_stations SET name=?, swahili_name=?, station_name=? WHERE id=?')->execute([$name, $swVal, $stnVal, $id]);
        $chg = [];
        foreach (['Name' => ['name', $name], 'Swahili name' => ['swahili_name', (string)$swVal], 'Station on forms' => ['station_name', (string)$stnVal]] as $lab => [$col, $new])
            if ((string)$old[$col] !== $new) $chg[] = $lab . ': ' . ((string)$old[$col] !== '' ? $old[$col] : '-') . ' -> ' . ($new !== '' ? $new : '-');
        write_audit_log('work_station.updated', 'Updated work station "' . $old['name'] . '": ' . ($chg ? implode('; ', $chg) : 'no changes'));
        return 'settings.php?tab=workstations&saved=ws_updated';
    }
    $pdo->prepare('INSERT INTO work_stations (name, swahili_name, station_name, is_active) VALUES (?,?,?,1)')->execute([$name, $swVal, $stnVal]);
    write_audit_log('work_station.created', 'Created work station "' . $name . '"');
    return 'settings.php?tab=workstations&saved=ws_added';
}
