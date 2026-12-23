<?php

declare(strict_types=1);

namespace TheFrosty\Tests\WpLoginLocker\Login;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use TheFrosty\Tests\WpLoginLocker\TestCase;
use TheFrosty\WpLoginLocker\Actions\NewUser;
use TheFrosty\WpLoginLocker\Login\LoginLinkFile;
use TheFrosty\WpLoginLocker\Utilities\GeoUtilTrait;
use WP_User;
use function basename;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function method_exists;
use function sprintf;
use function str_repeat;
use function time;
use const HOUR_IN_SECONDS;
use const MINUTE_IN_SECONDS;

/**
 * Class LoginLinkFileTest
 * @package TheFrosty\Tests\WpLoginLocker\Login
 */
#[CoversClass(LoginLinkFile::class)]
#[Group('login')]
#[UsesClass(NewUser::class)]
#[UsesTrait(GeoUtilTrait::class)]
class LoginLinkFileTest extends TestCase
{

    private const string URL = 'https://example.org/wp-login.php?reauth=1&auth_check=1.2.abc';

    private LoginLinkFile $loginLinkFile;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->loginLinkFile = new LoginLinkFile();
        $this->reflection = $this->getReflection($this->loginLinkFile);
        $this->removeFiles();
    }

    #[Override]
    public function tearDown(): void
    {
        $this->removeFiles();
        \wp_clear_scheduled_hook(LoginLinkFile::CRON_DELETE);
        \delete_option(LoginLinkFile::OPTION_DIRECTORY);
        unset($this->loginLinkFile);
        parent::tearDown();
    }

    public function testAddHooks(): void
    {
        $this->assertTrue(method_exists($this->loginLinkFile, 'addHooks'));
        $provider = $this->getMockProvider(LoginLinkFile::class);
        $provider->expects($this->exactly(3))
            ->method(self::METHOD_ADD_FILTER)
            ->willReturn(true);
        /** @var LoginLinkFile $provider */
        $provider->addHooks();
    }

    public function testWriteSavesTheLinkInAProtectedFolder(): void
    {
        $user = $this->createUser();
        $expires = time() + MINUTE_IN_SECONDS;
        $file = $this->loginLinkFile->write($user, self::URL, $expires);

        $this->assertNotNull($file);
        $this->assertFileExists($file);
        $this->assertStringStartsWith(LoginLinkFile::getDirectory(), $file);
        $this->assertMatchesRegularExpression(LoginLinkFile::FILENAME_PATTERN, basename($file));
        $this->assertStringStartsWith($expires . '-', basename($file));

        $contents = (string)file_get_contents($file);
        $this->assertStringContainsString(self::URL, $contents);
        $this->assertStringContainsString($user->user_login, $contents);
        $this->assertStringContainsString($user->user_email, $contents);

        foreach (LoginLinkFile::PROTECT_FILES as $name => $expected) {
            $this->assertSame($expected, file_get_contents(LoginLinkFile::getDirectory() . $name));
        }

        // Deleted when the link expires.
        $this->assertSame($expires, \wp_next_scheduled(LoginLinkFile::CRON_DELETE, [basename($file)]));
    }

    public function testFileNamesAreUnguessable(): void
    {
        $user = $this->createUser();
        $expires = time() + MINUTE_IN_SECONDS;
        $first = $this->loginLinkFile->write($user, self::URL, $expires);
        $second = $this->loginLinkFile->write($user, self::URL, $expires);
        $this->assertNotSame($first, $second);
    }

    public function testDirectoryNameHasAHash(): void
    {
        $name = basename(LoginLinkFile::getDirectory());
        $this->assertMatchesRegularExpression('/^login-locker-[a-f0-9]{32}$/', $name);
        $this->assertMatchesRegularExpression(LoginLinkFile::DIRECTORY_PATTERN, $name);
    }

    public function testLogDoesNotGiveTheFileAway(): void
    {
        $log = (string)\tempnam(\sys_get_temp_dir(), 'login-locker');
        $previous = \ini_set('error_log', $log);
        $file = (string)$this->loginLinkFile->write($this->createUser(), self::URL, time() + MINUTE_IN_SECONDS);
        \ini_set('error_log', (string)$previous);
        $contents = (string)file_get_contents($log);
        \unlink($log);

        $this->assertStringNotContainsString(basename($file), $contents);
        $this->assertStringNotContainsString(basename(LoginLinkFile::getDirectory()), $contents);
        $this->assertSame(1, \preg_match('/saved to (\S+) until/', $contents, $matches));
        $this->assertSame([$file], \glob($matches[1]));
    }

    public function testDeleteOldDirectoriesRunsOnce(): void
    {
        $uploads = \dirname(LoginLinkFile::getDirectory()) . '/';
        $file = (string)$this->loginLinkFile->write($this->createUser(), self::URL, time() + HOUR_IN_SECONDS);
        $folders = [LoginLinkFile::DIRECTORY, LoginLinkFile::DIRECTORY . '-' . str_repeat('0', 32)];
        \delete_option(LoginLinkFile::OPTION_DIRECTORY);
        foreach ($folders as $folder) {
            $this->createOldDirectory($uploads . $folder . '/');
        }

        $this->loginLinkFile->deleteOldDirectories();
        foreach ($folders as $folder) {
            $this->assertFalse(\is_dir($uploads . $folder));
        }
        $this->assertFileExists($file);

        // Once: a folder that shows up later isn't touched.
        $this->createOldDirectory($uploads . LoginLinkFile::DIRECTORY . '/');
        $this->loginLinkFile->deleteOldDirectories();
        $this->assertTrue(\is_dir($uploads . LoginLinkFile::DIRECTORY));

        \delete_option(LoginLinkFile::OPTION_DIRECTORY);
        $this->loginLinkFile->deleteOldDirectories();
        $this->assertFalse(\is_dir($uploads . LoginLinkFile::DIRECTORY));
    }

    public function testDeleteOldDirectoriesKeepsOtherFiles(): void
    {
        $uploads = \dirname(LoginLinkFile::getDirectory()) . '/';
        $old = $uploads . LoginLinkFile::DIRECTORY . '/';
        $similar = $uploads . LoginLinkFile::DIRECTORY . '-photos/';
        $link = $this->createOldDirectory($old);
        \wp_mkdir_p($similar);
        file_put_contents($old . 'mine.pdf', 'x');

        $this->loginLinkFile->deleteOldDirectories();
        $this->assertFileDoesNotExist($link);
        $this->assertFileExists($old . 'mine.pdf');
        $this->assertFileExists($old . '.htaccess');
        $this->assertTrue(\is_dir($similar));

        \rmdir($similar);
        \unlink($old . 'mine.pdf');
        \delete_option(LoginLinkFile::OPTION_DIRECTORY);
        $this->loginLinkFile->deleteOldDirectories();
        $this->assertFalse(\is_dir($old));
    }

    public function testDeleteRemovesTheFile(): void
    {
        $file = (string)$this->loginLinkFile->write($this->createUser(), self::URL, time() + MINUTE_IN_SECONDS);
        $this->reflection->getMethod('delete')->invoke($this->loginLinkFile, basename($file));
        $this->assertFileDoesNotExist($file);
    }

    public function testDeleteOnlyAcceptsItsOwnFileNames(): void
    {
        $directory = LoginLinkFile::getDirectory();
        $this->loginLinkFile->write($this->createUser(), self::URL, time() + MINUTE_IN_SECONDS);
        $delete = $this->reflection->getMethod('delete');
        foreach (['index.php', '.htaccess', '../index.php', '../' . basename($directory), null, ['x']] as $name) {
            $delete->invoke($this->loginLinkFile, $name);
        }
        foreach (LoginLinkFile::PROTECT_FILES as $name => $contents) {
            $this->assertFileExists($directory . $name);
        }
    }

    public function testDeleteExpiredOnlyRemovesExpiredLinkFiles(): void
    {
        $user = $this->createUser();
        $current = (string)$this->loginLinkFile->write($user, self::URL, time() + HOUR_IN_SECONDS);
        $expired = LoginLinkFile::getDirectory() . sprintf(
            '%d-%s%s',
            time() - 1,
            str_repeat('a', LoginLinkFile::RANDOM_LENGTH),
            LoginLinkFile::EXTENSION
        );
        $other = LoginLinkFile::getDirectory() . '1-not-a-login-link' . LoginLinkFile::EXTENSION;
        file_put_contents($expired, self::URL);
        file_put_contents($other, self::URL);

        $this->loginLinkFile->deleteExpired();
        $this->assertFileDoesNotExist($expired);
        $this->assertFileExists($current);
        $this->assertFileExists($other);
    }

    public function testDeleteExpiredWithoutTheFolder(): void
    {
        $this->assertFalse(\is_dir(LoginLinkFile::getDirectory()));
        $this->loginLinkFile->deleteExpired();
        $this->assertFalse(\is_dir(LoginLinkFile::getDirectory()));
    }

    /**
     * Create a folder like the ones older versions used, with an unexpired link in it.
     * @param string $directory
     * @return string The link's file.
     */
    private function createOldDirectory(string $directory): string
    {
        \wp_mkdir_p($directory);
        foreach (LoginLinkFile::PROTECT_FILES as $name => $contents) {
            file_put_contents($directory . $name, $contents);
        }
        $file = $directory . sprintf(
            '%d-%s%s',
            time() + HOUR_IN_SECONDS,
            str_repeat('b', LoginLinkFile::RANDOM_LENGTH),
            LoginLinkFile::EXTENSION
        );
        file_put_contents($file, self::URL);

        return $file;
    }

    /**
     * @return WP_User
     */
    private function createUser(): WP_User
    {
        return self::factory()->user->create_and_get();
    }

    /**
     * Remove the folder and everything in it.
     */
    private function removeFiles(): void
    {
        $directory = LoginLinkFile::getDirectory();
        foreach (\is_dir($directory) ? (\scandir($directory) ?: []) : [] as $name) {
            if (\is_file($directory . $name)) {
                \unlink($directory . $name);
            }
        }
        if (\is_dir($directory)) {
            \rmdir($directory);
        }
        $this->assertFalse(file_exists($directory));
    }
}
