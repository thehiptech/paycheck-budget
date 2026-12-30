<?php

declare(strict_types=1);

/*
 * First-time setup, and the way to change the password later. Command line only:
 *   php bin/setup.php
 * Run it as the same system user that runs PHP for the web server.
 */

if (PHP_SAPI !== 'cli') exit(1);
if (PHP_VERSION_ID < 80300) {
    fwrite(STDERR, 'PHP 8.3 or newer is needed. This is PHP ' . PHP_VERSION . ".\n");
    exit(1);
}

require __DIR__ . '/../app/budget.php';

function ask(string $question, string $default = ''): string
{
    fwrite(STDOUT, $question . ($default !== '' ? " [$default]" : '') . ': ');
    $line = fgets(STDIN);
    if ($line === false) exit("\nStopped.\n");
    $line = trim($line);
    return $line === '' ? $default : $line;
}

/** Like ask(), without showing what is typed (where the terminal allows it). */
function ask_hidden(string $question): string
{
    $tty = DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec') && stream_isatty(STDIN);
    if ($tty) shell_exec('stty -echo');
    try {
        $answer = ask($question);
    } finally {
        if ($tty) { shell_exec('stty echo'); fwrite(STDOUT, "\n"); }
    }
    return $answer;
}

umask(077);
app_prepare_data();
echo 'Data folder: ' . app_data_dir() . "\n\n";

/* Settings */
$config = app_config();
do {
    $zone = ask('Your time zone (for example America/New_York or Europe/London)', $config['timezone']);
    $ok = in_array($zone, DateTimeZone::listIdentifiers(), true);
    if (!$ok) echo "That is not a time zone name PHP knows.\n";
} while (!$ok);
app_mutate('config', function (array &$c) use ($zone, $config): void {
    $c = ['timezone' => $zone] + $c + $config;
});

/* Account */
$account = app_account();
if ($account === null || strtolower(ask('Replace the sign-in (username, password, two-factor)? y/N', 'n')) === 'y') {
    do { $username = ask('Username'); } while ($username === '' || strlen($username) > 40);
    while (true) {
        $password = ask_hidden('Password (12 characters or more)');
        $problem = app_password_problem($password, $username);
        if ($problem !== null) { echo $problem . "\n"; continue; }
        if (ask_hidden('The same password again') === $password) break;
        echo "Those did not match.\n";
    }
    $new = ['username' => $username, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)];

    if (strtolower(ask('Turn on two-factor sign-in with an authenticator app? (recommended) Y/n', 'y')) === 'y') {
        $secret = app_2fa_new_secret();
        echo "\nAdd this key to your authenticator app (time-based, 6 digits):\n  $secret\n\n";
        while (true) {
            $step = app_2fa_match($secret, app_2fa_clean(ask('Type the 6-digit code it shows')));
            if ($step !== null) break;
            echo "That code did not match. Check the key and the clock on both devices.\n";
        }
        [$codes, $hashes] = app_2fa_new_recovery();
        $new['totp'] = ['secret' => $secret, 'last_step' => $step, 'recovery' => $hashes];
        echo "\nRecovery codes, each works once. Save them now; they are not shown again:\n  " . implode("\n  ", $codes) . "\n\n";
    }
    app_mutate('account', function (array &$a) use ($new): void { $a = $new; });
    app_mutate('attempts', function (array &$a): void { $a = []; });
    echo "Sign-in saved.\n";
}

/* Paycheck */
if (budget_read()['pay']['first'] === '') {
    while (true) {
        try {
            budget_set_pay(ask('Your most recent or next payday (YYYY-MM-DD)'), ask('Usual take-home amount of one paycheck'));
            break;
        } catch (InvalidArgumentException $e) {
            echo $e->getMessage() . "\n";
        }
    }
}
echo "\nSetup is done.\n";
