<?php

declare(strict_types=1);

namespace TheFrosty\Tests\WpLoginLocker\Login;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use ReflectionClass;
use ReflectionException;
use Symfony\Component\HttpFoundation\Request;
use TheFrosty\Tests\WpLoginLocker\TestCase;
use TheFrosty\WpLoginLocker\Actions\NewUser;
use TheFrosty\WpLoginLocker\Login\LoginLink;
use TheFrosty\WpLoginLocker\Login\WpLogin;
use TheFrosty\WpLoginLocker\LoginLocker;
use TheFrosty\WpLoginLocker\Settings\Settings;
use TheFrosty\WpLoginLocker\Utilities\SignedToken;
use TheFrosty\WpLoginLocker\WpMail\WpMail;
use TheFrosty\WpUtilities\Api\Hash;
use Throwable;
use WPDieException;
use WP_User;
use function method_exists;
use function ob_get_clean;
use function ob_get_level;

/**
 * Class WpLoginTest
 * @package TheFrosty\Tests\WpLoginLocker\Actions
 */
#[CoversClass(NewUser::class)]
#[CoversClass(WpLogin::class)]
#[Group('login')]
#[UsesClass(LoginLink::class)]
#[UsesClass(SignedToken::class)]
#[UsesClass(WpMail::class)]
class WpLoginTest extends TestCase
{

    private WpLogin $wpLogin;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->wpLogin = new WpLogin();
        $this->wpLogin->setPlugin($this->plugin);
        $this->wpLogin->setRequest(Request::createFromGlobals());
        $this->reflection = $this->getReflection($this->wpLogin);
    }

    #[Override]
    public function tearDown(): void
    {
        unset($this->wpLogin);
        parent::tearDown();
    }

    /**
     * Test new Login().
     */
    public function testConstructor(): void
    {
        // Exclude constants inherited from the wp-utilities Hash trait (v4 adds its own).
        $constants = \array_diff_key(
            $this->reflection->getConstants(),
            new ReflectionClass(Hash::class)->getConstants()
        );
        $this->assertIsArray($constants);
        $this->assertCount(9, $constants);
    }

    /**
     * Test addHooks().
     */
    public function testAddHooks(): void
    {
        $this->assertTrue(method_exists($this->wpLogin, 'addHooks'));
        $provider = $this->getMockProvider(WpLogin::class);
        $provider->expects($this->exactly(4))
            ->method(self::METHOD_ADD_FILTER)
            ->willReturn(true);
        /** @var WpLogin $provider */
        $provider->addHooks();
    }

    /**
     * Test activate().
     */
    public function testActivateNoUser(): void
    {
        $this->assertTrue(method_exists($this->wpLogin, 'activate'));
        try {
            $activate = $this->reflection->getMethod('activate');
            \do_action('activate_' . $this->wpLogin->getPlugin()->getFile(), $activate->invoke($this->wpLogin));
            $this->assertNull($activate->invoke($this->wpLogin));
        } catch (ReflectionException) {
        }
    }

    /**
     * Test activate().
     */
    public function testActivate(): void
    {
        $this->assertTrue(method_exists($this->wpLogin, 'activate'));
        try {
            $user_id = self::factory()->user->create();
            \wp_set_current_user($user_id);
            $activate = $this->reflection->getMethod('activate');
            \do_action('activate_' . $this->wpLogin->getPlugin()->getFile(), $activate->invoke($this->wpLogin));
            $this->assertNull($activate->invoke($this->wpLogin));
            $actual = \get_user_meta($user_id, LoginLocker::LAST_LOGIN_IP_META_KEY, true);
            $this->assertNotEmpty($actual);
            \delete_user_meta($user_id, LoginLocker::LAST_LOGIN_IP_META_KEY);
        } catch (ReflectionException) {
        }
    }

    /**
     * Test loginAuthCheck(). With logout action
     */
    public function testLoginAuthCheckWithLogoutAction(): void
    {
        $this->assertTrue(method_exists($this->wpLogin, 'loginAuthCheck'));
        try {
            $this->wpLogin->getRequest()->query->set('action', 'logout');
            $this->wpLogin->getRequest()->query->set('_wpnonce', \wp_create_nonce('log-out'));
            $loginAuthCheck = $this->reflection->getMethod('loginAuthCheck');
            $this->assertNull($loginAuthCheck->invoke($this->wpLogin));
            $this->assertEquals(0, \did_action('wp_verify_nonce_failed'));
            $this->wpLogin->getRequest()->query->remove('action');
            $this->wpLogin->getRequest()->query->remove('_wpnonce');
        } catch (ReflectionException) {
        }
    }

    /**
     * Test loginAuthCheck(). With auth check query key
     */
    public function testLoginAuthCheckWithAuthKey(): void
    {
        $this->assertTrue(method_exists($this->wpLogin, 'loginAuthCheck'));
        try {
            $user = self::factory()->user->create_and_get();
            \parse_str((string)\parse_url(WpLogin::getAuthCheckUrl($user), \PHP_URL_QUERY), $args);
            $this->assertArrayHasKey(WpLogin::AUTH_CHECK_KEY, $args);
            $this->wpLogin->getRequest()->query->set(WpLogin::AUTH_CHECK_KEY, $args[WpLogin::AUTH_CHECK_KEY]);
            $loginAuthCheck = $this->reflection->getMethod('loginAuthCheck');
            $this->assertNull($loginAuthCheck->invoke($this->wpLogin));
            $this->wpLogin->getRequest()->query->remove(WpLogin::AUTH_CHECK_KEY);
        } catch (ReflectionException) {
        }
    }

    /**
     * Test loginAuthCheck(). A plain username/email in the auth check key must NOT grant access.
     */
    public function testLoginAuthCheckRejectsPlainUsername(): void
    {
        $user = self::factory()->user->create_and_get();
        foreach ([$user->user_login, $user->user_email] as $value) {
            $this->wpLogin->getRequest()->query->set(WpLogin::AUTH_CHECK_KEY, $value);
            $loginAuthCheck = $this->reflection->getMethod('loginAuthCheck');
            try {
                $loginAuthCheck->invoke($this->wpLogin);
                $this->fail('Expected the no-auth login page to terminate the request.');
            } catch (Throwable $exception) {
                $this->assertInstanceOf(WPDieException::class, $exception);
                if (ob_get_level()) {
                    ob_get_clean();
                }
            }
            $this->wpLogin->getRequest()->query->remove(WpLogin::AUTH_CHECK_KEY);
        }
    }

    /**
     * Test loginAuthCheck(). With saved cookie
     */
    public function testLoginAuthCheckWithCookie(): void
    {
        $this->assertTrue(method_exists($this->wpLogin, 'loginAuthCheck'));
        try {
            $user = self::factory()->user->create_and_get();
            $this->wpLogin->getRequest()->cookies->set(
                WpLogin::COOKIE_NAME,
                SignedToken::create($user, WpLogin::COOKIE_NAME, \time() + 60)
            );
            $loginAuthCheck = $this->reflection->getMethod('loginAuthCheck');
            $this->assertNull($loginAuthCheck->invoke($this->wpLogin));
            \wp_update_user(['ID' => $user->ID, 'user_email' => 'anewemail@email.test']);
            $this->go_to(\wp_login_url());
            try {
                $loginAuthCheck->invoke($this->wpLogin);
            } catch (Throwable $exception) {
                $this->assertInstanceOf(WPDieException::class, $exception);
                if (ob_get_level()) {
                    ob_get_clean();
                }
            }
            $this->wpLogin->getRequest()->cookies->remove(WpLogin::COOKIE_NAME);
        } catch (ReflectionException) {
        }
    }

    /**
     * Test getCookieExpire() combines the "Cookie Expiration" number and unit settings, within bounds.
     */
    public function testGetCookieExpire(): void
    {
        \delete_option(Settings::GENERAL_SETTINGS);
        $this->assertSame(
            \sprintf(WpLogin::COOKIE_EXPIRE_S, Settings::COOKIE_EXPIRE_DEFAULT, Settings::COOKIE_EXPIRE_UNIT_DEFAULT),
            WpLogin::getCookieExpire()
        );

        foreach (Settings::COOKIE_EXPIRE_UNITS as $unit) {
            $this->setCookieExpireSettings(2, $unit);
            $expire = WpLogin::getCookieExpire();
            $this->assertSame(\sprintf(WpLogin::COOKIE_EXPIRE_S, 2, $unit), $expire);
            $this->assertGreaterThan(\time(), \strtotime($expire));
        }

        $cases = [
            [0, Settings::COOKIE_EXPIRE_UNIT_WEEK, Settings::COOKIE_EXPIRE_DEFAULT, Settings::COOKIE_EXPIRE_UNIT_WEEK],
            [-5, Settings::COOKIE_EXPIRE_UNIT_DAY, Settings::COOKIE_EXPIRE_DEFAULT, Settings::COOKIE_EXPIRE_UNIT_DAY],
            [3, 'fortnight', 3, Settings::COOKIE_EXPIRE_UNIT_DEFAULT],
            [
                Settings::COOKIE_EXPIRE_MAX + 1,
                Settings::COOKIE_EXPIRE_UNIT_DAY,
                Settings::COOKIE_EXPIRE_MAX,
                Settings::COOKIE_EXPIRE_UNIT_DAY,
            ],
        ];
        foreach ($cases as [$number, $unit, $expected_number, $expected_unit]) {
            $this->setCookieExpireSettings($number, $unit);
            $this->assertSame(
                \sprintf(WpLogin::COOKIE_EXPIRE_S, $expected_number, $expected_unit),
                WpLogin::getCookieExpire()
            );
        }
        \delete_option(Settings::GENERAL_SETTINGS);
    }

    /**
     * Test loginAuthCheck(). The "Email me a login link" form emails a link and still shows the locked page.
     */
    public function testLoginLinkRequestSendsEmail(): void
    {
        $user = self::factory()->user->create_and_get();
        $mails = [];
        $capture = static function (?bool $return, array $atts) use (&$mails): bool {
            $mails[] = $atts;

            return true;
        };
        \add_filter('pre_wp_mail', $capture, 10, 2);
        $original = $this->replaceRequest(
            Request::create(
                \add_query_arg(LoginLink::REQUEST_KEY, true, \wp_login_url()),
                Request::METHOD_POST,
                [LoginLink::REQUEST_FIELD => $user->user_email]
            )
        );
        try {
            $this->reflection->getMethod('loginAuthCheck')->invoke($this->wpLogin);
            $this->fail('Expected the no-auth login page to terminate the request.');
        } catch (Throwable $exception) {
            $this->assertInstanceOf(WPDieException::class, $exception);
            if (ob_get_level()) {
                ob_get_clean();
            }
        }
        \remove_filter('pre_wp_mail', $capture);
        $this->assertCount(1, $mails);
        $this->assertSame($user->user_email, $mails[0]['to']);
        $this->assertFalse($this->reflection->getProperty('has_auth')->getValue($this->wpLogin));
        \delete_transient(LoginLink::TRANSIENT_USER_PREFIX . $user->ID);
        \delete_transient(LoginLink::TRANSIENT_IP_PREFIX . \md5((string)$this->wpLogin->getIP()));
        $this->replaceRequest($original);
    }

    /**
     * Test refreshLoginCookie(): setting a new password on the unlocked page keeps the browser's access.
     */
    public function testRefreshLoginCookie(): void
    {
        $user = self::factory()->user->create_and_get();
        $old_token = SignedToken::create($user, WpLogin::COOKIE_NAME, \time() + \HOUR_IN_SECONDS);
        \reset_password($user, \wp_generate_password());
        $this->assertNull(SignedToken::verify($old_token, WpLogin::COOKIE_NAME), 'The old cookie is invalid.');

        foreach ([true, false] as $has_auth) {
            $wp_login = $this->getMockBuilder(WpLogin::class)->onlyMethods(['setLoginCookie'])->getMock();
            $wp_login->expects($this->exactly($has_auth ? 1 : 0))
                ->method('setLoginCookie')
                ->with(
                    $this->callback(
                        static fn(WP_User $cookie_user): bool => $cookie_user->ID === $user->ID &&
                            $cookie_user->user_pass === \get_userdata($user->ID)->user_pass
                    )
                );
            $this->reflection->getProperty('has_auth')->setValue($wp_login, $has_auth);
            $this->reflection->getMethod('refreshLoginCookie')->invoke($wp_login, $user);
        }
    }

    /**
     * Test clearLoginLinkStorage() only prints the script when wp-login.php is unlocked.
     */
    public function testClearLoginLinkStorage(): void
    {
        $clearLoginLinkStorage = $this->reflection->getMethod('clearLoginLinkStorage');
        $has_auth = $this->reflection->getProperty('has_auth');

        $has_auth->setValue($this->wpLogin, false);
        \ob_start();
        $clearLoginLinkStorage->invoke($this->wpLogin);
        $this->assertSame('', \ob_get_clean());

        $has_auth->setValue($this->wpLogin, true);
        \ob_start();
        $clearLoginLinkStorage->invoke($this->wpLogin);
        $output = (string)\ob_get_clean();
        $this->assertStringContainsString('<script', $output);
        $this->assertStringContainsString(LoginLink::getClearLocalStorageScript(), $output);
        $has_auth->setValue($this->wpLogin, false);
    }

    /**
     * Test showLoginLinkForm(). The form is hidden once submitted, or when the request key is in the URL.
     */
    public function testShowLoginLinkForm(): void
    {
        $showLoginLinkForm = $this->reflection->getMethod('showLoginLinkForm');
        $original = $this->replaceRequest(Request::create(\wp_login_url()));
        $this->assertTrue($showLoginLinkForm->invoke($this->wpLogin));

        $url = \add_query_arg(LoginLink::REQUEST_KEY, true, \wp_login_url());
        $this->replaceRequest(Request::create($url));
        $this->assertFalse($showLoginLinkForm->invoke($this->wpLogin));

        $this->replaceRequest(Request::create($url, Request::METHOD_POST, [LoginLink::REQUEST_FIELD => 'someone']));
        $this->assertFalse($showLoginLinkForm->invoke($this->wpLogin));
        $this->replaceRequest($original);
    }

    /**
     * Test loginAuthCheck(). Expired or forged cookies must NOT grant access.
     */
    public function testLoginAuthCheckRejectsExpiredOrForgedCookie(): void
    {
        $user = self::factory()->user->create_and_get();
        $values = [
            SignedToken::create($user, WpLogin::COOKIE_NAME, \time() - 1),
            SignedToken::create($user, WpLogin::AUTH_CHECK_KEY, \time() + 60), // Wrong purpose.
            'OK|' . $user->user_email,
        ];
        $loginAuthCheck = $this->reflection->getMethod('loginAuthCheck');
        foreach ($values as $value) {
            $this->wpLogin->getRequest()->cookies->set(WpLogin::COOKIE_NAME, $value);
            try {
                $loginAuthCheck->invoke($this->wpLogin);
                $this->fail('Expected the no-auth login page to terminate the request.');
            } catch (Throwable $exception) {
                $this->assertInstanceOf(WPDieException::class, $exception);
                if (ob_get_level()) {
                    ob_get_clean();
                }
            }
        }
        $this->wpLogin->getRequest()->cookies->remove(WpLogin::COOKIE_NAME);
    }

    /**
     * Test loginAuthCheck(). A legacy (v2.11.0 and below) cookie is accepted once and upgraded.
     */
    public function testLoginAuthCheckUpgradesLegacyCookie(): void
    {
        $user = self::factory()->user->create_and_get();
        $keys = $this->reflection->getMethod('getLegacyEncryptionKeys')->invoke($this->wpLogin);
        $this->assertNotEmpty($keys);
        $legacy = $this->wpLogin->encrypt(\sprintf(WpLogin::COOKIE_VALUE_S, $user->user_email), $keys[0]);
        $this->wpLogin->getRequest()->cookies->set(WpLogin::COOKIE_NAME, $legacy);
        $this->assertNull($this->reflection->getMethod('loginAuthCheck')->invoke($this->wpLogin));
        $this->assertTrue($this->reflection->getProperty('has_auth')->getValue($this->wpLogin));

        // Disabled via the filter, the same cookie is rejected.
        $this->reflection->getProperty('has_auth')->setValue($this->wpLogin, false);
        \add_filter(WpLogin::FILTER_ACCEPT_LEGACY_COOKIE, '__return_false');
        try {
            $this->reflection->getMethod('loginAuthCheck')->invoke($this->wpLogin);
            $this->fail('Expected the no-auth login page to terminate the request.');
        } catch (Throwable $exception) {
            $this->assertInstanceOf(WPDieException::class, $exception);
            if (ob_get_level()) {
                ob_get_clean();
            }
        }
        \remove_filter(WpLogin::FILTER_ACCEPT_LEGACY_COOKIE, '__return_false');
        $this->wpLogin->getRequest()->cookies->remove(WpLogin::COOKIE_NAME);
    }

    /**
     * Test lostPasswordMessage().
     */
    public function testLostPasswordMessage(): void
    {
        $this->assertTrue(method_exists($this->wpLogin, 'lostPasswordMessage'));
        try {
            $lostPasswordMessage = $this->reflection->getMethod('lostPasswordMessage');
            $expected = 'This is a message';
            $actual = $lostPasswordMessage->invoke($this->wpLogin, $expected);
            $this->assertIsString($actual);
            $this->assertSame($expected, $actual);
            $_GET['action'] = 'lostpassword';
            $this->go_to(\add_query_arg('action', 'lostpassword', \wp_login_url()));
            $actual = $lostPasswordMessage->invoke($this->wpLogin, \wpautop($expected));
            $this->assertIsString($actual);
            $this->assertStringNotContainsString('class="message"', $actual);
            unset($_GET['action']);
        } catch (ReflectionException) {
        }
    }

    /**
     * Test noAuthLoginHtml().
     */
    public function testNoAuthLoginHtml(): void
    {
        $this->assertTrue(method_exists($this->wpLogin, 'noAuthLoginHtml'));
        try {
            $noAuthLoginHtml = $this->reflection->getMethod('noAuthLoginHtml');
            try {
                $noAuthLoginHtml->invoke($this->wpLogin);
            } catch (Throwable $exception) {
                $this->assertInstanceOf(WPDieException::class, $exception);
                if (ob_get_level()) {
                    ob_get_clean();
                }
            }
        } catch (ReflectionException) {
        }
    }

    /**
     * Test loginAuthCheck(). A known email POSTed to the lost password form must NOT grant
     * access when the "Allow lost password?" setting is disabled (the default).
     */
    public function testLostPasswordValidationIgnoredWhenDisabled(): void
    {
        $user = self::factory()->user->create_and_get();
        $request = Request::create(
            \add_query_arg(['action' => 'lostpassword', 'login_locker' => 'true'], \wp_login_url()),
            'POST',
            ['login_locker_user_login' => $user->user_email]
        );
        $original = $this->replaceRequest($request);
        $loginAuthCheck = $this->reflection->getMethod('loginAuthCheck');
        try {
            $loginAuthCheck->invoke($this->wpLogin);
            $this->fail('Expected the no-auth login page to terminate the request.');
        } catch (Throwable $exception) {
            $this->assertInstanceOf(WPDieException::class, $exception);
            if (ob_get_level()) {
                ob_get_clean();
            }
        }
        $this->assertFalse($this->reflection->getProperty('has_auth')->getValue($this->wpLogin));
        $this->replaceRequest($original);
    }

    /**
     * Swap the request. HttpFoundationRequestTrait::setRequest() only sets it once, and it's static.
     * @param Request $request
     * @return Request The previous request, to restore.
     */
    private function replaceRequest(Request $request): Request
    {
        $property = $this->reflection->getProperty('request');
        $original = $property->getValue();
        $property->setValue(null, $request);

        return $original;
    }

    /**
     * @param int $number
     * @param string $unit
     */
    private function setCookieExpireSettings(int $number, string $unit): void
    {
        \update_option(Settings::GENERAL_SETTINGS, [
            Settings::GENERAL_SETTING_COOKIE_EXPIRE => $number,
            Settings::GENERAL_SETTING_COOKIE_EXPIRE_UNIT => $unit,
        ]);
    }
}
