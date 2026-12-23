# WordPress Login Locker

![Login Locker](.github/wp-login-locker.jpg?raw=true "WordPress Login Locker")

[![PHP from Packagist](https://img.shields.io/packagist/php-v/thefrosty/wp-login-locker.svg)]()
[![Latest Stable Version](https://img.shields.io/packagist/v/thefrosty/wp-login-locker.svg)](https://packagist.org/packages/thefrosty/wp-login-locker)
[![Total Downloads](https://img.shields.io/packagist/dt/thefrosty/wp-login-locker.svg)](https://packagist.org/packages/thefrosty/wp-login-locker)
[![License](https://img.shields.io/packagist/l/thefrosty/wp-login-locker.svg)](https://packagist.org/thefrosty/wp-login-locker)
![Build Status](https://github.com/thefrosty/wp-login-locker/actions/workflows/main.yml/badge.svg)
[![codecov](https://codecov.io/gh/thefrosty/wp-login-locker/branch/develop/graph/badge.svg)](https://codecov.io/gh/thefrosty/wp-login-locker)

Login Locker blocks direct access to `/wp-login.php` and emails users when their account is logged into from a new
IP address. Bots and anyone else without a valid key only ever see a locked page, while your users get in with a
signed login link.

- [Requirements](#requirements)
- [Installation](#installation)
- [How it works](#how-it-works)
- [Getting into wp-login.php](#getting-into-wp-loginphp)
- [Settings](#settings)
- [New login notifications](#new-login-notifications)
- [Login location (Free IP API)](#login-location-free-ip-api)
- [User profile and Users list](#user-profile-and-users-list)
- [Proxies and the client IP](#proxies-and-the-client-ip)
- [WP-CLI](#wp-cli)
- [Actions](#actions)
- [Filters](#filters)
- [How to use actions and filters](#how-to-use-actions-and-filters)

## Requirements

- PHP 8.4+
- WordPress 6.8+

## Installation

**Release ZIP:** download `wp-login-locker.zip` from the
[latest release](https://github.com/thefrosty/wp-login-locker/releases/latest), upload it in **Plugins → Add New →
Upload Plugin**, then activate it. The plugin checks GitHub releases for updates itself, and also works with
[Git Updater](https://git-updater.com/).

**Composer:**

```shell
composer require thefrosty/wp-login-locker:^3.0
```

When you activate the plugin, the admin who activates it gets a Login Locker cookie, so you aren't locked out of
wp-login.php.

## How it works

1. Every request to `/wp-login.php` is checked for a valid, signed Login Locker cookie or login link.
2. Without one, the visitor gets a `403 Forbidden` locked page ("Login without a key has been disabled.") with an
   **Email me a login link** form, instead of the login form.
3. With one, the normal login form loads and the browser gets (or keeps) a Login Locker cookie, so wp-login.php stays
   unlocked in that browser for the **Cookie Expiration** setting (default 1 year).

Login links and cookies are HMAC-signed with your site's `AUTH_KEY`/`AUTH_SALT` (`wp_salt('auth')`), tied to one user,
and expire. Changing a user's email address or password invalidates their outstanding links and cookies.

## Getting into wp-login.php

To get a login link:

- **Email me a login link:** enter your username or email address on the locked wp-login.php page, and a link is
  emailed to the address on that account. The link is valid for 15 minutes (filterable with
  `login_locker/login_link_ttl`, in seconds).
  - Requests are rate limited to 5 per IP address every 15 minutes and 1 email per user every 5 minutes.
  - The page shows the same "If that account exists…" message whether or not the account exists, so it can't be used
    to find accounts.
  - The browser also remembers the request for 5 minutes (in `localStorage`) and hides the form until then; it's
    cleared once wp-login.php unlocks.
- **New login emails:** each [new login notification](#new-login-notifications) includes a login link, valid for
  7 days.
- **WP-CLI:** `wp login-locker link <user>` prints (or emails) a 15 minute link. See [WP-CLI](#wp-cli).

**When the email can't be sent:** if a requested login link email fails (from the form or `wp login-locker link
--send`), the link is saved to `wp-content/uploads/login-locker-{hash}/{expires}-{random}.txt` instead of being
lost, so someone with access to the server can still get in. The file is deleted when the link expires, by WP-Cron and
by a sweep of expired files on wp-login.php loads. The PHP error log says where to look, with `*` in place of the hash
and the random part, so a public log doesn't give the file away. That path works in a shell: `cat {path}`.

The folder gets an `.htaccess` denying web access and an empty `index.php`. Its name has a hash that's different for
each site, and file names have 32 random characters, so they can't be guessed where `.htaccess` is ignored (e.g.
nginx), but you can also block the folder in your server config:

```nginx
location ~* /wp-content/uploads/login-locker {
    deny all;
}
```

Before 3.1.3 the folder was `login-locker/`, without a hash. The plugin removes it once after updating. If you blocked
it in your server config, drop the slash at the end of the rule, as above, so it matches the new name.

**Secure Log Out:** in wp-admin, the admin bar's account menu gets a **Secure Log Out** link. It logs you out *and*
removes the Login Locker cookie, so wp-login.php is locked again in that browser until you use a new login link.

**Lost passwords:** by default WordPress's "Lost your password?" form is locked too. Turn on **Allow lost password?**
to show a form on `wp-login.php?action=lostpassword` instead. Entering a registered email address sends
WordPress's usual password reset email and unlocks wp-login.php in that browser for the **Timeout** setting's
minutes, so the reset link works.

## Settings

**Settings → Login Locker** (`wp-admin/options-general.php?page=login-locker-settings`).

### General Settings

| Setting | Default | Description |
|---|---|---|
| Allow lost password? | Off | Show a lost password form on `wp-login.php?action=lostpassword` (see above). |
| Cookie Expiration | `1` | How long a login link (or activation) keeps wp-login.php unlocked in that browser. 1–365. |
| Cookie Expiration Unit | Year(s) | Day(s), Week(s), Month(s) or Year(s), for **Cookie Expiration**. |
| Timeout | `1` | Minutes wp-login.php stays unlocked after a lost password request. |

### Free IP API Settings

| Setting | Default | Description |
|---|---|---|
| Look up login location? | Off | Add the approximate location to new login emails. See [Login location](#login-location-free-ip-api). |
| Free IP API Key | Empty | A [Free IP API](https://freeipapi.com/) paid plan API key (needs an [active subscription](https://freeipapi.com/docs/app/subscription)). |

### Login Settings

| Setting | Default | Description |
|---|---|---|
| Login Logo | Empty | Replaces the WordPress logo on wp-login.php. |

Once the login settings are saved, on a single site the login logo also links to your home page, with your site's
tagline as its text.

### Email Settings

| Setting | Default | Description |
|---|---|---|
| Pre Text | "Someone has just logged into your %1$s account." | Preview text (shown by email clients next to the subject). `%1$s` is the site name. |
| Disable all emails | Off | Turns off new login notifications. This also stops recording login IPs and times, and the `login_locker/wp_login` action. |
| Message | See below | The new login notification text. |
| Background Color | `#222222` | Email background color. |
| Full Bleed Color | `#709f2b` | Full bleed background section color. |
| Email Header | Empty | Header image, suggested size 200×50. |
| Hero Image | Empty | Full width hero image, suggested size 1200×600. |

The settings page also has a **Send Test Email** button, which sends you the new login notification.

## New login notifications

When a user logs in from a different IP address than their last recorded one (their registration IP counts), they get
an email with:

- the user agent and IP address of the login
- its approximate location, when [Look up login location?](#login-location-free-ip-api) is on
- a [login link](#getting-into-wp-loginphp) valid for 7 days

No email is sent when there's no IP on record for the user yet, when the user has turned notifications off on their
profile, or when **Disable all emails** is on.

The **Message** setting can use these placeholders:

| Placeholder | Value |
|---|---|
| `%1$s` | User's first name or display name |
| `%2$s` | User agent |
| `%3$s` | IP address |
| `%4$s` | Login URL (a signed login link) |
| `%5$s` | Site name |
| `%6$s` | Site (admin) email |
| `%7$s` | Approximate location line (empty unless **Look up login location?** is on and a location is found) |

Emails are HTML by default: line breaks become paragraphs and URLs become links. Use the
[email filters](#filters) to change the sender, template or content.

## Login location (Free IP API)

With **Look up login location?** on, new login emails get a line like
`Location: Sydney, New South Wales, Australia`, with `(proxy/VPN)` added when [Free IP API](https://freeipapi.com/)
flags the address. The login IP address is sent to freeipapi.com, so mention it in your privacy policy.

To stay within the free API's limits, the plugin:

- only looks up an IP when a notification is actually being sent, and never private or reserved addresses
- caches each IP's location for a week (`login_locker/ip_location/cache_ttl`), and "not found" for an hour
  (`login_locker/ip_location/not_found_ttl`)
- allows at most 5 requests per 10 seconds and 30 per minute, half the free limits
  (`login_locker/ip_location/rate_limits`)
- stops all lookups for at least a minute after a rate limit or error (`login_locker/ip_location/cooldown`), or for
  the API's `Retry-After` time

With a **Free IP API Key**, requests go to the paid API (`https://us.freeipapi.com/api/`, change it with
`login_locker/ip_location/paid_base_url`) and aren't rate limited.

## User profile and Users list

- **Profile → Login Locker Settings:** each user can **Disable login notifications**, and sees their current and
  previous login IP and time.
- **Users → All Users:** a sortable **Last Login** column, for users who can `list_users`.
- The last 10 login IPs and times are kept per user.
- **Multisite:** `wp-signup.php` redirects to the network home page, and POST requests to it are refused.

## Proxies and the client IP

Login Locker uses the connection's IP address (`REMOTE_ADDR`) and ignores headers like `X-Forwarded-For`, which
anyone can fake. Behind a reverse proxy, load balancer or CDN (e.g. Cloudflare), tell
[wp-utilities](https://github.com/thefrosty/wp-utilities) which proxies to trust, or every login is recorded with the
proxy's IP:

```php
// Proxy IP addresses or CIDR ranges.
add_filter('thefrosty/wp_utilities/trusted_proxies', static fn(): array => ['10.0.0.0/8']);
// The header your proxy sets with the client IP. Default: HTTP_X_FORWARDED_FOR.
add_filter('thefrosty/wp_utilities/trusted_proxy_header', static fn(): string => 'HTTP_CF_CONNECTING_IP');
```

## WP-CLI

### `wp login-locker link`

Gets a signed login link that unlocks wp-login.php for a user, for example to recover access when email isn't
working.

```shell
wp login-locker link <user> [--send] [--porcelain]
```

| Argument | Description |
|---|---|
| `<user>` | The user ID, username or email address. |
| `--send` | Email the link to the user instead of printing it. |
| `--porcelain` | Only output the link (no "valid until" message). |

The link is valid for 15 minutes (`login_locker/login_link_ttl`). The command exits with an error if the user isn't
found or the email can't be sent. If `--send` fails, the error shows the
[file the link was saved to](#getting-into-wp-loginphp).

```shell
# Print a login link for the "admin" user.
$ wp login-locker link admin
https://example.com/wp-login.php?reauth=1&auth_check=1.1765223100.5f2c…
Success: Login link for admin, valid until December 8, 2026 8:30 pm.

# Email a login link to a user.
$ wp login-locker link admin@example.com --send
Success: Login link emailed to admin@example.com.

# Only the link, e.g. to open it.
$ open "$(wp login-locker link 1 --porcelain)"
```

## Actions

| Action | Arguments | Fires |
|---|---|---|
| `login_locker/wp_login` | `string\|null $current_ip`, `array $last_login_ips`, `mixed $user_notification` | On each login (unless **Disable all emails** is on), before the login IP and time are saved. `$current_ip` is `null` when it can't be determined. |
| `login_locker/user_profile/extra_fields` | `WP_User\|null $user` | In the profile's Login Locker Settings section, to add your own fields. |
| `login_locker/email_send_before` | `WpMail $wp_mail` | Before an email is sent. |
| `login_locker/email_send_after` | `WpMail $wp_mail`, `bool $sent` | After an email is sent. |
| `login_locker/email_header` | `WpMail $wp_mail` | After the HTML email header is rendered. |
| `login_locker/email_body` | `WpMail $wp_mail` | After the HTML email body is rendered. |
| `login_locker/email_footer` | `WpMail $wp_mail` | After the HTML email footer is rendered. |

## Filters

### Access and login links

| Filter | Arguments | Default | Description |
|---|---|---|---|
| `login_locker/login_link_ttl` | `int $ttl`, `WP_User $user` | `900` | Seconds a requested ("Email me a login link" and WP-CLI) login link is valid. |
| `login_locker/auth_check_link_ttl` | `string $ttl`, `WP_User $user` | `'+7 days'` | How long new login email links are valid, as a relative `strtotime()` string. |
| `login_locker/accept_legacy_cookie` | `bool $accept` | `true` | Accept (and upgrade) access cookies from Login Locker 2.x. Return `false` to require a new login link. |
| `login_locker/wp-login/message` | `string $message` | | The (escaped) message on the locked and lost password pages. |

### Login location

| Filter | Arguments | Default | Description |
|---|---|---|---|
| `login_locker/ip_location/cache_ttl` | `int $seconds` | `WEEK_IN_SECONDS` | How long a found location is cached. |
| `login_locker/ip_location/not_found_ttl` | `int $seconds` | `HOUR_IN_SECONDS` | How long "not found" is cached. |
| `login_locker/ip_location/cooldown` | `int $seconds` | `MINUTE_IN_SECONDS` | Minimum pause after a rate limit or error. |
| `login_locker/ip_location/rate_limits` | `array<int, int> $limits` | `[10 => 5, 60 => 30]` | `{window seconds} => {max requests}`. `[]` (no limits) with an API key. |
| `login_locker/ip_location/paid_base_url` | `string $url` | `'https://us.freeipapi.com/api/'` | The paid API's base URL (e.g. another region). |

### Email

All email filters except `email_template`, `email_heading`, `email_template_wpautop` and `log_email_errors` also get
the `WpMail $wp_mail` instance as their last argument.

| Filter | Arguments | Default | Description |
|---|---|---|---|
| `login_locker/email_from_name` | `string $name` | Site name | Sender name. |
| `login_locker/email_from_address` | `string $address` | Site (network) admin email | Sender address. |
| `login_locker/email_default_content_type` | `string $type` | `'text/html'` | Content type for HTML emails. |
| `login_locker/email_content_type` | `string $type` | | Final content type. |
| `login_locker/email_headers` | `string $headers` | From, Reply-To and Content-Type | Email headers. |
| `login_locker/email_template` | `string $template` | `'default'` | `'none'` sends plain text emails. |
| `login_locker/email_heading` | `string $heading` | `''` | Heading text. |
| `login_locker/email_message` | `string $message` | | The final message. |
| `login_locker/email_attachments` | `string\|array $attachments` | `''` | Attachments, as accepted by `wp_mail()`. |
| `login_locker/email_template_wpautop` | `bool $wpautop` | `true` | Turn line breaks into paragraphs and URLs into links. |
| `login_locker/log_email_errors` | `bool $log`, `string\|array $to`, `string $subject`, `string $message` | `true` | Log failed sends with `error_log()`. |

### Client IP (wp-utilities)

| Filter | Arguments | Default | Description |
|---|---|---|---|
| `thefrosty/wp_utilities/trusted_proxies` | `array $proxies` | `[]` | Proxy IP addresses or CIDR ranges to trust. See [Proxies](#proxies-and-the-client-ip). |
| `thefrosty/wp_utilities/trusted_proxy_header` | `string $header` | `'HTTP_X_FORWARDED_FOR'` | The `$_SERVER` key holding the client IP. |

## How to use actions and filters

Add them in a must-use plugin (`wp-content/mu-plugins/`) or your theme's `functions.php`. The `LoginLocker`,
`LoginLink` and `WpLogin` class constants hold the hook names, so you don't have to type them:

```php
use TheFrosty\WpLoginLocker\Login\LoginLink;
use TheFrosty\WpLoginLocker\Login\WpLogin;
use TheFrosty\WpLoginLocker\LoginLocker;

// Requested login links are valid for 30 minutes.
add_filter(LoginLink::FILTER_LINK_TTL, static fn(): int => 30 * MINUTE_IN_SECONDS);

// New login email links are valid for 1 day.
add_filter(WpLogin::FILTER_AUTH_CHECK_LINK_TTL, static fn(): string => '+1 day');

// Send notifications from a no-reply address.
add_filter(LoginLocker::HOOK_PREFIX . 'email_from_address', static fn(): string => 'no-reply@example.com');

// Log every login.
add_action(
    LoginLocker::HOOK_PREFIX . 'wp_login',
    static function (?string $current_ip, array $last_login_ips): void {
        error_log(sprintf('Login from %s (previous: %s)', $current_ip ?? 'unknown', end($last_login_ips) ?: 'none'));
    },
    10,
    2
);
```
