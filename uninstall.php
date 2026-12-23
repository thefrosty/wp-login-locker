<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('login_locker_login_link_directory');

// @todo delete all user meta data
