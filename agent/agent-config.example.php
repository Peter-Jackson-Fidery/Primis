<?php
/**
 * Settings of the PRIMIS office attendance agent. Copy this file to agent-config.php (same folder) and fill it in.
 * Keep agent-config.php private: the key lets this PC send punches to PRIMIS.
 */
return [
    'server' => 'https://tasksmis.pwani.go.tz',   // the PRIMIS address (no trailing slash)
    'key'    => '',                               // the SAME agent_key as in config/attendance.php on the server
    'name'   => 'OFFICE-PC',                      // shown in PRIMIS (Attendance > Configuration > Devices > Office PC)
    'full_sync_minutes' => 5,                     // how often to download the punches of every device
    'overlap_days'      => 2,                     // punches of the last N days are sent again (duplicates are ignored)
    'verify_ssl'        => true,                  // keep true; false only for a test server without a valid certificate
];
