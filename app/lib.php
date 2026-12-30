<?php

declare(strict_types=1);

/*
 * Settings, storage, sign-in and page output. One account only.
 * Everything private lives in the data folder, which must stay outside the web root.
 */

const APP_REMEMBER_SECONDS = 2592000; // 30 days since the last visit
const APP_BROWSER_SECONDS = 43200;    // 12 idle hours without "keep me signed in"
const APP_CODE_STEP_SECONDS = 300;    // how long the code step stays open after a right password
const APP_IP_LIMIT = 10;              // wrong passwords or codes per address per 15 minutes
const APP_ACCOUNT_LIMIT = 100;        // wrong passwords per account per 15 minutes, any address
const APP_2FA_TRY_LIMIT = 5;          // wrong codes per 15 minutes
const APP_MIN_PASSWORD = 12;
const APP_MAX_PASSWORD_BYTES = 72;    // bcrypt reads no further
const APP_BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/** BUDGET_DATA moves the data folder; by default it is data/ beside the app. */
function app_data_dir(): string
{
    return getenv('BUDGET_DATA') ?: dirname(__DIR__) . '/data';
}

/** Creates the data folder and its sessions folder, private to the user that runs PHP. */
function app_prepare_data(): void
{
    foreach ([app_data_dir(), app_data_dir() . '/sessions'] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not make $dir.");
        }
    }
}

/** Read a JSON file under a shared lock; a missing file is an empty array. */
function app_read(string $name): array
{
    return app_mutate($name, null);
}

/** Read-change-write under an exclusive lock. $fn gets the data by reference; its result is returned. */
function app_mutate(string $name, ?callable $fn): mixed
{
    app_prepare_data();
    $path = app_data_dir() . '/' . $name . '.json';
    $lock = fopen($path . '.lock', 'c');
    if ($lock === false || !flock($lock, $fn === null ? LOCK_SH : LOCK_EX)) {
        throw new RuntimeException("Could not lock $name.");
    }
    try {
        $data = [];
        if (is_file($path)) {
            // A damaged file must stop the app, never read as "no account" or "no failed tries".
            $data = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($data)) throw new RuntimeException("$name is invalid.");
        }
        if ($fn === null) return $data;
        $result = $fn($data);
        $tmp = tempnam(dirname($path), '.tmp-');
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if ($tmp === false || file_put_contents($tmp, $json) !== strlen($json) || !chmod($tmp, 0600) || !rename($tmp, $path)) {
            throw new RuntimeException("Could not write $name.");
        }
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/* ---- Settings (data/config.json) ---- */

function app_config(): array
{
    return app_read('config') + ['timezone' => 'UTC', 'grace_days' => 10, 'behind_https_proxy' => false];
}

function app_timezone(): DateTimeZone
{
    return new DateTimeZone((string)app_config()['timezone']);
}

function app_grace_days(): int
{
    return max(0, min(60, (int)app_config()['grace_days']));
}

/* ---- The connection ---- */

function app_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    // Only believed when the owner has said a proxy in front of PHP handles HTTPS.
    return app_config()['behind_https_proxy'] === true && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

/** Plain HTTP is allowed only from this same computer, addressed as localhost. */
function app_local(): bool
{
    $from = $_SERVER['REMOTE_ADDR'] ?? '';
    $host = strtolower((string)preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    return in_array($from, ['127.0.0.1', '::1'], true) && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
}

/** The folder of the address the app is served from, ending in a slash. */
function app_base_path(): string
{
    return rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
}

/** Security headers for every page. Refuses to go on over an unsafe connection. */
function app_headers(): void
{
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    if (app_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    } elseif (!app_local()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "HTTPS is required. Plain HTTP works only at http://localhost on the computer running the app.\n";
        exit;
    }
}

/* ---- Account and sessions ---- */

function app_account(): ?array
{
    $a = app_read('account');
    return is_string($a['username'] ?? null) && is_string($a['password_hash'] ?? null) ? $a : null;
}

/** __Host- cookies need HTTPS; on localhost over HTTP a plain name is used. */
function app_cookie_options(int $expires): array
{
    return ['expires' => $expires, 'path' => '/', 'secure' => app_https(), 'httponly' => true, 'samesite' => 'Strict'];
}

function app_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    app_prepare_data();
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.save_handler', 'files');
    ini_set('session.save_path', app_data_dir() . '/sessions');
    ini_set('session.gc_maxlifetime', (string)APP_REMEMBER_SECONDS);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_name(app_https() ? '__Host-budget' : 'budget_session');
    $options = app_cookie_options(0);
    $options['lifetime'] = $options['expires'];
    unset($options['expires']);
    session_set_cookie_params($options);
    if (!session_start()) throw new RuntimeException('Could not start the session.');

    $limit = !empty($_SESSION['remember']) ? APP_REMEMBER_SECONDS : APP_BROWSER_SECONDS;
    if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > $limit) $_SESSION = [];
    $_SESSION['seen'] = time();
    if (!empty($_SESSION['remember'])) app_cookie(session_id(), time() + APP_REMEMBER_SECONDS);
}

function app_cookie(string $value, int $expires): void
{
    if (!headers_sent()) setcookie(session_name(), $value, app_cookie_options($expires));
}

/** Changes when the password or two-factor secret does, which ends every session. */
function app_mark(array $account): string
{
    return hash('sha256', (string)$account['password_hash'] . '|' . (string)($account['totp']['secret'] ?? ''));
}

function app_sign_in(array $account, bool $remember): void
{
    session_regenerate_id(true);
    $_SESSION = ['user' => $account['username'], 'csrf' => bin2hex(random_bytes(32)), 'mark' => app_mark($account),
        'remember' => $remember, 'seen' => time()];
    if ($remember) app_cookie(session_id(), time() + APP_REMEMBER_SECONDS);
}

/** The signed-in account, or null. */
function app_user(): ?array
{
    app_start_session();
    if (!is_string($_SESSION['user'] ?? null)) return null;
    $account = app_account();
    if ($account === null || $account['username'] !== $_SESSION['user']
        || !hash_equals(app_mark($account), (string)($_SESSION['mark'] ?? ''))) {
        unset($_SESSION['user']);
        return null;
    }
    return $account;
}

function app_require_login(): array
{
    $account = app_user();
    if ($account === null) app_redirect('login.php');
    return $account;
}

function app_logout(): void
{
    app_start_session();
    $_SESSION = [];
    app_cookie('', time() - 3600);
    session_destroy();
}

function app_csrf(): string
{
    app_start_session();
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function app_csrf_ok(): bool
{
    return is_string($_POST['csrf'] ?? null) && hash_equals(app_csrf(), $_POST['csrf']);
}

function app_post(string $key): string
{
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
}

/* ---- Failed-try limits ---- */

function app_tries(callable $fn): mixed
{
    return app_mutate('attempts', function (array &$data) use ($fn): mixed {
        $cutoff = time() - 900;
        foreach ($data as $k => $times) {
            $times = array_values(array_filter((array)$times, static fn($t) => is_int($t) && $t > $cutoff));
            if ($times) $data[$k] = $times; else unset($data[$k]);
        }
        return $fn($data);
    });
}

function app_ip_key(): string
{
    return 'ip:' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/**
 * Counts a password try BEFORE the password is checked, so parallel requests cannot slip past.
 * False when this address or the account has too many. A right password gives the tries back.
 */
function app_take_password_try(): bool
{
    return app_tries(function (array &$data): bool {
        $ip = app_ip_key();
        if (count($data[$ip] ?? []) >= APP_IP_LIMIT || count($data['account'] ?? []) >= APP_ACCOUNT_LIMIT) return false;
        $data[$ip][] = time();
        $data['account'][] = time();
        return true;
    });
}

function app_return_password_try(): void
{
    app_tries(function (array &$data): void {
        unset($data[app_ip_key()]);
        if (!empty($data['account'])) array_pop($data['account']);
    });
}

/* ---- Passwords ---- */

function app_password_problem(string $password, string $username): ?string
{
    if (strlen($password) < APP_MIN_PASSWORD) return 'Password must contain at least 12 characters.';
    if (strlen($password) > APP_MAX_PASSWORD_BYTES) return 'Password can be at most 72 bytes (about 70 characters).';

    $lower = strtolower($password);
    if (count(array_unique(str_split($lower))) < 5
        || preg_match('/password|qwerty|letmein|12345|iloveyou|budget/', $lower)
        || (strlen($username) >= 3 && str_contains($lower, strtolower($username)))) {
        return 'That password is too easy to guess. Try a phrase of three or four random words.';
    }
    return null;
}

/* ---- Two-factor (TOTP, RFC 6238: SHA-1, 6 digits, 30 seconds) ---- */

function app_2fa_on(array $account): bool
{
    return is_string($account['totp']['secret'] ?? null) && $account['totp']['secret'] !== '';
}

function app_2fa_new_secret(): string
{
    $out = '';
    for ($i = 0; $i < 32; $i++) $out .= APP_BASE32[random_int(0, 31)];
    return $out;
}

function app_2fa_code(string $secret, int $step): string
{
    $bits = '';
    foreach (str_split($secret) as $char) {
        $value = strpos(APP_BASE32, $char);
        if ($value === false) throw new InvalidArgumentException('Bad two-factor secret.');
        $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
    }
    $key = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) $key .= chr(bindec($chunk));
    }
    $hash = hash_hmac('sha1', pack('J', $step), $key, true);
    $at = ord($hash[19]) & 0x0f;
    $number = unpack('N', substr($hash, $at, 4))[1] & 0x7fffffff;
    return str_pad((string)($number % 1000000), 6, '0', STR_PAD_LEFT);
}

/** The time step $code belongs to (one step of drift either way), or null. Steps up to $after are spent. */
function app_2fa_match(string $secret, string $code, int $after = 0): ?int
{
    $step = intdiv(time(), 30);
    foreach ([$step, $step - 1, $step + 1] as $candidate) {
        if ($candidate > $after && hash_equals(app_2fa_code($secret, $candidate), $code)) return $candidate;
    }
    return null;
}

function app_2fa_clean(string $code): string
{
    return strtolower((string)preg_replace('/[\s-]+/', '', $code));
}

/** Uses up a 6-digit code or a recovery code. 'ok', 'bad' or 'locked'. */
function app_2fa_verify(string $typed): string
{
    $allowed = app_tries(function (array &$data): bool {
        if (count($data['2fa'] ?? []) >= APP_2FA_TRY_LIMIT) return false;
        $data['2fa'][] = time();
        return true;
    });
    if (!$allowed) return 'locked';

    $code = app_2fa_clean($typed);
    $good = app_mutate('account', function (array &$account) use ($code): bool {
        if (!app_2fa_on($account)) return false;
        if (preg_match('/^\d{6}$/D', $code)) {
            $step = app_2fa_match($account['totp']['secret'], $code, (int)($account['totp']['last_step'] ?? 0));
            if ($step === null) return false;
            $account['totp']['last_step'] = $step;
            return true;
        }
        $at = array_search(hash('sha256', $code), $account['totp']['recovery'] ?? [], true);
        if ($at === false) return false;
        array_splice($account['totp']['recovery'], (int)$at, 1);
        return true;
    });

    if ($good) app_tries(function (array &$data): void { unset($data['2fa']); });
    return $good ? 'ok' : 'bad';
}

/** @return array{0: list<string>, 1: list<string>} codes to show once, and their hashes to store */
function app_2fa_new_recovery(): array
{
    $codes = $hashes = [];
    for ($i = 0; $i < 8; $i++) {
        $code = bin2hex(random_bytes(5));
        $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
        $hashes[] = hash('sha256', $code);
    }
    return [$codes, $hashes];
}

/* ---- Page output ---- */

function app_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function app_redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

function app_page(string $title, string $body): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="color-scheme" content="light dark"><meta name="robots" content="noindex, nofollow">'
        . '<title>' . app_h($title) . ' · Budget</title>'
        . '<link rel="icon" type="image/png" href="assets/icon-192.png">'
        . '<link rel="stylesheet" href="assets/budget.css?v=1"></head><body><main class="auth">'
        . $body . '</main></body></html>';
}

function app_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . app_h(app_csrf()) . '">';
}
