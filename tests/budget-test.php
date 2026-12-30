<?php

declare(strict_types=1);

/*
 * Budget: paydays, which paycheck a bill lands on, paid ticks,
 * one-time amounts, and storage. Made-up figures only.
 *   php tests/budget-test.php
 * Uses a temporary folder only.
 */

$tmp = sys_get_temp_dir() . '/budget-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
putenv('BUDGET_DATA=' . $tmp);

require dirname(__DIR__) . '/app/budget.php';

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) $failures++;
}
function raises(callable $fn): bool {
    try { $fn(); } catch (InvalidArgumentException $e) { return true; }
    return false;
}

// Paydays
budget_set_pay('2021-01-01', '1,000');
$doc = budget_read();
$y = budget_paydays($doc, 2021);
check('2021 has 27 paydays', count($y) === 27 && $y[0] === '2021-01-01' && $y[26] === '2021-12-31');
check('2022 has 26 paydays', count(budget_paydays($doc, 2022)) === 26);
check('payday lookup', budget_payday_for($doc, '2021-01-28') === '2021-01-15' && budget_payday_for($doc, '2020-12-01') === '2021-01-01');
check('not a payday', !budget_is_payday($doc, '2021-01-08') && !budget_is_payday($doc, '2020-12-18'));
check('a payday must be a real date', raises(fn() => budget_set_pay('2021-02-30', '1000')));

// Bills
$base = ['name' => 'Rent', 'amount' => '600', 'due_day' => '1', 'every' => '1', 'from' => '2021-01', 'how' => 'manual', 'early' => '0'];
$rent = budget_save_bill('', $base);
$web = budget_save_bill('', ['name' => 'Web', 'amount' => '50', 'due_day' => '31', 'how' => 'auto'] + $base);
$water = budget_save_bill('', ['name' => 'Water', 'amount' => '90', 'due_day' => '20', 'every' => '2'] + $base);
$names = static fn(string $p): array => array_map(static fn(array $i): string => $i['bill']['name'] . ' ' . $i['due'], budget_check(budget_read(), $p, '2020-12-30')['items']);
check('due on payday stays on it', $names('2021-01-01') === ['Rent 2021-01-01']);
check('every 2 months, due month', $names('2021-01-15') === ['Water 2021-01-20']);
check('window crosses months', $names('2021-01-29') === ['Web 2021-01-31', 'Rent 2021-02-01']);
check('every 2 months, off month; 31st is month end', $names('2021-02-12') === [] && $names('2021-02-26') === ['Web 2021-02-28', 'Rent 2021-03-01']);
check('left over is pay minus bills', budget_check(budget_read(), '2021-01-29')['extra'] === 35000);
budget_save_bill($rent, ['early' => '1'] + $base);
check('one paycheck earlier', $names('2021-01-15') === ['Water 2021-01-20', 'Rent 2021-02-01']);
budget_save_bill($rent, $base);
check('bad day refused', raises(fn() => budget_save_bill('', ['due_day' => '32'] + $base)));
check('blank day refused in the app', raises(fn() => budget_save_bill('', ['due_day' => ''] + $base)));
check('bad amount refused', raises(fn() => budget_save_bill('', ['amount' => '-5'] + $base)));

// Paid ticks
$item = static fn(string $p, string $today, int $n = 0): array => budget_check(budget_read(), $p, $today)['items'][$n];
check('autopay paid on its date', !$item('2021-01-29', '2021-01-30')['paid'] && $item('2021-01-29', '2021-01-31')['paid']);
check('manual overdue only after the grace period', !$item('2021-01-01', '2021-01-11')['overdue'] && $item('2021-01-01', '2021-01-12')['overdue']);
budget_set_paid('2021-01-01', $rent . '|2021-01-01', true);
check('ticked', $item('2021-01-01', '2021-01-02')['paid'] && budget_check(budget_read(), '2021-01-01', '2021-01-02')['unpaid'] === 0);
budget_save_bill($rent, ['amount' => '700'] + $base);
check('paid amount is kept after the bill changes', $item('2021-01-01', '2021-01-02')['cents'] === 60000);
budget_set_paid('2021-01-01', $rent . '|2021-01-01', false);
check('unticked', !$item('2021-01-01', '2020-12-30')['paid']);
budget_set_paid('2021-01-29', $web . '|2021-01-31', false);
check('autopay can be marked not paid', !$item('2021-01-29', '2021-02-05')['paid']);
check('tick on wrong paycheck refused', raises(fn() => budget_set_paid('2021-01-01', $web . '|2021-01-31', true)));

// One-time amounts
budget_set_once($water, '2021-01-20', '120.50');
check('one-time amount', $item('2021-01-15', '2021-01-01')['cents'] === 12050 && $item('2021-03-12', '2021-01-01')['cents'] === 9000);
budget_set_once($water, '2021-01-20', '');
check('back to usual', $item('2021-01-15', '2021-01-01')['cents'] === 9000);
check('one-time on a wrong date refused', raises(fn() => budget_set_once($water, '2021-02-20', '1')));
budget_set_check('2021-01-15', '1200');
check('different paycheck amount', budget_check(budget_read(), '2021-01-15')['pay'] === 120000);

budget_delete_bill($web);
check('deleted with its ticks', count(budget_read()['bills']) === 2 && !array_key_exists($web . '|2021-01-31', budget_read()['paid']));
check('money format', budget_money(123400) === '$1,234' && budget_money(-9250) === '-$92.50');

// Grace period and checking balance
budget_set_pay('2021-01-01', '1000');
foreach (budget_read()['bills'] as $b) budget_delete_bill($b['id']);
$early = budget_save_bill('', ['name' => 'Early', 'due_day' => '1'] + $base);
$late = budget_save_bill('', ['name' => 'Late', 'due_day' => '13'] + $base);
$auto = budget_save_bill('', ['name' => 'Auto', 'due_day' => '13', 'how' => 'auto'] + $base);
$find = static function (string $p, string $key, string $today = '2021-01-02'): ?array {
    foreach (budget_check(budget_read(), $p, $today)['items'] as $i) if ($i['key'] === $key) return $i;
    return null;
};
$lk = $late . '|2021-01-13';
check('inside grace can wait', $find('2021-01-01', $lk)['can_move'] && $find('2021-01-01', $lk)['pay_by'] === '2021-01-23');
check('outside grace cannot', !$find('2021-01-01', $early . '|2021-01-01')['can_move']);
check('autopay has no grace', !$find('2021-01-01', $auto . '|2021-01-13')['can_move']);
budget_move($lk, '2021-01-15', '2021-01-02');
check('moved to the next paycheck', $find('2021-01-01', $lk) === null && $find('2021-01-15', $lk)['moved'] && !$find('2021-01-15', $lk)['late']);
check('not overdue within grace', !$find('2021-01-15', $lk, '2021-01-23')['overdue'] && $find('2021-01-15', $lk, '2021-01-24')['overdue']);
budget_move($lk, '2021-02-12', '2021-01-02');
check('moved further is late', $find('2021-02-12', $lk)['late'] && $find('2021-01-15', $lk) === null);
budget_move($lk, '2021-01-01', '2021-01-02');
check('moved back', !$find('2021-01-01', $lk)['moved'] && budget_read()['moved'] === []);
budget_move($rent2 = $early . '|2021-02-01', '2021-01-01', '2021-01-02');
check('moved earlier', $find('2021-01-01', $rent2)['moved'] && $find('2021-01-29', $rent2) === null);
budget_move($rent2, '2021-01-29', '2021-01-02');
check('past paycheck refused', raises(fn() => budget_move($early . '|2021-02-01', '2021-01-15', '2021-02-01')));
check('not a payday refused', raises(fn() => budget_move($lk, '2021-01-08', '2021-01-02')));
check('wrong due date refused', raises(fn() => budget_move($late . '|2021-01-14', '2021-01-15', '2021-01-02')));
check('nothing owed before the first payday', budget_owed(budget_read(), '2020-12-30') === []);
$pic = static fn(string $today): array => budget_picture(budget_read(), $today);
budget_set_balance('2,000', '2021-01-02');
$a = $pic('2021-01-02');
check('available is checking less unpaid', $a['checking'] === 200000 && $a['unpaid'] === 180000 && $a['available'] === 20000);
check('next payday projection', $a['next'] === '2021-01-15' && $a['projected'] === 20000 + 120000);
budget_set_paid('2021-01-01', $lk, true);
$b = $pic('2021-01-02');
check('marking paid moves checking and unpaid, not available', $b['checking'] === 140000 && $b['unpaid'] === 120000 && $b['available'] === 20000);
budget_set_paid('2021-01-01', $lk, false);
check('unmarking puts it back', $pic('2021-01-02')['checking'] === 200000);
check('autopay comes off on its date', $pic('2021-01-13')['checking'] === 140000 && $pic('2021-01-13')['available'] === 20000);
$c = $pic('2021-01-15');
check('a payday since is added', $c['deposits'] === ['2021-01-15' => 120000] && $c['checking'] === 260000);
budget_set_balance('-25.50', '2021-01-02');
check('overdrawn', $pic('2021-01-02')['available'] === -182550);
budget_set_paid('2021-01-01', $lk, true);
budget_set_balance('500', '2021-01-02');
check('already paid does not come off again', $pic('2021-01-02')['checking'] === 50000);
check('earlier unpaid still owed next payday', in_array($early . '|2021-01-01', array_column(budget_owed(budget_read(), '2021-01-16'), 'key'), true));
budget_set_check('2021-03-12', '1,500');
check('one paycheck changed', budget_check(budget_read(), '2021-03-12')['pay'] === 150000);
budget_set_check('2021-03-12', (string)(budget_read()['pay']['cents'] / 100));
check('typing the usual figure removes the change', !isset(budget_read()['checks']['2021-03-12']));
$occ = static fn(string $p, string $k): ?array => array_values(array_filter(budget_check(budget_read(), $p, '2021-01-02')['items'], static fn(array $i): bool => $i['key'] === $k))[0] ?? null;
$w = budget_save_bill('', ['name' => 'Gas', 'amount' => '360', 'due_day' => '5', 'every' => '1', 'from' => '2021-05', 'how' => 'manual', 'early' => '0']);
$k = $w . '|2021-05-05';
$p = budget_payday_for(budget_read(), '2021-05-05');
$form = ['name' => 'Gas', 'usual' => '360', 'due_day' => '5', 'every' => '1', 'from' => '2021-05', 'how' => 'manual', 'early' => '0', 'this_amount' => '360', 'was_amount' => '360', 'was_paid' => '0', 'to' => $p];
budget_save_occurrence($p, $k, ['this_amount' => '412.50', 'paid' => '1'] + $form, '2021-01-02');
check('popup saves one month and paid', $occ($p, $k)['cents'] === 41250 && $occ($p, $k)['paid']);
budget_save_occurrence($p, $k, ['usual' => '380', 'this_amount' => '412.5', 'was_amount' => '412.5', 'was_paid' => '1', 'paid' => '1'] + $form, '2021-01-02');
check('changing the usual keeps this month', $occ($p, $k)['cents'] === 41250 && budget_read()['once'][$k] === 41250);
$next = budget_add_days($p, 14);
budget_save_occurrence($p, $k, ['usual' => '380', 'this_amount' => '380', 'was_amount' => '412.5', 'was_paid' => '1', 'to' => $next] + $form, '2021-01-02');
check('popup resets, unticks and moves', $occ($p, $k) === null && $occ($next, $k)['cents'] === 38000 && !$occ($next, $k)['paid'] && !isset(budget_read()['once'][$k]));
$before = budget_read();
check('a bad field saves nothing', raises(fn() => budget_save_occurrence($next, $k, ['this_amount' => '1', 'usual' => 'lots', 'to' => $next] + $form, '2021-01-02')) && budget_read() === $before);
budget_delete_bill($w);
check('bad balance refused', raises(fn() => budget_set_balance('lots')));

// One-time expenses
budget_set_pay('2021-01-01', '1000');
$now = '2021-01-02';
$o = budget_save_onetime('', ['name' => 'Car repair', 'amount' => '$600', 'to' => '2021-01-15'], $now);
$find = static function (string $payday) use ($o, $now): ?array {
    foreach (budget_check(budget_read(), $payday, $now)['items'] as $i) if ($i['bill']['id'] === $o) return $i;
    return null;
};
check('one-time lands on its paycheck only', $find('2021-01-15') !== null && $find('2021-01-01') === null
    && $find('2021-01-29') === null && $find('2021-02-12') === null && $find('2021-03-12') === null);
budget_move($o . '|2021-01-15', '2021-02-12', $now);
check('moved one-time is not late', $find('2021-02-12') !== null && !$find('2021-02-12')['moved'] && !$find('2021-02-12')['late']
    && $find('2021-02-12')['pay_by'] === '2021-02-22' && $find('2021-01-15') === null);
budget_save_onetime($o, ['name' => 'Car fix', 'amount' => '650', 'to' => '2021-01-29', 'paid' => '1', 'was_paid' => '0'], $now);
$i = $find('2021-01-29');
check('one-time edited, moved and paid', $i !== null && $i['cents'] === 65000 && $i['paid'] && $i['bill']['name'] === 'Car fix');
check('one-time refuses a past paycheck', raises(fn() => budget_save_onetime('', ['name' => 'Old', 'amount' => '1', 'to' => '2021-01-01'], '2021-03-01')));
check('one-time needs a name', raises(fn() => budget_save_onetime('', ['name' => '', 'amount' => '1', 'to' => '2021-01-15'], $now)));
budget_delete_bill($o);
check('one-time deleted', $find('2021-01-29') === null && !isset(budget_read()['paid'][$o . '|2021-01-15']));

// Storage
check('stored outside the web root, private', (fileperms($tmp . '/budget.json') & 0777) === 0600);
file_put_contents($tmp . '/budget.json', '{damaged');
$broke = false;
try { budget_set_balance('1'); } catch (JsonException $e) { $broke = true; }
check('a damaged file is never overwritten', $broke && file_get_contents($tmp . '/budget.json') === '{damaged');

exec('rm -rf ' . escapeshellarg($tmp));
echo $failures ? "$failures FAILED\n" : "All passed\n";
exit($failures ? 1 : 0);
