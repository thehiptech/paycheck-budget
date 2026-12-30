<?php

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

/*
 * A paycheck planner: which bills come out of which paycheck, and what is left.
 *
 * One document, budget.json in the data folder (outside the web root). Money is held in cents.
 *   { pay:   {first: Y-m-d of the first tracked payday, cents: usual paycheck},
 *     bills: [ {id, name, cents, due_day 1-31, every 1|2|3 (0: one-time), from Y-m (first month due),
 *               auto bool, early bool} ],
 *     paid:  {"billId|due date": {cents}  or  false (an autopay bill marked not paid)},
 *     once:  {"billId|due date": cents},       amount for that one time
 *     checks:{payday: cents},                  a paycheck that differs from usual
 *     moved: {"billId|due date": payday},      a bill put on another paycheck
 *     balance: {cents, at, day, done} or null }  what was typed as in checking, when, and the
 *                                              bills already paid at that moment (key => true)
 *
 * Paydays are every other week, counted from the first one.
 * A bill goes on the last payday on or before its due date ('early': one payday before that).
 * A manual bill has a grace period and is overdue only afterwards. Any bill may be moved to
 * any coming paycheck; one that falls after its pay-by date is marked late.
 * A one-time expense is dated on the payday it was entered for and is never late for being moved.
 */

const BUDGET_MAX_BILLS = 100;
const BUDGET_MAX_ONETIME = 500;
const BUDGET_MAX_CENTS = 100000000;
const BUDGET_LAST_YEAR = 2060;
const BUDGET_LOOK_BACK = 3;   // paychecks still watched for unpaid bills

/* ---------------------------------------------------------------- dates, money */

function budget_date(string $ymd): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('UTC'));
    return $d !== false && $d->format('Y-m-d') === $ymd ? $d : null;
}

function budget_today(): string
{
    return (new DateTimeImmutable('now', app_timezone()))->format('Y-m-d');
}

function budget_add_days(string $ymd, int $days): string
{
    return budget_date($ymd)->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

/** Is $ymd a tracked payday? */
function budget_is_payday(array $doc, string $ymd): bool
{
    $d = budget_date($ymd);
    if ($d === null || $ymd < $doc['pay']['first'] || (int)substr($ymd, 0, 4) > BUDGET_LAST_YEAR) return false;
    return (int)budget_date($doc['pay']['first'])->diff($d)->days % 14 === 0;
}

/** The last tracked payday on or before $ymd (the first one if $ymd is earlier). */
function budget_payday_for(array $doc, string $ymd): string
{
    $first = $doc['pay']['first'];
    if ($ymd <= $first) return $first;
    $days = (int)budget_date($first)->diff(budget_date($ymd))->days;
    return budget_add_days($first, intdiv($days, 14) * 14);
}

/** Every tracked payday in a calendar year. */
function budget_paydays(array $doc, int $year): array
{
    $out = [];
    $day = budget_payday_for($doc, sprintf('%04d-01-01', $year));
    while ((int)substr($day, 0, 4) <= $year) {
        if ((int)substr($day, 0, 4) === $year) $out[] = $day;
        $day = budget_add_days($day, 14);
    }
    return $out;
}

function budget_money(int $cents): string
{
    $s = number_format(abs($cents) / 100, 2);
    if (str_ends_with($s, '.00')) $s = substr($s, 0, -3);
    return ($cents < 0 ? '-$' : '$') . $s;
}

/** "$1,234" or "92.50" to cents. */
function budget_cents(string $typed): int
{
    $s = str_replace(['$', ',', ' '], '', trim($typed));
    if (!preg_match('/^(\d{1,7})(\.\d{1,2})?$/D', $s)) {
        throw new InvalidArgumentException('Enter an amount such as 125 or 92.50.');
    }
    $cents = (int)round((float)$s * 100);
    if ($cents > BUDGET_MAX_CENTS) throw new InvalidArgumentException('That amount is too large.');
    return $cents;
}

/* ---------------------------------------------------------------- the schedule */

/** The date a bill is due in month $ym, or null if it is not due that month. */
function budget_due_in(array $bill, string $ym): ?string
{
    if ($bill['due_day'] === null || $ym < $bill['from']) return null;
    $months = ((int)substr($ym, 0, 4) - (int)substr($bill['from'], 0, 4)) * 12
        + (int)substr($ym, 5, 2) - (int)substr($bill['from'], 5, 2);
    if ($bill['every'] === 0 ? $months !== 0 : $months % $bill['every'] !== 0) return null;
    $last = (int)budget_date($ym . '-01')->format('t');   // the 31st means month end
    return sprintf('%s-%02d', $ym, min($bill['due_day'], $last));
}

/** The bills that fall on a paycheck by their due dates, before any are moved: [bill, due]. */
function budget_native(array $doc, string $payday): array
{
    $out = [];
    foreach ($doc['bills'] as $bill) {
        $start = budget_add_days($payday, $bill['early'] ? 14 : 0);
        $end = budget_add_days($start, 13);
        foreach (array_unique([substr($start, 0, 7), substr($end, 0, 7)]) as $ym) {
            $due = budget_due_in($bill, $ym);
            if ($due !== null && $due >= $start && $due <= $end) $out[] = [$bill, $due];
        }
    }
    return $out;
}

/** The paycheck a bill's due date puts it on, or null if that is before tracking starts. */
function budget_home(array $doc, array $bill, string $due): ?string
{
    $home = budget_payday_for($doc, $due);
    if ($bill['early']) $home = budget_add_days($home, -14);
    return budget_is_payday($doc, $home) && budget_native_has($doc, $home, $bill['id'], $due) ? $home : null;
}

function budget_native_has(array $doc, string $payday, string $id, string $due): bool
{
    foreach (budget_native($doc, $payday) as [$bill, $d]) {
        if ($bill['id'] === $id && $d === $due) return true;
    }
    return false;
}

/** Bills moved off their own paycheck: key => [bill, due, home, to]. Moves that no longer fit are ignored. */
function budget_moves(array $doc): array
{
    $bills = array_column($doc['bills'], null, 'id');
    $out = [];
    foreach ($doc['moved'] as $key => $to) {
        [$id, $due] = explode('|', (string)$key, 2) + [1 => ''];
        $bill = $bills[$id] ?? null;
        if ($bill === null || budget_date($due) === null || budget_due_in($bill, substr($due, 0, 7)) !== $due) continue;
        $home = budget_home($doc, $bill, $due);
        if ($home === null) continue;
        if (is_string($to) && $to !== $home && budget_is_payday($doc, $to)) $out[(string)$key] = [$bill, $due, $home, $to];
    }
    return $out;
}

/**
 * The bills one paycheck covers, with totals.
 * items: [key, bill, due, cents, paid, auto_paid, overdue, pay_by, home, moved, late, can_move],
 * soonest due first. can_move: may wait one paycheck inside its grace period.
 */
function budget_check(array $doc, string $payday, ?string $today = null): array
{
    $today ??= budget_today();
    $moves = budget_moves($doc);
    $found = [];
    foreach (budget_native($doc, $payday) as [$bill, $due]) {
        $key = $bill['id'] . '|' . $due;
        if (!isset($moves[$key])) $found[] = [$key, $bill, $due, $payday];
    }
    foreach ($moves as $key => [$bill, $due, $home, $to]) {
        if ($to === $payday) $found[] = [(string)$key, $bill, $due, $home];
    }
    $items = [];
    foreach ($found as [$key, $bill, $due, $home]) {
        $record = $doc['paid'][$key] ?? null;
        $autoPaid = $record === null && $bill['auto'] && $due <= $today;
        $paid = is_array($record) || $autoPaid;
        // A one-time expense belongs to whichever paycheck it is on now.
        $once = $bill['every'] === 0;
        $payBy = $bill['auto'] ? $due : budget_add_days($once ? $payday : $due, app_grace_days());
        $moved = !$once && $home !== $payday;
        $items[] = [
            'key' => $key,
            'bill' => $bill,
            'due' => $due,
            'cents' => is_array($record) ? (int)$record['cents'] : (int)($doc['once'][$key] ?? $bill['cents']),
            'paid' => $paid,
            'auto_paid' => $autoPaid,
            'overdue' => !$paid && $payBy < $today,
            'pay_by' => $payBy,
            'home' => $home,
            'moved' => $moved,
            'late' => !$paid && $moved && $payday > $payBy,
            'can_move' => !$paid && !$moved && !$bill['auto'] && budget_add_days($payday, 14) <= $payBy,
        ];
    }
    usort($items, static fn(array $a, array $b): int => [$a['due'], $a['bill']['name']] <=> [$b['due'], $b['bill']['name']]);
    $pay = (int)($doc['checks'][$payday] ?? $doc['pay']['cents']);
    $total = array_sum(array_column($items, 'cents'));
    $unpaid = 0;
    foreach ($items as $i) if (!$i['paid']) $unpaid += $i['cents'];
    return ['payday' => $payday, 'pay' => $pay, 'items' => $items, 'total' => $total, 'unpaid' => $unpaid,
        'extra' => $pay - $total];
}

/** Unpaid bills on paychecks that have already arrived (the latest few): items, each with its payday. */
function budget_owed(array $doc, ?string $today = null): array
{
    $today ??= budget_today();
    $out = [];
    $payday = budget_payday_for($doc, $today);
    for ($n = 0; $n < BUDGET_LOOK_BACK && $payday <= $today && budget_is_payday($doc, $payday); $n++) {
        foreach (budget_check($doc, $payday, $today)['items'] as $item) {
            if (!$item['paid']) $out[] = ['payday' => $payday] + $item;
        }
        $payday = budget_add_days($payday, -14);
    }
    return $out;
}

/* ---------------------------------------------------------------------- store */

function budget_normalise(array $doc): array
{
    $doc += ['pay' => [], 'bills' => [], 'paid' => [], 'once' => [], 'checks' => [], 'moved' => [], 'balance' => null];
    $doc['pay'] += ['first' => '', 'cents' => 0];
    return $doc;
}

function budget_read(): array
{
    return budget_normalise(app_read('budget'));
}

/** Read, change and write under one lock. If $change throws, nothing is written. */
function budget_mutate(callable $change): mixed
{
    return app_mutate('budget', function (array &$doc) use ($change): mixed {
        $doc = budget_normalise($doc);
        return $change($doc);
    });
}

function budget_index(array $bills, string $id): int
{
    foreach ($bills as $i => $b) if ($b['id'] === $id) return $i;
    throw new InvalidArgumentException('That bill no longer exists.');
}

/** Checks the fields of one bill and returns the clean record (without its id). */
function budget_clean_bill(array $in): array
{
    $str = static fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    $name = trim((string)preg_replace('/\s+/', ' ', $str('name')));
    $length = preg_match_all('/./us', $name);
    if ($length === false || $length < 1 || $length > 40) throw new InvalidArgumentException('Give the bill a name of up to 40 characters.');
    $day = $str('due_day');
    if (!preg_match('/^\d{1,2}$/D', $day) || (int)$day < 1 || (int)$day > 31) {
        throw new InvalidArgumentException('Enter the day of the month it is due, 1 to 31.');
    } else {
        $day = (int)$day;
    }
    $every = (int)$str('every');
    if (!in_array($every, [1, 2, 3], true)) throw new InvalidArgumentException('Choose how often the bill repeats.');
    $from = $str('from');
    if (budget_date($from . '-01') === null) throw new InvalidArgumentException('Choose the first month it is due.');
    return ['name' => $name, 'cents' => budget_cents($str('amount')), 'due_day' => $day, 'every' => $every,
        'from' => $from, 'auto' => $str('how') === 'auto', 'early' => $str('early') === '1'];
}

/** Add ($id '') or change a bill. Returns its id. */
function budget_save_bill(string $id, array $in): string
{
    $clean = budget_clean_bill($in);
    return budget_mutate(function (array &$doc) use ($id, $clean): string {
        if ($id === '') {
            if (count(array_filter($doc['bills'], static fn(array $b): bool => $b['every'] !== 0)) >= BUDGET_MAX_BILLS) throw new InvalidArgumentException('That is the most bills the budget holds.');
            $id = 'b_' . bin2hex(random_bytes(6));
            $doc['bills'][] = ['id' => $id] + $clean;
        } else {
            $doc['bills'][budget_index($doc['bills'], $id)] = ['id' => $id] + $clean;
        }
        return $id;
    });
}

function budget_delete_bill(string $id): void
{
    budget_mutate(function (array &$doc) use ($id): void {
        array_splice($doc['bills'], budget_index($doc['bills'], $id), 1);
        foreach (['paid', 'once', 'moved'] as $part) {
            foreach (array_keys($doc[$part]) as $key) if (str_starts_with((string)$key, $id . '|')) unset($doc[$part][$key]);
        }
    });
}

/** Where a one-time expense is now: [key, payday]. */
function budget_onetime_at(array $doc, array $bill): array
{
    $due = (string)budget_due_in($bill, $bill['from']);
    $key = $bill['id'] . '|' . $due;
    return [$key, budget_moves($doc)[$key][3] ?? budget_payday_for($doc, $due)];
}

/**
 * Add ($id '') or change a one-time expense: name, amount, the paycheck it comes out of ('to'),
 * and on a change the paid mark ('paid' against 'was_paid'). All or nothing.
 */
function budget_save_onetime(string $id, array $in, ?string $today = null): string
{
    $today ??= budget_today();
    $str = static fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    $name = trim((string)preg_replace('/\s+/', ' ', $str('name')));
    $length = preg_match_all('/./us', $name);
    if ($length === false || $length < 1 || $length > 40) throw new InvalidArgumentException('Give the expense a name of up to 40 characters.');
    $cents = budget_cents($str('amount'));
    $to = $str('to');
    return budget_mutate(function (array &$doc) use ($id, $name, $cents, $to, $str, $today): string {
        if (!budget_is_payday($doc, $to)) throw new InvalidArgumentException('Choose a paycheck.');
        if ($id === '') {
            $current = budget_payday_for($doc, $today);
            if ($to < $current || $to > budget_add_days($current, 364)) throw new InvalidArgumentException('Choose a paycheck in the coming year.');
            if (count(array_filter($doc['bills'], static fn(array $b): bool => $b['every'] === 0)) >= BUDGET_MAX_ONETIME) {
                throw new InvalidArgumentException('That is the most one-time expenses the budget holds.');
            }
            $id = 'b_' . bin2hex(random_bytes(6));
            $doc['bills'][] = ['id' => $id, 'name' => $name, 'cents' => $cents, 'due_day' => (int)substr($to, 8, 2),
                'every' => 0, 'from' => substr($to, 0, 7), 'auto' => false, 'early' => false];
            return $id;
        }
        $i = budget_index($doc['bills'], $id);
        if ($doc['bills'][$i]['every'] !== 0) throw new InvalidArgumentException('That is not a one-time expense.');
        [$key, $at] = budget_onetime_at($doc, $doc['bills'][$i]);
        $doc['bills'][$i] = ['name' => $name, 'cents' => $cents] + $doc['bills'][$i];
        if (is_array($doc['paid'][$key] ?? null)) $doc['paid'][$key]['cents'] = $cents;
        $paid = $str('paid') === '1';
        if ($paid !== ($str('was_paid') === '1')) {
            if ($paid) $doc['paid'][$key] = ['cents' => $cents]; else unset($doc['paid'][$key]);
        }
        if ($to !== $at) budget_move_in($doc, $key, $to, $today);
        return $id;
    });
}

/** Tick or untick one bill on one paycheck. */
function budget_set_paid(string $payday, string $key, bool $paid): void
{
    budget_mutate(function (array &$doc) use ($payday, $key, $paid): void {
        if (!budget_is_payday($doc, $payday)) throw new InvalidArgumentException('That is not a payday.');
        foreach (budget_check($doc, $payday)['items'] as $item) {
            if ($item['key'] !== $key) continue;
            if ($paid) {
                $doc['paid'][$key] = ['cents' => $item['cents']];
            } elseif ($item['bill']['auto']) {
                $doc['paid'][$key] = false;   // or autopay would tick it again
            } else {
                unset($doc['paid'][$key]);
            }
            return;
        }
        throw new InvalidArgumentException('That bill is not on this paycheck.');
    });
}

/** A different amount for one due date only; blank goes back to the usual amount. */
function budget_set_once(string $id, string $due, string $amount): void
{
    $cents = trim($amount) === '' ? null : budget_cents($amount);
    budget_mutate(function (array &$doc) use ($id, $due, $cents): void {
        $bill = $doc['bills'][budget_index($doc['bills'], $id)];
        if (budget_due_in($bill, substr($due, 0, 7)) !== $due) throw new InvalidArgumentException('The bill is not due that day.');
        $key = $id . '|' . $due;
        if ($cents === null) unset($doc['once'][$key]); else $doc['once'][$key] = $cents;
        if (is_array($doc['paid'][$key] ?? null)) $doc['paid'][$key]['cents'] = $cents ?? $bill['cents'];
    });
}

/** The amount of one paycheck when it differs; blank goes back to the usual amount. */
function budget_set_check(string $payday, string $amount): void
{
    $cents = trim($amount) === '' ? null : budget_cents($amount);
    budget_mutate(function (array &$doc) use ($payday, $cents): void {
        if (!budget_is_payday($doc, $payday)) throw new InvalidArgumentException('That is not a payday.');
        // Blank or the usual figure means no change for this one, so it follows the usual pay.
        if ($cents === null || $cents === $doc['pay']['cents']) unset($doc['checks'][$payday]); else $doc['checks'][$payday] = $cents;
    });
}

function budget_set_pay(string $first, string $amount): void
{
    $cents = budget_cents($amount);
    $d = budget_date($first);
    if ($d === null || (int)$d->format('Y') < 2000 || (int)$d->format('Y') > BUDGET_LAST_YEAR) {
        throw new InvalidArgumentException('Choose a real payday date.');
    }
    budget_mutate(function (array &$doc) use ($first, $cents): void {
        $doc['pay'] = ['first' => $first, 'cents' => $cents];
    });
}

/**
 * Put one due date of a bill on the paycheck $to. Its own paycheck undoes the move. Other targets
 * must be the current paycheck or later, and within a year of its own.
 */
function budget_move(string $key, string $to, ?string $today = null): void
{
    $today ??= budget_today();
    budget_mutate(function (array &$doc) use ($key, $to, $today): void {
        budget_move_in($doc, $key, $to, $today);
    });
}

function budget_move_in(array &$doc, string $key, string $to, string $today): void
{
    [$id, $due] = explode('|', $key, 2) + [1 => ''];
    $bill = $doc['bills'][budget_index($doc['bills'], $id)];
    $home = budget_date($due) !== null && budget_due_in($bill, substr($due, 0, 7)) === $due
        ? budget_home($doc, $bill, $due) : null;
    if ($home === null) throw new InvalidArgumentException('The bill is not due that day.');
    if ($to === $home) {
        unset($doc['moved'][$key]);
        return;
    }
    if (!budget_is_payday($doc, $to) || $to < budget_payday_for($doc, $today)
        || abs((int)budget_date($home)->diff(budget_date($to))->format('%r%a')) > 366) {
        throw new InvalidArgumentException('It cannot be moved to that paycheck.');
    }
    $doc['moved'][$key] = $to;
}

/**
 * The bill popup's one Save: this due date's amount, paid mark and paycheck, then the bill itself.
 * A field left as it was shown (was_*) changes nothing about this due date. All or nothing.
 */
function budget_save_occurrence(string $payday, string $key, array $in, ?string $today = null): void
{
    $today ??= budget_today();
    $str = static fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    $typed = $str('this_amount') === $str('was_amount') ? false
        : ($str('this_amount') === '' ? null : budget_cents($str('this_amount')));
    $clean = budget_clean_bill(['amount' => $str('usual')] + $in);
    budget_mutate(function (array &$doc) use ($payday, $key, $str, $typed, $clean, $today): void {
        $item = null;
        if (budget_is_payday($doc, $payday)) {
            foreach (budget_check($doc, $payday, $today)['items'] as $i) if ($i['key'] === $key) $item = $i;
        }
        if ($item === null) throw new InvalidArgumentException('That bill is not on this paycheck.');
        if ($typed !== false) {
            if ($typed === null || $typed === $clean['cents']) unset($doc['once'][$key]); else $doc['once'][$key] = $typed;
            if (is_array($doc['paid'][$key] ?? null)) $doc['paid'][$key]['cents'] = $typed ?? $clean['cents'];
        }
        $paid = $str('paid') === '1';
        if ($paid !== ($str('was_paid') === '1')) {
            if ($paid) {
                $doc['paid'][$key] = ['cents' => (int)($doc['once'][$key] ?? $clean['cents'])];
            } elseif ($item['bill']['auto']) {
                $doc['paid'][$key] = false;
            } else {
                unset($doc['paid'][$key]);
            }
        }
        if ($str('to') !== '' && $str('to') !== $payday) budget_move_in($doc, $key, $str('to'), $today);
        $doc['bills'][budget_index($doc['bills'], $item['bill']['id'])] = ['id' => $item['bill']['id']] + $clean;
    });
}

/** Every autopay bill that has gone through by $day, on paychecks around and after it: key => cents. */
function budget_autopaid(array $doc, string $from, string $day): array
{
    $out = [];
    $payday = budget_payday_for($doc, budget_add_days($from, -28));
    $end = budget_add_days(budget_payday_for($doc, $day), 378);
    for (; $payday <= $end && budget_is_payday($doc, $payday); $payday = budget_add_days($payday, 14)) {
        foreach (budget_check($doc, $payday, $day)['items'] as $item) {
            if ($item['auto_paid']) $out[$item['key']] = $item['cents'];
        }
    }
    return $out;
}

/** Record what is in checking right now. May be negative. */
function budget_set_balance(string $typed, ?string $today = null): void
{
    $typed = trim($typed);
    $negative = str_starts_with($typed, '-');
    $cents = budget_cents($negative ? substr($typed, 1) : $typed);
    $today ??= budget_today();
    budget_mutate(function (array &$doc) use ($cents, $negative, $today): void {
        // What is already paid is already out of that money; only later payments come off it.
        $done = array_fill_keys(array_keys(array_filter($doc['paid'], 'is_array')), true)
            + array_fill_keys(array_keys(budget_autopaid($doc, $today, $today)), true);
        $doc['balance'] = ['cents' => $negative ? -$cents : $cents, 'at' => time(), 'day' => $today, 'done' => $done];
    });
}

/**
 * Where checking stands, worked out from the last typed balance:
 *   checking  that balance, plus paydays since, less bills paid since
 *   unpaid    bills still unpaid on paychecks that have arrived
 *   available checking less unpaid
 *   projected available after the next payday and its bills
 * Null until a balance is entered.
 */
function budget_picture(array $doc, ?string $today = null): ?array
{
    $today ??= budget_today();
    $balance = $doc['balance'];
    if ($balance === null) return null;
    $day = (string)$balance['day'];
    $done = $balance['done'];
    $spent = budget_autopaid($doc, $day, $today);
    foreach ($doc['paid'] as $key => $record) if (is_array($record)) $spent[$key] = (int)$record['cents'];
    $spent = array_sum(array_diff_key($spent, $done));

    // Paydays since the balance was typed have put money in.
    $deposits = [];
    $next = budget_payday_for($doc, $today);
    if ($next <= $today) $next = budget_add_days($next, 14);
    for ($p = budget_payday_for($doc, $day); $p < $next; $p = budget_add_days($p, 14)) {
        if ($p > $day && $p <= $today && budget_is_payday($doc, $p)) $deposits[$p] = (int)($doc['checks'][$p] ?? $doc['pay']['cents']);
    }
    $checking = (int)$balance['cents'] + array_sum($deposits) - $spent;
    $unpaid = array_sum(array_column(budget_owed($doc, $today), 'cents'));
    $coming = budget_check($doc, $next, $today);
    return ['checking' => $checking, 'unpaid' => $unpaid, 'available' => $checking - $unpaid,
        'next' => $next, 'projected' => $checking - $unpaid + $coming['pay'] - $coming['unpaid'],
        'deposits' => $deposits, 'at' => (int)$balance['at']];
}
