<?php

declare(strict_types=1);

namespace TheFrosty\Tests\WpLoginLocker\Utilities;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use TheFrosty\Tests\WpLoginLocker\TestCase;
use TheFrosty\WpLoginLocker\Actions\NewUser;
use TheFrosty\WpLoginLocker\LoginLocker;
use TheFrosty\WpLoginLocker\Utilities\GeoUtilTrait;
use TheFrosty\WpLoginLocker\Utilities\UserMetaCleanup;
use WP_Error;

/**
 * Class UserMetaCleanupTest
 * @package TheFrosty\Tests\WpLoginLocker\WpCore
 */
#[CoversClass(UserMetaCleanup::class)]
#[CoversClass(NewUser::class)]
#[CoversTrait(GeoUtilTrait::class)]
#[Group('utilities')]
class UserMetaCleanupTest extends TestCase
{

    private UserMetaCleanup $userMetaCleanup;

    private int|WP_Error $user_id;

    /**
     * Setup.
     */
    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->user_id = self::factory()->user->create();
        // NewUser may have saved the first entries already.
        \delete_user_meta($this->user_id, LoginLocker::LAST_LOGIN_IP_META_KEY);
        \delete_user_meta($this->user_id, LoginLocker::LAST_LOGIN_TIME_META_KEY);
        $this->userMetaCleanup = new UserMetaCleanup($this->user_id);
    }

    #[Override]
    public function tearDown(): void
    {
        \delete_user_meta($this->user_id, LoginLocker::LAST_LOGIN_IP_META_KEY);
        \delete_user_meta($this->user_id, LoginLocker::LAST_LOGIN_TIME_META_KEY);
        unset($this->userMetaCleanup, $this->user_id);
        parent::tearDown();
    }

    /**
     * Test cleanup() keeps the 10 newest entries, however many there are.
     * @param int $count
     */
    #[DataProvider('provideEntryCounts')]
    public function testCleanupKeepsNewestEntries(int $count): void
    {
        $ips = \array_map(static fn(int $i): string => \sprintf('10.0.0.%d', $i), \range(1, $count));
        $times = \array_map(\strval(...), \range(1700000001, 1700000000 + $count));
        foreach ($ips as $key => $ip) {
            \add_user_meta($this->user_id, LoginLocker::LAST_LOGIN_IP_META_KEY, $ip, false);
            \add_user_meta($this->user_id, LoginLocker::LAST_LOGIN_TIME_META_KEY, $times[$key], false);
        }

        $this->userMetaCleanup->cleanup();

        $this->assertSame(
            \array_slice($ips, -10),
            \get_user_meta($this->user_id, LoginLocker::LAST_LOGIN_IP_META_KEY)
        );
        $this->assertSame(
            \array_slice($times, -10),
            \get_user_meta($this->user_id, LoginLocker::LAST_LOGIN_TIME_META_KEY)
        );
    }

    /**
     * @return array<string, array{int}>
     */
    public static function provideEntryCounts(): array
    {
        return [
            'under the limit' => [3],
            'at the limit' => [10],
            'a few over' => [13],
            'far over' => [25],
        ];
    }

    /**
     * Test cleanup() leaves other users' entries alone.
     */
    public function testCleanupIgnoresOtherUsers(): void
    {
        $other_id = self::factory()->user->create();
        \delete_user_meta($other_id, LoginLocker::LAST_LOGIN_IP_META_KEY);
        foreach (\range(1, 12) as $i) {
            \add_user_meta($other_id, LoginLocker::LAST_LOGIN_IP_META_KEY, \sprintf('10.0.1.%d', $i), false);
        }

        $this->userMetaCleanup->cleanup();

        $this->assertCount(12, \get_user_meta($other_id, LoginLocker::LAST_LOGIN_IP_META_KEY));
    }
}
