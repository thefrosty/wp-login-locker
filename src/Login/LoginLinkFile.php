<?php

declare(strict_types=1);

namespace TheFrosty\WpLoginLocker\Login;

use TheFrosty\WpLoginLocker\LoginLocker;
use TheFrosty\WpUtilities\Plugin\AbstractHookProvider;
use WP_User;
use function basename;
use function error_log;
use function file_exists;
use function file_put_contents;
use function get_option;
use function glob;
use function implode;
use function is_dir;
use function is_string;
use function preg_match;
use function sprintf;
use function time;
use function trailingslashit;
use function wp_date;
use function wp_delete_file;
use function wp_generate_password;
use function wp_mkdir_p;
use function wp_schedule_single_event;
use function wp_upload_dir;
use const LOCK_EX;
use const PHP_EOL;

/**
 * Class LoginLinkFile
 * When a login link email can't be sent, saves the link to a text file in a protected
 * `wp-content/uploads/login-locker/` folder, so someone with access to the server can still get in.
 * The file is deleted when the link expires: by a single WP-Cron event, and by a sweep of expired
 * files on each new file and on wp-login.php loads (in case cron is late or disabled).
 * @package TheFrosty\WpLoginLocker\Login
 */
class LoginLinkFile extends AbstractHookProvider
{

    public const string DIRECTORY = 'login-locker';
    public const string EXTENSION = '.txt';
    public const string CRON_DELETE = LoginLocker::HOOK_PREFIX . 'login_link_file/delete';

    /** Length of the random part of the file name; it's unguessable even where .htaccess is ignored (nginx). */
    public const int RANDOM_LENGTH = 32;

    /** `{expires}-{random}.txt`, as created by write(). Anything else in the folder is left alone. */
    public const string FILENAME_PATTERN = '/^(\d+)-[A-Za-z0-9]{' . self::RANDOM_LENGTH . '}\.txt$/';

    /** Files that protect the folder: deny web access (Apache 2.4 and 2.2), and no directory listing. */
    public const array PROTECT_FILES = [
        '.htaccess' => '<IfModule mod_authz_core.c>' . PHP_EOL .
            '    Require all denied' . PHP_EOL .
            '</IfModule>' . PHP_EOL .
            '<IfModule !mod_authz_core.c>' . PHP_EOL .
            '    Deny from all' . PHP_EOL .
            '</IfModule>' . PHP_EOL,
        'index.php' => '<?php' . PHP_EOL . '// Silence is golden.' . PHP_EOL,
    ];

    /**
     * Add class hooks.
     */
    public function addHooks(): void
    {
        $this->addAction(self::CRON_DELETE, [$this, 'delete']);
        $this->addAction('login_init', [$this, 'deleteExpired'], 5);
    }

    /**
     * Get the folder the files are saved in.
     * @return string With a trailing slash.
     */
    public static function getDirectory(): string
    {
        return trailingslashit(wp_upload_dir(null, false)['basedir']) . self::DIRECTORY . '/';
    }

    /**
     * Save a login link to a file until it expires.
     * @param WP_User $user
     * @param string $url The login link.
     * @param int $expires Unix timestamp the link expires at; the file is deleted then.
     * @return string|null The file's path, or null when it couldn't be written.
     */
    public function write(WP_User $user, string $url, int $expires): ?string
    {
        $this->deleteExpired();
        $directory = self::getDirectory();
        if (!$this->protectDirectory($directory)) {
            return null;
        }

        $file = $directory . sprintf(
            '%d-%s%s',
            $expires,
            wp_generate_password(self::RANDOM_LENGTH, false),
            self::EXTENSION
        );
        $expires_at = (string)wp_date(get_option('date_format') . ' ' . get_option('time_format'), $expires);
        $content = implode(PHP_EOL, [
            sprintf('Login Locker login link for %s (user ID %d)', $user->user_login, $user->ID),
            '',
            $url,
            '',
            sprintf('The login link email to %s could not be sent.', $user->user_email),
            sprintf('This link works until %s, when this file is deleted.', $expires_at),
            '',
        ]);
        if (file_put_contents($file, $content, LOCK_EX) === false) {
            return null;
        }

        wp_schedule_single_event($expires, self::CRON_DELETE, [basename($file)]);
        // The path only, never the link: logs are often less protected than this folder.
        error_log(
            sprintf(
                'Login Locker: the login link email for %s could not be sent; the link was saved to %s until %s.',
                $user->user_login,
                $file,
                $expires_at
            )
        );

        return $file;
    }

    /**
     * Delete expired files (those whose `{expires}` prefix is in the past).
     */
    public function deleteExpired(): void
    {
        $directory = self::getDirectory();
        if (!is_dir($directory)) {
            return;
        }

        foreach (glob($directory . '*' . self::EXTENSION) ?: [] as $file) {
            if (preg_match(self::FILENAME_PATTERN, basename($file), $matches) === 1 && (int)$matches[1] <= time()) {
                wp_delete_file($file);
            }
        }
    }

    /**
     * WP-Cron: delete a file when its link expires.
     * @param mixed $filename The file's name (not a path); anything not created by write() is ignored.
     */
    protected function delete(mixed $filename): void
    {
        if (is_string($filename) && preg_match(self::FILENAME_PATTERN, $filename) === 1) {
            $file = self::getDirectory() . $filename;
            if (file_exists($file)) {
                wp_delete_file($file);
            }
        }

        $this->deleteExpired();
    }

    /**
     * Create the folder and its protection files.
     * @param string $directory
     * @return bool
     */
    private function protectDirectory(string $directory): bool
    {
        if (!wp_mkdir_p($directory)) {
            return false;
        }

        foreach (self::PROTECT_FILES as $name => $contents) {
            if (!file_exists($directory . $name) && file_put_contents($directory . $name, $contents) === false) {
                return false;
            }
        }

        return true;
    }
}
