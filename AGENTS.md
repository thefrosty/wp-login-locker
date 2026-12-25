# AGENTS.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Package Overview

WordPress Login Locker is a plugin that disables direct access to `/wp-login.php` and provides user email notifications
based on login actions. It uses a plugin architecture pattern with the `TheFrosty\WpUtilities` framework.

## Development Commands

```bash
# Run all tests (PHP_CodeSniffer + PHPUnit)
composer tests

# Run PHP_CodeSniffer only
composer phpcs

# Run PHP Code Beautifier and Fixer only
composer phpcs:fix

# Run PHPUnit only
composer phpunit

# Run PHPUnit with HTML coverage report
composer phpunit:coverage

# Run Rector on tests (use "--dry-run" flag to validate and test first)
vendor/bin/rector process tests/
```

## Architecture Overview

### Entry Point

- `wp-login-locker.php` - Main plugin file that bootstraps the plugin using `PluginFactory`
- All plugins/actions are registered via `$plugin->add()` and `$plugin->addOnHook()`
- The container gets wp-utilities' `DefaultServiceProvider` (the current request as `DefaultServiceProvider::REQUEST`, and a shared `View`)

### Plugin Components (registered in wp-login-locker.php)

| Component                              | Path                                           | Purpose                                                                                     |
|----------------------------------------|------------------------------------------------|---------------------------------------------------------------------------------------------|
| `Actions\Login`                        | `src/Actions/Login.php`                        | Handles `wp_login` hook - sends email notifications, updates user meta (IP, timestamp)      |
| `Actions\Logout`                       | `src/Actions/Logout.php`                       | Secure logout via admin bar                                                                 |
| `Actions\NewUser`                      | `src/Actions/NewUser.php`                      | Handles `user_register` hook - initializes user meta                                        |
| `Login\WpLogin`                        | `src/Login/WpLogin.php`                        | Core authentication - validates auth cookies, blocks unauthorized access to `/wp-login.php` |
| `Login\Login`                          | `src/Login/Login.php`                          | Customizes login page styling (logo, header)                                                |
| `Settings`                             | `src/Settings/Settings.php`                    | Plugin settings page (general, Free IP API, login, email settings)                          |
| `Admin\Menu`                           | `src/Admin/Menu.php`                           | Admin bar menu with secure logout link                                                      |
| `UserProfile\EmailNotificationSetting` | `src/UserProfile/EmailNotificationSetting.php` | User profile page email notification toggle                                                 |
| `UserProfile\LastLogin`                | `src/UserProfile/LastLogin.php`                | Displays last login info in user profile                                                    |
| `WpMail\WpMail`                        | `src/WpMail/WpMail.php`                        | Email template builder and sender                                                           |
| `Utilities\GeoUtilTrait`               | `src/Utilities/GeoUtilTrait.php`               | Gets the client IP via wp-utilities `getIpAddress()` (REMOTE_ADDR, trusted proxies only)    |
| `Utilities\UserMetaCleanup`            | `src/Utilities/UserMetaCleanup.php`            | Cron job to limit stored login history (max 10)                                             |
| `Login\LoginLink`                      | `src/Login/LoginLink.php`                      | Emails signed login links ("Email me a login link" form), rate limited per IP/user          |
| `Cli\LoginLinkCommand`                 | `src/Cli/LoginLinkCommand.php`                 | `wp login-locker link <user> [--send]` WP-CLI command                                       |
| `Utilities\SignedToken`                | `src/Utilities/SignedToken.php`                | HMAC-signed, expiring, user-bound tokens for login links and cookies                        |

### Key Constants (`src/LoginLocker.php`)

- `HOOK_PREFIX = 'login_locker/'`
- `META_PREFIX = 'login_locker_'`
- `LAST_LOGIN_IP_META_KEY`, `LAST_LOGIN_TIME_META_KEY` - User meta keys
- `USER_EMAIL_META_KEY` - Email notification preference

### Authentication Flow

1. User visits `/wp-login.php`
2. `WpLogin::loginAuthCheck()` validates:
    - Auth cookie
    - `auth_check` GET parameter: a `SignedToken` login link (sent in new login emails, by the
      "Email me a login link" form, or from `wp login-locker link <user>`). Form and WP-CLI links are valid for
      15 minutes (`LoginLink::FILTER_LINK_TTL`), new login email links for 7 days
    - Logout nonce verification
3. If no valid auth: returns 403 Forbidden with the locked page and its "Email me a login link" form
4. If valid: allows login and sets the auth cookie for the "Cookie Expiration" number and unit settings (default 1 year)

### Settings Storage

Uses `dwnload/wp-settings-api` with four setting groups:

- `login_locker_general_settings` (cookie expiration number and unit, allow lost password, lost password timeout)
- `login_locker_free_ip_api_settings` (look up login location, FreeIPAPI paid plan API key)
- `login_locker_login_settings` (custom logo)
- `login_locker_email_settings` (email templates, disable emails toggle)

## Testing

Unit tests in `tests/unit/` use `WP_UnitTestCase` with the `TheFrosty\Tests\WpLoginLocker\TestCase` base class.

Test structure mirrors `src/`:

- `tests/unit/Actions/`
- `tests/unit/Login/`
- `tests/unit/Settings/`
- `tests/unit/UserProfile/`
- `tests/unit/Utilities/`

Run tests with:

```bash
composer phpunit
```

Make sure docker is running, and has a database container like "mysql:8.4", or "mariadb:11.5". To check running
containers use the command `docker ps`. If no database is running, run the following command: 
`docker run --restart unless-stopped -p 3306:3306 -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=wordpress_test mysql:8.4 --mysql-native-password=ON`

## Coding Standards

- PHP 8.4+ with strict types
- PSR-12 formatting
- WordPress coding standards (via WPCS)
- Slevomat coding standards (additional rules)
- Rules come from the shared `TheFrostyCodingStandard` ([thefrosty/coding-standard](https://github.com/thefrosty/coding-standard)); `phpcs-ruleset.xml` only sets this project's files, PHP and WordPress versions and text domain
- Run `composer phpcs` to validate
- Run `composer phpcs:fix` to auto resolve phpcs issues with phpcbf command.

## Dependencies

- `thefrosty/wp-utilities` - Plugin framework
- `dwnload/wp-settings-api` - Settings API
- `symfony/http-foundation` - Request/Response objects (required through `thefrosty/wp-utilities`)

## Key File Locations

- Main plugin file: `wp-login-locker.php`
- Settings page: `wp-admin/options-general.php?page=login-locker-settings` (Settings → Login Locker)
- User profile: `wp-admin/profile.php#login-locker-settings`
- Email templates: `templates/email/`
- Login templates: `templates/login/`

## GitHub Workflows

- `main.yml` - CI tests (PHP_CodeSniffer, PHPUnit, Codecov coverage)
- `publish.yml` - Releases a version when its release branch is merged, with wp-utilities-dev's `publish-plugin`, `create-release` and `edd-release` actions
- `security.yml` - PHP security checker
- `typos.yml` - Typos check

## Release Process

Set the version in the plugin's header on a branch named `release/<version>`, and merge its pull request. `publish.yml`
then does the rest:

1. Build `wp-login-locker.zip`: the files in Git without the `export-ignore`d ones in `.gitattributes`, and the production
   Composer dependencies, in a `wp-login-locker` directory
2. Check that the branch's version is the `Version` in the plugin's header
3. Publish the GitHub release and its tag, with generated notes, the zip and a `wp-login-locker-<version>.zip`
   copy for Git Updater
4. Update the download on the store

The tag gets a `v`, like the earlier ones. A version with letters, such as `1.2.3-RC1`, is a pre-release and doesn't go to the store. A release can
also be published by hand: then its tag has to be the version in the header.
