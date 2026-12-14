<?php
declare(strict_types=1);

const APP_NAME = 'PRIMIS';
const APP_URL = ''; // e.g. /helpdesk when installed in a subfolder
const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

date_default_timezone_set('Africa/Dar_es_Salaam');

ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
