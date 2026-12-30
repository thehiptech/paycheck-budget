<?php

declare(strict_types=1);

require __DIR__ . '/../app/lib.php';

app_headers();
if (app_user() !== null) app_redirect('./');

$error = '';

// Set once the password was right on an account with two-factor. Not signed in yet.
$pending = is_array($_SESSION['2fa'] ?? null) ? $_SESSION['2fa'] : null;
if ($pending !== null && (time() - (int)($pending['at'] ?? 0) > APP_CODE_STEP_SECONDS || isset($_GET['restart']))) {
    unset($_SESSION['2fa']);
    $pending = null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!app_csrf_ok()) {
        $error = 'Your session expired. Please try again.';
    } elseif (app_post('step') === 'code') {
        $account = $pending !== null ? app_account() : null;
        if ($account === null || !hash_equals(app_mark($account), (string)($pending['mark'] ?? ''))) {
            unset($_SESSION['2fa']);
            $pending = null;
            $error = 'That took too long. Please log in again.';
        } else {
            $result = app_2fa_verify(app_post('code'));
            if ($result === 'ok') {
                app_return_password_try();
                app_sign_in($account, (bool)$pending['remember']);
                app_redirect('./');
            }
            if ($result === 'locked') {
                http_response_code(429);
                $error = 'Too many wrong codes. Please wait 15 minutes.';
            } else {
                $error = 'That code was not accepted. Wait for the next code and try again.';
            }
        }
    } elseif (!app_take_password_try()) {
        http_response_code(429);
        $error = 'Too many attempts. Please wait 15 minutes.';
    } else {
        $password = app_post('password');
        $account = app_account();
        $known = $account !== null && hash_equals(strtolower($account['username']), strtolower(trim(app_post('username'))));
        // A wrong username still pays for one password check, so it takes as long as a wrong password.
        $hash = $account['password_hash'] ?? password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
        $valid = password_verify($password, $hash) && $known;

        if (!$valid) {
            $error = 'Incorrect username or password.';
        } else {
            if (password_needs_rehash($account['password_hash'], PASSWORD_DEFAULT)) {
                $new = password_hash($password, PASSWORD_DEFAULT);
                app_mutate('account', function (array &$a) use ($new): void { $a['password_hash'] = $new; });
                $account = app_account();
            }
            if (app_2fa_on($account)) {
                // The try stays counted until the code is right too.
                session_regenerate_id(true);
                $_SESSION['2fa'] = ['mark' => app_mark($account), 'remember' => isset($_POST['remember']), 'at' => time()];
                app_redirect('login.php'); // a reload must not send the password again
            }
            app_return_password_try();
            app_sign_in($account, isset($_POST['remember']));
            app_redirect('./');
        }
    }
}

$body = $error !== '' ? '<p class="alert" role="alert">' . app_h($error) . '</p>' : '';
if (app_account() === null) {
    $body = '<h1>Not set up yet</h1><p class="note">Run <code>php bin/setup.php</code> on the server to create your account.</p>';
} elseif ($pending !== null) {
    $body = '<h1>One more step</h1><p class="note">Enter the 6-digit code from your authenticator app, or a recovery code.</p>' . $body
        . '<form method="post" action="login.php">' . app_csrf_field()
        . '<input type="hidden" name="step" value="code">'
        . '<label for="code">Sign-in code</label>'
        . '<input id="code" name="code" autocomplete="one-time-code" autocapitalize="off" required maxlength="20" autofocus>'
        . '<button type="submit" class="save">Log in</button></form>'
        . '<p class="small"><a href="login.php?restart=1">Start over</a></p>';
} else {
    $checked = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remember']) ? ' checked' : '';
    $body = '<h1>Budget</h1>' . $body
        . '<form method="post" action="login.php">' . app_csrf_field()
        . '<label for="username">Username</label>'
        . '<input id="username" name="username" autocomplete="username" autocapitalize="off" spellcheck="false" required maxlength="40" autofocus>'
        . '<label for="password">Password</label>'
        . '<input id="password" name="password" type="password" autocomplete="current-password" required>'
        . '<label><input type="checkbox" name="remember" value="1"' . $checked . '> Keep me signed in for 30 days</label>'
        . '<button type="submit" class="save">Log in</button></form>';
}
app_page('Log in', $body);
