<?php
declare(strict_types=1);
/** Help Desk configuration: ticket categories and preferred contact methods (add / edit / activate-deactivate). */

const HDC_TABS = [
    'categories' => ['table' => 'hd_ticket_categories', 'col' => 'name', 'label' => 'Category', 'plural' => 'Categories', 'perm' => 'hd_categories', 'max' => 150],
    'contacts'   => ['table' => 'hd_preferred_contact_methods', 'col' => 'preferred_contact', 'label' => 'Preferred contact', 'plural' => 'Preferred Contacts', 'perm' => 'hd_contacts', 'max' => 50],
];

function hdc_can(string $tab, string $action): bool { return user_can($action . '_' . HDC_TABS[$tab]['perm']); }

/** Handles save_item / toggle_item. Returns redirect URL; throws RuntimeException with a user-facing message. */
function hdc_handle(PDO $pdo, string $tab, string $action, array $in): string
{
    $c = HDC_TABS[$tab]; $T = $c['table']; $COL = $c['col'];
    $id = (int)($in['item_id'] ?? 0);

    if ($action === 'toggle_item') {
        if (!hdc_can($tab, 'deactivate')) throw new RuntimeException('You do not have permission to activate or deactivate ' . strtolower($c['plural']) . '.');
        $to = (int)($in['to'] ?? -1);
        if ($id < 1 || !in_array($to, [0, 1], true)) throw new RuntimeException('Invalid request.');
        $st = $pdo->prepare("SELECT `$COL` FROM `$T` WHERE id=?"); $st->execute([$id]); $name = $st->fetchColumn();
        if ($name === false) throw new RuntimeException('Record not found.');
        $pdo->prepare("UPDATE `$T` SET is_active=? WHERE id=?")->execute([$to, $id]);
        write_audit_log('helpdesk_config.' . ($to ? 'activated' : 'deactivated'), ($to ? 'Activated ' : 'Deactivated ') . strtolower($c['label']) . ' "' . $name . '"');
        return 'helpdesk-configuration.php?tab=' . $tab . '&saved=' . ($to ? 'activated' : 'deactivated');
    }

    if ($id > 0 ? !hdc_can($tab, 'edit') : !hdc_can($tab, 'add')) throw new RuntimeException('You do not have permission to ' . ($id > 0 ? 'edit' : 'add') . ' ' . strtolower($c['plural']) . '.');
    $name = trim(preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')) ?? '');
    if ($name === '' || mb_strlen($name) > $c['max']) throw new RuntimeException($c['label'] . ' is required (maximum ' . $c['max'] . ' characters).');
    if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} &\/(),.\'+\-]*$/u', $name)) throw new RuntimeException($c['label'] . ' contains characters that are not allowed.');
    $dup = $pdo->prepare("SELECT id FROM `$T` WHERE `$COL`=? AND id<>?"); $dup->execute([$name, $id]);
    if ($dup->fetchColumn()) throw new RuntimeException('"' . $name . '" already exists.');

    if ($id > 0) {
        $pdo->beginTransaction();
        try {
            $o = $pdo->prepare("SELECT `$COL` FROM `$T` WHERE id=? FOR UPDATE"); $o->execute([$id]); $old = $o->fetchColumn();
            if ($old === false) throw new RuntimeException('Record not found.');
            $pdo->prepare("UPDATE `$T` SET `$COL`=? WHERE id=?")->execute([$name, $id]);
            // tickets store the contact method as text: keep existing tickets in step with a rename
            if ($tab === 'contacts' && $old !== $name) $pdo->prepare('UPDATE hd_tickets SET preferred_contact_method=? WHERE preferred_contact_method=?')->execute([$name, $old]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        write_audit_log('helpdesk_config.updated', 'Changed ' . strtolower($c['label']) . ' "' . $old . '" to "' . $name . '"');
        return 'helpdesk-configuration.php?tab=' . $tab . '&saved=updated';
    }
    $pdo->prepare("INSERT INTO `$T` (`$COL`, is_active) VALUES (?, 1)")->execute([$name]);
    write_audit_log('helpdesk_config.created', 'Added ' . strtolower($c['label']) . ' "' . $name . '"');
    return 'helpdesk-configuration.php?tab=' . $tab . '&saved=added';
}
