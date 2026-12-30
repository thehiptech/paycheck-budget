# Paycheck Budget

A small, self-hosted paycheck planner for one person. Bills run down the side, paychecks run across
the top, and the bottom row shows what is left from each one.

- Every-other-week paychecks, starting from any date you choose
- Bills that repeat every 1, 2 or 3 months, plus one-time expenses
- Tick bills as paid, drag them to another paycheck, or change one month's amount
- Checking-balance tracking
- Light and dark mode; can be added to a phone's home screen
- Password sign-in with optional two-factor codes

Amounts are shown in US dollars.

## Requirements

- PHP 8.3 or newer, with its security updates installed. No database, Composer or other libraries.
  Setup refuses older versions. See [PHP's supported versions](https://www.php.net/supported-versions.php).
- For anything beyond your own computer: a web server with PHP-FPM and HTTPS.

## Try it on your own computer

1. Get the code and go into its folder.
2. Create your account (it asks for your time zone, a username and password, and your payday):

```bash
php bin/setup.php
```

3. Start PHP's built-in server:

```bash
php -S localhost:8000 -t public
```

4. Open http://localhost:8000 in your browser.

Plain HTTP works only at `localhost` on the same computer. The app refuses it from anywhere else.

## Put it on a server

1. Copy the folder somewhere like `/srv/budget`. Point the web server at **`public/` only**.
2. Make the data folder owned by the user PHP runs as, and run setup as that user
   (`www-data` on Debian and Ubuntu):

```bash
sudo install -d -m 700 -o www-data -g www-data /srv/budget/data
```

```bash
sudo -u www-data php /srv/budget/bin/setup.php
```

3. Configure the web server with HTTPS. See [docs/nginx.conf.example](docs/nginx.conf.example).
   With Apache, set `DocumentRoot` to the `public/` folder.

If a proxy or CDN handles HTTPS and talks to PHP over plain HTTP, set `"behind_https_proxy": true`
in `data/config.json`. Do this only if visitors cannot reach PHP except through that proxy.

## Settings

`data/config.json`, created by setup:

| Setting | Meaning | Default |
|---|---|---|
| `timezone` | Decides what "today" is | asked at setup |
| `grace_days` | Days after the due date before a manually paid bill is overdue | 10 |
| `behind_https_proxy` | Trust the proxy's "this was HTTPS" header | false |

The usual paycheck amount and first payday can be changed in the app's menu.
To keep the data somewhere else, set the `BUDGET_DATA` environment variable for both setup and PHP.

## Your data

Everything is in `data/`: your budget, sign-in and sessions, as plain files readable only by the
user running PHP. **They are not encrypted**, so protect the server and its backups.

- Back up `data/budget.json`, `data/config.json` and `data/account.json`.
- Never commit `data/` to Git. It is listed in `.gitignore`.
- Never put `data/` inside `public/`.

Forgot your password or lost your authenticator? Run `php bin/setup.php` again and choose to
replace the sign-in. Your budget is kept.

## Security notes

- One account. There is no sign-up page; the account is created from the command line.
- Passwords are hashed; repeated wrong tries are limited; forms are protected against cross-site requests.
- Budget pages are never cached on the device. Only a "no connection" screen is.
- This has not had an independent security audit. Use it at your own risk.

## Tests

```bash
php tests/budget-test.php
```

```bash
php tests/auth-test.php
```

## License

MIT. See [LICENSE](LICENSE).
