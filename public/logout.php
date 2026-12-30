<?php

declare(strict_types=1);

require __DIR__ . '/../app/lib.php';

app_headers();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && app_user() !== null && app_csrf_ok()) app_logout();
app_redirect('login.php');
