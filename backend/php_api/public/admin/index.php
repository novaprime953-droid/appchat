<?php

session_start();

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Admin\AdminAuth;
use App\Admin\AdminPanel;
use App\Admin\AdminRepository;

$repo = new AdminRepository();
$auth = new AdminAuth($repo);
$panel = new AdminPanel($repo, $auth);
$panel->handle();
