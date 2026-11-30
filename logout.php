<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

if ($u = current_user()) audit('logout', $u['username']);
$_SESSION = [];
session_destroy();
header('Location: login.php');
