<?php
/** Shared password UI: one field style, one eye icon, one strength meter for every password form. */

/** Password input with lock icon and the uniform show/hide eye button. $o: new (bool), confirm (bool), autocomplete, placeholder */
function pw_field(string $name, string $id, string $label, array $o = []): string {
    $ac = $o['autocomplete'] ?? (!empty($o['new']) || !empty($o['confirm']) ? 'new-password' : 'current-password');
    $attrs = (!empty($o['new']) ? ' data-pw-new' : '') . (!empty($o['confirm']) ? ' data-pw-confirm' : '');
    return '<div class="mb-3 pw-group"><label class="form-label pw-label" for="' . e($id) . '">' . e($label) . '</label>'
        . '<div class="pw-field"><span class="pw-lock" aria-hidden="true"><i class="fa fa-lock"></i></span>'
        . '<input type="password" class="pw-input" id="' . e($id) . '" name="' . e($name) . '" autocomplete="' . e($ac) . '"' . $attrs . ' required>'
        . '<button type="button" class="pw-eye" data-password-toggle="#' . e($id) . '" aria-label="Show password" title="Show password"><i class="fa fa-eye" aria-hidden="true"></i></button>'
        . '</div></div>';
}

/** Real-time strength meter + the five rules. Place directly under the "new password" field. */
function pw_meter(): string {
    $rules = ['len' => 'At least 12 characters', 'upper' => 'One uppercase letter', 'lower' => 'One lowercase letter', 'num' => 'One number', 'special' => 'One special character'];
    $h = '<div class="pw-meter" data-pw-meter hidden><div class="pw-meter-row"><span>Password strength</span><strong class="pw-level" data-pw-level></strong></div>'
       . '<div class="pw-bar" role="progressbar" aria-valuemin="0" aria-valuemax="5" aria-valuenow="0"><span data-pw-bar></span></div><ul class="pw-rules">';
    foreach ($rules as $k => $t) $h .= '<li data-rule="' . $k . '"><i class="fa fa-times-circle-o" aria-hidden="true"></i><span>' . e($t) . '</span></li>';
    return $h . '</ul></div>';
}
