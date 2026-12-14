<?php
require_once __DIR__ . '/../includes/auth.php'; require_login();
$id=(int)($_GET['id']??0);
if($id>0) redirect('tickets.php');
redirect('tickets.php');
