<?php
declare(strict_types=1);
/**
 * Settings > Titles: job titles / positions (titles table): add, edit (English title, Swahili title, abbreviation),
 * activate / deactivate. System Administrator with manage_organization (titles are organization reference data).
 * A deactivated title stays on the employees who already hold it; it is only left out of the title lists for new choices.
 */
const TITLE_PERM = 'manage_organization';

function settings_title_handle(PDO $pdo, string $action, array $in): string {
    if (!user_can(TITLE_PERM)) throw new RuntimeException('You do not have permission to manage titles.');
    $id = (int)($in['title_id'] ?? 0);
    $clean = static fn(string $k): string => trim(preg_replace('/\s+/u', ' ', (string)($in[$k] ?? '')));

    if ($action === 'toggle_title') {
        $st = $pdo->prepare('SELECT title, is_active FROM titles WHERE id=?'); $st->execute([$id]); $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) throw new RuntimeException('Title not found.');
        $to = (int)$t['is_active'] === 1 ? 0 : 1;
        $pdo->prepare('UPDATE titles SET is_active=? WHERE id=?')->execute([$to, $id]);
        write_audit_log($to ? 'title.activated' : 'title.deactivated', ($to ? 'Activated' : 'Deactivated') . ' title "' . $t['title'] . '"');
        return 'settings.php?tab=titles&saved=' . ($to ? 'title_activated' : 'title_deactivated');
    }

    // save_title: add or edit
    $title = $clean('title'); $sw = $clean('swahili_title'); $abbr = $clean('abbreviation');
    if ($title === '' || mb_strlen($title) > 180) throw new RuntimeException('Enter the title (up to 180 characters).');
    if (mb_strlen($sw) > 180) throw new RuntimeException('The Swahili title can be up to 180 characters.');
    if ($abbr === '' || mb_strlen($abbr) > 50) throw new RuntimeException('Enter the abbreviation (up to 50 characters).');
    $dup = $pdo->prepare('SELECT title FROM titles WHERE title=? AND id<>?'); $dup->execute([$title, $id]);
    if ($dup->fetchColumn() !== false) throw new RuntimeException('The title "' . $title . '" already exists.');
    $dup = $pdo->prepare('SELECT title FROM titles WHERE abbreviation=? AND id<>?'); $dup->execute([$abbr, $id]);
    if (($other = $dup->fetchColumn()) !== false) throw new RuntimeException('The abbreviation "' . $abbr . '" is already used by "' . $other . '".');
    $swVal = $sw !== '' ? $sw : null;

    if ($id > 0) {
        $st = $pdo->prepare('SELECT title, swahili_title, abbreviation FROM titles WHERE id=?'); $st->execute([$id]); $old = $st->fetch(PDO::FETCH_ASSOC);
        if (!$old) throw new RuntimeException('Title not found.');
        $pdo->prepare('UPDATE titles SET title=?, swahili_title=?, abbreviation=? WHERE id=?')->execute([$title, $swVal, $abbr, $id]);
        $chg = [];
        foreach (['Title' => ['title', $title], 'Swahili title' => ['swahili_title', (string)$swVal], 'Abbreviation' => ['abbreviation', $abbr]] as $lab => [$col, $new])
            if ((string)$old[$col] !== $new) $chg[] = $lab . ': ' . ((string)$old[$col] !== '' ? $old[$col] : '-') . ' -> ' . ($new !== '' ? $new : '-');
        write_audit_log('title.updated', 'Updated title "' . $old['title'] . '": ' . ($chg ? implode('; ', $chg) : 'no changes'));
        return 'settings.php?tab=titles&saved=title_updated';
    }
    $pdo->prepare('INSERT INTO titles (title, swahili_title, abbreviation, is_active) VALUES (?,?,?,1)')->execute([$title, $swVal, $abbr]);
    write_audit_log('title.created', 'Created title "' . $title . '" (' . $abbr . ')');
    return 'settings.php?tab=titles&saved=title_added';
}
