<?php

declare(strict_types=1);

namespace TheFrosty\Tests\WpLoginLocker\WpMail;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use TheFrosty\Tests\WpLoginLocker\TestCase;
use TheFrosty\WpLoginLocker\LoginLocker;
use TheFrosty\WpLoginLocker\WpMail\WpMail;

/**
 * Class WpMailTest
 * @package TheFrosty\Tests\WpLoginLocker\WpMail
 */
#[CoversClass(WpMail::class)]
#[Group('wpmail')]
class WpMailTest extends TestCase
{

    private const string URL = 'https://example.org/wp-login.php?reauth=1&auth_check=1.2.abc';

    public function testTextToHtmlMakesUrlsClickable(): void
    {
        $actual = new WpMail()->textToHtml("You can login at:\n\n" . self::URL);
        $this->assertStringContainsString('<p>', $actual);
        $this->assertMatchesRegularExpression('/<a href="[^"]*auth_check=1\.2\.abc"[^>]*>/', $actual);
    }

    public function testTextToHtmlWithoutWpautop(): void
    {
        $filter = LoginLocker::HOOK_PREFIX . 'email_template_wpautop';
        \add_filter($filter, '__return_false');
        $actual = new WpMail()->textToHtml(self::URL);
        \remove_filter($filter, '__return_false');
        $this->assertSame(self::URL, $actual);
    }

    public function testGetFromAddressFallsBackToSiteAdminEmail(): void
    {
        $filter = 'site_option_' . WpMail::OPTION_ADMIN_EMAIL;
        \add_filter($filter, '__return_false');
        \update_option(WpMail::OPTION_ADMIN_EMAIL, 'site-admin@example.org');
        $actual = new WpMail()->getFromAddress();
        \remove_filter($filter, '__return_false');
        $this->assertSame('site-admin@example.org', $actual);
    }

    public function testGetFromAddressIsEmptyStringWhenNoAdminEmail(): void
    {
        $site_filter = 'site_option_' . WpMail::OPTION_ADMIN_EMAIL;
        $option_filter = 'option_' . WpMail::OPTION_ADMIN_EMAIL;
        \add_filter($site_filter, '__return_false');
        \add_filter($option_filter, '__return_false');
        $actual = new WpMail()->getFromAddress();
        \remove_filter($site_filter, '__return_false');
        \remove_filter($option_filter, '__return_false');
        $this->assertSame('', $actual);
    }

    public function testGetFromNameDecodesQuotes(): void
    {
        // WordPress saves the site name with its quotes encoded.
        \update_option('blogname', "Austin's \"Test\" Site & Co");
        $this->assertStringContainsString('&#039;', \get_option('blogname'));
        $this->assertSame("Austin's \"Test\" Site & Co", new WpMail()->getFromName());
    }
}
