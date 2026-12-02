<?php
/*
 * plugin should create a file named ‘uninstall.php’ in the base plugin folder. This file will be called, if it exists,
 * during the uninstall process bypassing the uninstall hook.
 * ref: https://developer.wordpress.org/reference/functions/register_uninstall_hook/
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    die;
}
if (defined('MDT_DISALLOW_DELETE_PLUGIN') && MDT_DISALLOW_DELETE_PLUGIN == true) {
    exit('This plugin cannot be deleted.');
}
// 刪除 options 設定
global $wpdb;
// 清除 Security Monitor 資料表、狀態與排程。
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->base_prefix}mxp_security_login_buckets");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->base_prefix}mxp_security_incidents");
foreach (array(
    'mxp_security_schema_version',
    'mxp_security_cloudflare_cidrs',
    'mxp_security_core_checksum_state',
    'mxp_security_core_checksum_last_result',
    'mxp_security_core_checksum_api_failures',
    'mxp_security_core_checksum_lock',
) as $security_option) {
    delete_site_option($security_option);
    delete_option($security_option);
}
// Site Manager cleanup remains opt-in so the 3.6.39 uninstall contract is unchanged.
$cleanup_site_manager = (bool) apply_filters('mxp_dev_tools_uninstall_site_manager_data', false);
if ($cleanup_site_manager) {
    foreach (array(
        'mxp_sm_site_credentials',
        'mxp_sm_site_events',
        'mxp_sm_site_job_logs',
        'mxp_sm_site_jobs',
        'mxp_sm_site_snapshots',
        'mxp_sm_sites',
    ) as $table_suffix) {
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->base_prefix}{$table_suffix}");
    }
    foreach (array(
        'mxp_sm_schema_version',
        'mxp_sm_legacy_migration_hashes',
        'mxp_sm_hub_id',
    ) as $site_manager_option) {
        delete_site_option($site_manager_option);
        delete_option($site_manager_option);
    }
}
wp_clear_scheduled_hook('mxp_security_maintenance_cron');
wp_clear_scheduled_hook('mxp_security_core_checksum_cron');
wp_clear_scheduled_hook('mxp_security_core_checksum_continue');
wp_clear_scheduled_hook('mxp_security_ip_database_initial_update');
wp_clear_scheduled_hook('mxp_security_notification_cron');
require_once __DIR__ . '/includes/class-ip-database.php';
\MxpDevTools\MDTIPDatabase::uninstall();
delete_metadata('user', 0, '_mxp_security_login_sources', '', true);
$table        = $wpdb->options;
$column       = 'option_name';
$key_column   = 'option_id';
$value_column = 'option_value';
if (is_multisite()) {
    $table        = $wpdb->sitemeta;
    $column       = 'meta_key';
    $key_column   = 'meta_id';
    $value_column = 'meta_value';
}
$keys = array(
    'mxp_dev_zipfile_%',
    'mxp_dev_mysqldump_file_%',
    'mxp_dev_packfile_step0',
    'mxp_dev_sites_info_db',
    'mxd_dev_site_passkey',
    '_site_transient_mxp_sec_ip_intel_%',
    '_site_transient_timeout_mxp_sec_ip_intel_%',
    '_transient_mxp_sec_ip_intel_%',
    '_transient_timeout_mxp_sec_ip_intel_%',
    '_site_transient_mxp_sec_admin_login_%',
    '_site_transient_timeout_mxp_sec_admin_login_%',
    '_transient_mxp_sec_admin_login_%',
    '_transient_timeout_mxp_sec_admin_login_%',
    '_site_transient_mxp_security_notification_requeue_lock_%',
    '_site_transient_timeout_mxp_security_notification_requeue_lock_%',
    '_transient_mxp_security_notification_requeue_lock_%',
    '_transient_timeout_mxp_security_notification_requeue_lock_%',
);
if ($cleanup_site_manager) {
    $keys[] = 'mxp_sm_confirm_claim_%';
}
foreach ($keys as $index => $key) {
    $sql = 'DELETE FROM ' . $table . ' WHERE ' . $column . ' LIKE %s';
    $del = $wpdb->query($wpdb->prepare($sql, $key));
}
// Per-site policy state is stored independently, including when network activated.
if (is_multisite() && function_exists('get_sites')) {
    $site_ids = get_sites(array('fields' => 'ids', 'number' => 0));
    foreach ($site_ids as $site_id) {
        switch_to_blog((int) $site_id);
        delete_option('mdt_comment_policy_migration_version');
        delete_option('mdt_two_factor_policy');
        restore_current_blog();
    }
} else {
    delete_option('mdt_comment_policy_migration_version');
    delete_option('mdt_two_factor_policy');
}
// 清除超連結目錄中的檔案
$mxpdev_folder = str_replace('/', DIRECTORY_SEPARATOR, WP_CONTENT_DIR . '/uploads/MXPDEV/');
if (is_dir($mxpdev_folder)) {
    $folder = opendir($mxpdev_folder);
    while (($file = readdir($folder)) !== false) {
        if ($file !== '.' && $file !== '..') {
            $filePath = $mxpdev_folder . $file;
            unlink($filePath);
        }
    }
    closedir($folder);
}
// 清除 Feedback Reporter 檔案型 log / screenshot（預設移除）
$delete_feedback_logs = !defined('MDT_FEEDBACK_REPORTER_DELETE_LOGS_ON_UNINSTALL') || MDT_FEEDBACK_REPORTER_DELETE_LOGS_ON_UNINSTALL;
if ($delete_feedback_logs) {
    $feedback_log_dir = defined('MDT_FEEDBACK_REPORTER_LOG_DIR') && MDT_FEEDBACK_REPORTER_LOG_DIR !== ''
        ? untrailingslashit((string) MDT_FEEDBACK_REPORTER_LOG_DIR)
        : trailingslashit(WP_CONTENT_DIR) . 'uploads/mxp-dev-tools/feedback-reporter';
    if (is_dir($feedback_log_dir)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($feedback_log_dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($feedback_log_dir);
    }
}
// 清除自動更新的設定
$asset        = 'mxp-dev-tools/index.php';
$option       = 'auto_update_plugins';
$auto_updates = (array) get_site_option($option, array());
$key          = array_search($asset, $auto_updates);
if ($key !== false) {
    unset($auto_updates[$key]);
    update_site_option($option, array_values($auto_updates));
}