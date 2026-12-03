<?php
/**
 * Removes the Jump Blog settings, the limited "Jump Blog" user and its role when the plugin is deleted.
 * Posts published by Jump Blog stay on the site: they belong to the site owner and are reassigned to an administrator.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$jumpblog_bot = (int) get_option('jumpblog_bot');
if ($jumpblog_bot && get_userdata($jumpblog_bot)) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    $jumpblog_admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID', 'orderby' => 'ID'));
    // The user is deleted only if its posts can be moved to an administrator: posts are never deleted.
    if ($jumpblog_admins) {
        wp_delete_user($jumpblog_bot, (int) $jumpblog_admins[0]);
    }
}
remove_role('jumpblog_publisher');

foreach (array('jumpblog_key', 'jumpblog_user', 'jumpblog_bot', 'jumpblog_version', 'jumpblog_caps', 'jumpblog_last_seen', 'jumpblog_setup', 'jumpblog_blocked') as $jumpblog_opt) {
    delete_option($jumpblog_opt);
}
delete_transient('jumpblog_welcome');
