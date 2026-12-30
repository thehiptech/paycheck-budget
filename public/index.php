<?php

declare(strict_types=1);

require __DIR__ . '/../app/budget.php';

app_headers();
app_require_login();
if (budget_read()['pay']['first'] === '') {
    app_page('Setup needed', '<h1>One step left</h1><p>Run <code>php bin/setup.php</code> to enter your payday.</p>');
    exit;
}

$csrf = app_csrf();
$h = 'app_h';
$error = '';
$str = static fn(array $a, string $k): string => is_string($a[$k] ?? null) ? $a[$k] : '';
$go = static function (array $query): never {
    header('Location: ./?' . http_build_query($query), true, 303);
    exit;
};
// Past paychecks are off the sheet unless the menu turned them on; the choice is kept in a cookie.
if (in_array($str($_GET, 'past'), ['0', '1'], true)) {
    setcookie('budget_past', $str($_GET, 'past'), ['expires' => time() + 31536000, 'path' => app_base_path(),
        'secure' => app_https(), 'httponly' => true, 'samesite' => 'Lax']);
    $go([]);
}
// After a change: back to the sheet, at the same first column.
$back = static function (?string $done) use ($go, $str): never {
    $go(['s' => $str($_POST, 's')] + ($done === null ? [] : ['done' => $done]));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $str($_POST, 'csrf'))) {
        http_response_code(400);
        $error = 'Your session check expired. Reload the page and try again.';
    } else {
        try {
            $action = $str($_POST, 'action');
            if ($action === 'paid') {
                budget_set_paid($str($_POST, 'p'), $str($_POST, 'key'), $str($_POST, 'paid') === '1');
                $back(null);
            } elseif ($action === 'move') {
                budget_move($str($_POST, 'key'), $str($_POST, 'to'));
                $back('moved');
            } elseif ($action === 'balance') {
                budget_set_balance($str($_POST, 'amount'));
                $back('saved');
            } elseif ($action === 'check') {
                budget_set_check($str($_POST, 'p'), $str($_POST, 'amount'));
                $back(null);
            } elseif ($action === 'occurrence') {
                budget_save_occurrence($str($_POST, 'p'), $str($_POST, 'key'), $_POST);
                $back('saved');
            } elseif ($action === 'once') {
                budget_save_onetime($str($_POST, 'id'), $_POST);
                $back('saved');
            } elseif ($action === 'bill') {
                budget_save_bill($str($_POST, 'id'), $_POST);
                $back('saved');
            } elseif ($action === 'delete') {
                budget_delete_bill($str($_POST, 'id'));
                $back('deleted');
            } elseif ($action === 'pay') {
                budget_set_pay($str($_POST, 'first'), $str($_POST, 'amount'));
                $go(['done' => 'saved']);
            }
            http_response_code(400);
            $error = 'Unknown request.';
        } catch (InvalidArgumentException $e) {
            http_response_code(400);
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('budget: ' . $e->getMessage());
            http_response_code(500);
            $error = 'That could not be saved. Please try again.';
        }
    }
}

$doc = budget_read();
$today = budget_today();
$money = 'budget_money';
$plain = static fn(int $cents): string => rtrim(rtrim(number_format($cents / 100, 2, '.', ''), '0'), '.');
$day = static fn(string $ymd, string $format = 'M j'): string => budget_date($ymd)->format($format);
$token = '<input type="hidden" name="csrf" value="' . app_h($csrf) . '">';
$hidden = static function (array $fields) use ($token): string {
    $out = $token;
    foreach ($fields as $name => $value) $out .= '<input type="hidden" name="' . $name . '" value="' . app_h((string)$value) . '">';
    return $out;
};
$url = static fn(array $query): string => app_h('./' . ($query ? '?' . http_build_query($query) : ''));

$current = budget_payday_for($doc, $today);
$payday = $str($_GET, 'p') ?: $str($_POST, 'p');
$fromCheck = budget_is_payday($doc, $payday);   // a popup opened from one paycheck's amount
if (!$fromCheck) $payday = $current;

// Which popup is open: asked for in the address, or the form that was just refused.
$pop = $str($_GET, 'pop');
$posted = $str($_POST, 'action');
if ($error !== '' && $posted !== '') {
    $pop = ['bill' => $str($_POST, 'id') === '' ? 'add' : 'edit', 'occurrence' => 'edit', 'delete' => 'edit', 'pay' => 'pay', 'move' => 'edit', 'balance' => 'bal', 'once' => $str($_POST, 'id') === '' ? 'once' : 'edit'][$posted] ?? '';
}
$id = $str($_GET, 'id') ?: $str($_POST, 'id');
$edit = null;
foreach ($doc['bills'] as $b) if ($b['id'] === $id) $edit = $b;
if ($pop === 'edit' && $edit === null) $pop = '';
// The sheet's first column, and what its forms post so they come back to it.
$start = $str($_GET, 's') ?: $str($_POST, 's');
if (!budget_is_payday($doc, $start) || $start < $current) $start = $current;
// With past paychecks shown, up to a year of them sits to the left of the current one.
$showPast = ($_COOKIE['budget_past'] ?? '') === '1';
$oldest = $showPast ? max($doc['pay']['first'], budget_add_days($current, -364)) : $start;
$keepSheet = ['s' => $start];

/* The fields of the add and edit popups. After a refused save they keep what was typed. */
$billFields = static function (?array $bill, ?array $typed, string $amountName = 'amount') use ($str, $plain, $today, $doc): void {
    $value = static fn(string $field, string $saved): string => $typed === null ? $saved : $str($typed, $field);
    $how = $value('how', ($bill['auto'] ?? false) ? 'auto' : 'manual');
    $early = $value('early', ($bill['early'] ?? false) ? '1' : '0');
    ?>
            <div class="group">
                <label class="row">Name<input name="name" maxlength="40" required value="<?= app_h($value('name', $bill['name'] ?? '')) ?>"></label>
                <label class="row"><?= $amountName === 'amount' ? 'Amount' : 'Usual amount' ?><input name="<?= $amountName ?>" inputmode="decimal" required placeholder="$0" value="<?= app_h($value('amount', $bill ? budget_money((int)$bill['cents']) : '')) ?>"></label>
                <label class="row">Due day<input name="due_day" type="number" inputmode="numeric" min="1" max="31" required placeholder="1 to 31" value="<?= app_h($value('due_day', (string)($bill['due_day'] ?? ''))) ?>"></label>
                <label class="row">Repeats<select name="every"><?php foreach ([1 => 'Every month', 2 => 'Every 2 months', 3 => 'Every 3 months'] as $n => $label): ?><option value="<?= $n ?>"<?= $value('every', (string)($bill['every'] ?? 1)) === (string)$n ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
                <label class="row">First month<input name="from" type="month" required value="<?= app_h($value('from', $bill['from'] ?? substr(max($today, $doc['pay']['first']), 0, 7))) ?>"></label>
                <label class="row">Paid by<select name="how"><option value="manual"<?= $how === 'manual' ? ' selected' : '' ?>>Me</option><option value="auto"<?= $how === 'auto' ? ' selected' : '' ?>>Autopay</option></select></label>
                <label class="row">Paycheck<select name="early"><option value="0"<?= $early !== '1' ? ' selected' : '' ?>>Last before due</option><option value="1"<?= $early === '1' ? ' selected' : '' ?>>One earlier</option></select></label>
            </div>
    <?php
};

/* Opening tag and title bar of a popup; the close button is at the top right. */
$popup = static function (string $name, string $title) use (&$pop, &$error, $url, $keepSheet): void {
    ?>
    <dialog id="pop-<?= $name ?>" aria-labelledby="pop-<?= $name ?>-title"<?= $pop === $name ? ' open data-server' : '' ?>>
        <div class="pop-head"><h2 id="pop-<?= $name ?>-title" tabindex="-1" autofocus><?= app_h($title) ?></h2><a class="x" href="<?= $url($keepSheet) ?>" data-close aria-label="Close">×</a></div>
        <?php if ($pop === $name && $error !== ''): ?><p class="alert" role="alert"><?= app_h($error) ?></p><?php endif; ?>
    <?php
};

// The chosen look, if one was picked here; otherwise the phone's setting decides.
$theme = in_array($_COOKIE['budget_theme'] ?? '', ['light', 'dark'], true) ? $_COOKIE['budget_theme'] : '';
$barColor = static fn(string $scheme): string => ($theme ?: $scheme) === 'dark' ? '#2a3650' : '#33425c';

?>
<!doctype html>
<html lang="en"<?= $theme !== '' ? ' data-theme="' . $theme . '"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" media="(prefers-color-scheme: light)" content="<?= $barColor('light') ?>">
    <meta name="theme-color" media="(prefers-color-scheme: dark)" content="<?= $barColor('dark') ?>">
    <meta name="robots" content="noindex, nofollow">
    <title>Budget</title>
    <link rel="stylesheet" href="assets/budget.css?v=1">
    <link rel="icon" type="image/png" href="assets/icon-192.png">
    <link rel="apple-touch-icon" sizes="180x180" href="assets/icon-180.png">
    <link rel="manifest" href="assets/manifest.json">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Budget">
    <meta name="apple-mobile-web-app-status-bar-style" content="black">
    <script src="assets/budget.js?v=1" defer></script>
</head>
<body class="app">
    <nav class="top" aria-label="Budget">
        <span></span>
        <span class="title">Budget</span>
        <details class="menu">
            <summary aria-label="More"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5.5 12h.01M12 12h.01M18.5 12h.01"/></svg></summary>
            <div class="list">
                <a class="screen" href="<?= $url(['past' => $showPast ? '0' : '1']) ?>"<?= $showPast ? ' aria-checked="true"' : '' ?> role="menuitemcheckbox">Show past paychecks<span aria-hidden="true"><?= $showPast ? '✓' : '' ?></span></a>
                <a href="<?= $url($keepSheet + ['pop' => 'add']) ?>" data-open="pop-add">Add bill<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></a>
                <a href="<?= $url($keepSheet + ['pop' => 'once']) ?>" data-open="pop-once">One-time expense<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6"/></svg></a>
                <a href="<?= $url($keepSheet + ['pop' => 'bal']) ?>" data-open="pop-bal">Checking balance<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/></svg></a>
                <a href="<?= $url($keepSheet + ['pop' => 'pay']) ?>" data-open="pop-pay">Paycheck settings<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/></svg></a>
                <button type="button" data-theme-toggle hidden>Light or dark<svg class="moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 14.5A8 8 0 0 1 9.5 4 8 8 0 1 0 20 14.5Z"/></svg><svg class="sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/></svg></button>
                <form class="out" method="post" action="logout.php"><?= $token ?><button type="submit" class="exit">Sign out<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h5v16h-5M10 8l-4 4 4 4M6 12h9"/></svg></button></form>
            </div>
        </details>
    </nav>
<main class="wide">
<?php
$status = ['saved' => 'Saved.', 'deleted' => 'Bill deleted.', 'moved' => 'Bill moved.'][$str($_GET, 'done')] ?? '';
// A year of paychecks from this one, reached by swiping.
$columns = [];
for ($p = $oldest; $p <= budget_add_days($start, 26 * 14); $p = budget_add_days($p, 14)) $columns[] = $p;
$sheet = array_map(static fn(string $p): array => budget_check($doc, $p, $today), $columns);
// A one-time expense has a row only while its paycheck is still on the sheet.
$rows = array_values(array_filter($doc['bills'], static fn(array $b): bool => $b['every'] !== 0 || budget_onetime_at($doc, $b)[1] >= $oldest));
usort($rows, static fn(array $a, array $b): int => [$a['due_day'] ?? 99, $a['name']] <=> [$b['due_day'] ?? 99, $b['name']]);
?>
    <h1 class="sr">Paychecks and bills</h1>
<?php if ($status !== ''): ?>    <p class="toast" role="status"><?= $status ?></p>
<?php endif; ?>
<?php if ($error !== '' && $pop === ''): ?>    <p class="alert" role="alert"><?= $h($error) ?></p>
<?php endif; ?>

    <div class="sheet">
        <table>
            <thead><tr><th scope="col"><span class="colsub">Due day · pay type</span><span class="colhead">Bills</span></th>
<?php foreach ($columns as $p): ?>                <th scope="col"<?= $p < $current ? ' class="past"' : ($p === $current ? ' data-now' : '') ?>><span class="date"><?= $day($p) ?></span>
                    <form method="post" action="./"><?= $hidden(['action' => 'check', 'p' => $p] + $keepSheet) ?><input class="payin<?= isset($doc['checks'][$p]) ? ' changed' : '' ?>" name="amount" inputmode="decimal" enterkeyhint="done" autocomplete="off" aria-label="Paycheck for <?= $day($p) ?>" value="<?= $money((int)($doc['checks'][$p] ?? $doc['pay']['cents'])) ?>"></form>
                </th>
<?php endforeach; ?>
            </tr></thead>
            <tbody>
<?php foreach ($rows as $bill): ?>
            <tr data-row="<?= $h($bill['id']) ?>">
                <th scope="row"><a href="<?= $url($keepSheet + ['pop' => 'edit', 'id' => $bill['id']]) ?>"><?= $h($bill['name']) ?></a> <span class="code">(<?= $bill['every'] === 0 ? 'once' : ($bill['due_day'] === null ? '' : (int)$bill['due_day']) . ($bill['auto'] ? 'A' : 'M') ?>)</span></th>
<?php foreach ($sheet as $c): ?>
                <td data-p="<?= $c['payday'] ?>"<?= $c['payday'] < $current ? ' class="past"' : '' ?>><?php foreach ($c['items'] as $item): if ($item['bill']['id'] !== $bill['id']) continue; ?><div class="cell"><form method="post" action="./"><?= $hidden(['action' => 'paid', 'p' => $c['payday'], 'key' => $item['key'], 'paid' => $item['paid'] ? '0' : '1'] + $keepSheet) ?><button type="submit" class="bar" aria-pressed="<?= $item['paid'] ? 'true' : 'false' ?>" aria-label="<?= $h(($item['paid'] ? 'Mark not paid: ' : 'Mark paid: ') . $bill['name'] . ' ' . $day($item['due'])) ?>"></button></form><a draggable="false" class="chip<?= $item['paid'] ? ' paid' : '' ?><?= $item['late'] || $item['overdue'] ? ' late' : '' ?>" data-key="<?= $h($item['key']) ?>" data-name="<?= $h($bill['name'] . ' ' . $money($item['cents'])) ?>" href="<?= $url($keepSheet + ['p' => $c['payday'], 'pop' => 'edit', 'id' => $bill['id'], 'd' => $item['due']]) ?>"><?= $item['moved'] ? '↷ ' : '' ?><?= $money($item['cents']) ?></a></div><?php endforeach; ?></td>
<?php endforeach; ?>
            </tr>
<?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr><th scope="row">Leftover</th><?php foreach ($sheet as $c): ?><td class="<?= $c['extra'] < 0 ? 'bad' : 'good' ?><?= $c['payday'] < $current ? ' past' : '' ?>"><?= $money($c['extra']) ?></td><?php endforeach; ?></tr>
            </tfoot>
        </table>
    </div>
<?php if (!$rows): ?>    <p class="note">No bills yet. Add one from the menu at the top right.</p>
<?php endif; ?>
    <form method="post" action="./" id="move-form" hidden>
        <?= $hidden(['action' => 'move', 'key' => '', 'to' => ''] + $keepSheet) ?>
    </form>

<?php $popup('pay', 'Paycheck'); ?>
        <form method="post" action="./">
            <?= $hidden(['action' => 'pay']) ?>
            <div class="group">
                <label class="row">Usual amount<input name="amount" inputmode="decimal" required value="<?= $h($posted === 'pay' ? $str($_POST, 'amount') : $money((int)$doc['pay']['cents'])) ?>"></label>
                <label class="row">First payday<input name="first" type="date" required value="<?= $h($posted === 'pay' ? $str($_POST, 'first') : $doc['pay']['first']) ?>"></label>
            </div>
            <p class="small">Paydays follow every other week from the first one.</p>
            <button type="submit" class="save">Save</button>
        </form>
    </dialog>

<?php $popup('bal', 'Checking balance'); ?>
        <form method="post" action="./">
            <?= $hidden(['action' => 'balance'] + $keepSheet) ?>
<?php if ($now = budget_picture($doc, $today)): ?>            <p class="small">Now <?= $money($now['checking']) ?> in checking, <?= $now['available'] < 0 ? '<b class="bad">overdrawn ' . $money(-$now['available']) . '</b>' : '<b class="good">' . $money($now['available']) . ' available</b>' ?>.</p>
<?php endif; ?>
            <div class="group"><label class="row">In checking<input name="amount" inputmode="decimal" required placeholder="$0" value="<?= $h($posted === 'balance' ? $str($_POST, 'amount') : '') ?>"></label></div>
            <p class="small">Tick off anything already paid, then enter what your account shows now. Bills you mark paid afterwards come off it.</p>
            <button type="submit" class="save">Save</button>
        </form>
    </dialog>

<?php $popup('add', 'Add a bill'); ?>
        <form method="post" action="./">
            <?= $hidden(['action' => 'bill', 'id' => ''] + $keepSheet) ?>
<?php $billFields(null, $pop === 'add' && $posted === 'bill' ? $_POST : null); ?>
            <button type="submit" class="save">Save</button>
        </form>
    </dialog>

<?php
/* One-time expense: the same short form to add one and to change it. */
$onceFields = static function (string $name, string $amount, string $to, ?string $at) use ($current, $day): void {
    $targets = $at === null ? [] : [$at => true];
    for ($n = 0; $n < 27; $n++) $targets[budget_add_days($current, $n * 14)] = true;
    ksort($targets);
    ?>
            <div class="group">
                <label class="row">Name<input name="name" maxlength="40" required value="<?= app_h($name) ?>"></label>
                <label class="row">Amount<input name="amount" inputmode="decimal" required placeholder="$0" value="<?= app_h($amount) ?>"></label>
                <label class="row">Paycheck<select name="to"><?php foreach (array_keys($targets) as $t): ?><option value="<?= $t ?>"<?= $t === $to ? ' selected' : '' ?>><?= $day($t) ?></option><?php endforeach; ?></select></label>
            </div>
    <?php
};
$typedOnce = $posted === 'once' && $error !== '';
?>
<?php $popup('once', 'One-time expense'); ?>
        <form method="post" action="./">
            <?= $hidden(['action' => 'once', 'id' => ''] + $keepSheet) ?>
<?php $onceFields($typedOnce ? $str($_POST, 'name') : '', $typedOnce ? $str($_POST, 'amount') : '', $typedOnce ? $str($_POST, 'to') : ($fromCheck && $payday > $current ? $payday : $current), null); ?>
            <p class="small">Comes out of this paycheck only. You can drag it to another one later.</p>
            <button type="submit" class="save">Save</button>
        </form>
    </dialog>

<?php if ($pop === 'edit' && $edit['every'] === 0):
    [$key, $at] = budget_onetime_at($doc, $edit);
    $isPaid = isset($doc['paid'][$key]) && is_array($doc['paid'][$key]);
    $keep = ($fromCheck ? ['p' => $payday] : []) + $keepSheet;
    $popup('edit', $edit['name']);
?>
        <form method="post" action="./">
            <?= $hidden(['action' => 'once', 'id' => $edit['id'], 'was_paid' => $isPaid ? '1' : '0'] + $keep) ?>
<?php $onceFields($typedOnce ? $str($_POST, 'name') : $edit['name'], $typedOnce ? $str($_POST, 'amount') : $money((int)$edit['cents']), $typedOnce ? $str($_POST, 'to') : $at, $at); ?>
            <div class="group"><label class="row"><span class="name">Paid</span><input type="checkbox" class="switch" name="paid" value="1"<?= ($typedOnce ? $str($_POST, 'paid') === '1' : $isPaid) ? ' checked' : '' ?>></label></div>
            <button type="submit" class="save">Save</button>
        </form>
        <details class="remove">
            <summary>Delete expense</summary>
            <p class="small">This removes <?= $h($edit['name']) ?> from the budget.</p>
            <button type="submit" class="save danger" form="delete-bill">Delete expense</button>
        </details>
        <form method="post" action="./" id="delete-bill"><?= $hidden(['action' => 'delete', 'id' => $edit['id']] + $keep) ?></form>
    </dialog>
<?php elseif ($pop === 'edit'):
    $due = $str($_GET, 'd') ?: $str($_POST, 'd');
    $onDate = $due !== '' && budget_due_in($edit, substr($due, 0, 7)) === $due;
    $keep = ($fromCheck ? ['p' => $payday] : []) + $keepSheet;
    $key = $edit['id'] . '|' . $due;
    $item = null;
    if ($onDate && $fromCheck) foreach (budget_check($doc, $payday, $today)['items'] as $i) if ($i['key'] === $key) $item = $i;
    $refused = $posted === 'occurrence' && $error !== '';
    $popup('edit', $edit['name']);
    $delete = static function () use ($edit, $h): void { ?>
                <details class="remove">
                    <summary>Delete bill</summary>
                    <p class="small">This removes <?= $h($edit['name']) ?> from every paycheck, past ones too.</p>
                    <button type="submit" class="save danger" form="delete-bill">Delete bill</button>
                </details>
    <?php };
?>
<?php if ($item):
    // Coming paychecks to put it on, plus its own so a move can be undone.
    $targets = [$item['home'] => true, $payday => true];
    for ($n = 0; $n < 6; $n++) $targets[budget_add_days($current, $n * 14)] = true;
    ksort($targets);
    $usual = $plain((int)$edit['cents']);
    $shown = $plain($item['cents']);
    $amount = $refused ? $str($_POST, 'this_amount') : $shown;
    $isPaid = $refused ? $str($_POST, 'paid') === '1' : $item['paid'];
    $to = $refused ? $str($_POST, 'to') : $payday;
?>
        <p class="when">Due <?= $day($due) ?><?= $edit['auto'] ? ' · autopay' : ' · grace to ' . $day($item['pay_by']) ?></p>
        <form method="post" action="./">
            <?= $hidden(['action' => 'occurrence', 'key' => $key, 'id' => $edit['id'], 'd' => $due, 'was_amount' => $shown, 'was_paid' => $item['paid'] ? '1' : '0'] + ($fromCheck ? ['p' => $payday] : []) + $keepSheet) ?>
            <div class="amt">
                <label><span>$</span><input name="this_amount" inputmode="decimal" autocomplete="off" placeholder="<?= $usual ?>" value="<?= $h($amount) ?>" data-usual="<?= $usual ?>" aria-label="Amount for <?= $day($due) ?>"></label>
                <p class="small">This month only<span data-differs<?= $amount === $usual ? ' hidden' : '' ?>> · usual is $<?= $usual ?> · <button type="button" data-reset>Reset</button></span></p>
            </div>
            <div class="group">
                <label class="row"><span class="name">Paid</span><input type="checkbox" class="switch" name="paid" value="1"<?= $isPaid ? ' checked' : '' ?>></label>
                <label class="row">Paycheck<select name="to"><?php foreach (array_keys($targets) as $t): ?><option value="<?= $t ?>"<?= $t === $to ? ' selected' : '' ?>><?= $day($t) ?><?= $t > $item['pay_by'] ? ' (late)' : '' ?></option><?php endforeach; ?></select></label>
            </div>
<?php if ($edit['auto']): ?>            <p class="small">Changing the paycheck does not change when autopay takes it.</p>
<?php endif; ?>
            <details class="group every"<?= $refused ? ' open' : '' ?>>
                <summary class="row">Edit bill for every month</summary>
<?php $billFields(['cents' => $edit['cents']] + $edit, $refused ? ['amount' => $str($_POST, 'usual')] + $_POST : null, 'usual'); ?>
<?php $delete(); ?>
            </details>
            <button type="submit" class="save">Save</button>
        </form>
<?php else: ?>
        <form method="post" action="./">
            <?= $hidden(['action' => 'bill', 'id' => $edit['id']] + $keep) ?>
<?php $billFields($edit, $posted === 'bill' ? $_POST : null); ?>
            <button type="submit" class="save">Save</button>
        </form>
<?php $delete(); ?>
<?php endif; ?>
        <form method="post" action="./" id="delete-bill"><?= $hidden(['action' => 'delete', 'id' => $edit['id']] + $keep) ?></form>
    </dialog>
<?php endif; ?>
</main>
</body>
</html>
