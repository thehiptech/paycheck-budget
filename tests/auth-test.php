<?php

declare(strict_types=1);

/* Sign-in pieces: password rules, two-factor, try limits. Uses a temporary folder only.
 *   php tests/auth-test.php */

$tmp = sys_get_temp_dir() . '/budget-auth-test-' . bin2hex(random_bytes(4));
putenv('BUDGET_DATA=' . $tmp);

require dirname(__DIR__) . '/app/lib.php';

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) $failures++;
}

check('short password refused', app_password_problem('short', 'newuser') !== null);
check('common password refused', app_password_problem('Password123456', 'newuser') !== null);
check('phrase accepted', app_password_problem('orbit lantern mosaic fig', 'newuser') === null);
// RFC 6238 test secret "12345678901234567890" at 59 seconds (step 1).
check('TOTP matches the RFC', app_2fa_code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1) === '287082');

[$codes, $hashes] = app_2fa_new_recovery();
app_mutate('account', function (array &$a) use ($hashes): void {
    $a = ['username' => 'newuser', 'password_hash' => 'x', 'totp' => ['secret' => app_2fa_new_secret(), 'recovery' => $hashes]];
});
check('recovery code works once', app_2fa_verify($codes[0]) === 'ok' && app_2fa_verify($codes[0]) === 'bad');
for ($i = 0; $i < APP_2FA_TRY_LIMIT; $i++) app_2fa_verify('000000x');
check('wrong codes lock', app_2fa_verify($codes[1]) === 'locked');

$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
for ($i = 0; $i < APP_IP_LIMIT; $i++) app_take_password_try();
check('wrong passwords lock', !app_take_password_try());
check('data is private', (fileperms($tmp) & 0777) === 0700 && (fileperms($tmp . '/account.json') & 0777) === 0600);

$_SERVER['HTTP_HOST'] = 'localhost:8000';
check('plain HTTP from another machine is not local', !app_local());
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
check('localhost is local', app_local());
$_SERVER['HTTP_HOST'] = 'budget.example.com';
check('a local proxy for another name is not local', !app_local());

exec('rm -rf ' . escapeshellarg($tmp));
echo $failures ? "$failures FAILED\n" : "All passed\n";
exit($failures ? 1 : 0);
