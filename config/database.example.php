<?php
declare(strict_types=1);
/*
 * PRIMIS database connection - EXAMPLE.
 * On each server: copy this file to config/database.php and put that server's database user and password in it
 * (or set the environment variables below). config/database.php is never in the deploy package.
 * Use a dedicated MySQL user with rights on the primis database only - not root.
 */

require_once __DIR__ . '/config.php';

$dbHost = getenv('HELPDESK_DB_HOST') ?: '127.0.0.1';
$dbName = getenv('PRIMIS_DB_NAME') ?: (getenv('HELPDESK_DB_NAME') ?: 'primis');
$dbUser = getenv('HELPDESK_DB_USER') ?: 'primis_user';
$dbPass = getenv('HELPDESK_DB_PASS') ?: 'CHANGE-ME';

$dsn = "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '" . date('P') . "'",   // DB clock = application clock
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    exit('Database connection failed. Check config/database.php.');
}
