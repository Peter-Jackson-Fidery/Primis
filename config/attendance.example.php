<?php
/**
 * PRIMIS attendance settings: how the fingerprint devices are read.
 *
 * Copy this file to config/attendance.php on the server and fill it in:
 *   cp config/attendance.example.php config/attendance.php
 *
 * 'mode' => 'direct' : PRIMIS reads the devices itself (a server on the same network as the devices, e.g. localhost in
 *                      the office). tasks/attendance-sync.php downloads the punches every 5 minutes.
 * 'mode' => 'agent'  : the server cannot reach the devices (the live server at eGA). A PC in the office reads them and
 *                      sends the punches to PRIMIS: see agent/README.txt. The device buttons in PRIMIS are then done by
 *                      that PC within about a minute.
 *
 * 'agent_key': the shared secret between this server and the office PC (the same value in the agent's agent-config.php).
 *              At least 32 characters. Create one with:  php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
 *              Keep config/attendance.php private: it is not part of the code package, so an upload never overwrites it.
 */
return [
    'mode'      => 'direct',
    'agent_key' => '',
];
