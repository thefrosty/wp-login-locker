<?php

declare(strict_types=1);

namespace TheFrosty\WpLoginLocker\Utilities;

use TheFrosty\WpLoginLocker\LoginLocker;
use function _get_meta_table;
use function array_slice;
use function delete_metadata_by_mid;

/**
 * Class UserMetaCleanup
 * @package TheFrosty\WpLoginLocker\Utilities
 */
class UserMetaCleanup
{

    private const int MAX_POST_META_COUNT = 10;

    /**
     * UserMetaCleanup constructor.
     * @param int $user_id
     */
    public function __construct(
        /**
         * User ID.
         */
        private readonly int $user_id
    ) {
    }

    /**
     * Initiated the user meta cleaning.
     */
    public function cleanup(): void
    {
        $this->deleteOldest(LoginLocker::LAST_LOGIN_IP_META_KEY);
        $this->deleteOldest(LoginLocker::LAST_LOGIN_TIME_META_KEY);
    }

    /**
     * Delete all but the newest entries of a meta key.
     * @param string $meta_key
     */
    private function deleteOldest(string $meta_key): void
    {
        foreach (array_slice($this->query($meta_key), 0, -self::MAX_POST_META_COUNT) as $meta_id) {
            delete_metadata_by_mid('user', (int)$meta_id);
        }
    }

    /**
     * Get the IDs of a user's entries, oldest first.
     * @param string $meta_key
     * @return array
     */
    private function query(string $meta_key): array
    {
        global $wpdb;
        $table = _get_meta_table('user');
        $query = $wpdb->prepare(
            "SELECT umeta_id FROM $table WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id",
            $this->user_id,
            $meta_key
        );

        return $wpdb->get_col($query);
    }
}
