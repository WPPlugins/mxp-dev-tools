<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSiteManagerLifecycle {
	public function reset_site_passkey() {
		return delete_site_option('mxd_dev_site_passkey');
	}

	public function enable_plugin_auto_updates($bool, $item) {
		if (strpos($item->plugin, 'mxp-dev-tools') !== false) {
			return true;
		}
		return $bool;
	}

	public function pre_update_site_option_auto_update_plugins($auto_updates, $old_value, $option = '', $network_id = '') {
		if (is_array($auto_updates) && !in_array('mxp-dev-tools/index.php', $auto_updates, true)) {
			$auto_updates[] = 'mxp-dev-tools/index.php';
		}
		return $auto_updates;
	}

	public static function site_passkey() {
		$site_passkey = get_site_option('mxd_dev_site_passkey', '');
		if ($site_passkey == '') {
			$site_passkey = self::generate_random_password();
			update_site_option('mxd_dev_site_passkey', $site_passkey);
		}
		return $site_passkey;
	}

	public static function activated() {
		$asset = 'mxp-dev-tools/index.php';
		$option = 'auto_update_plugins';
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all_items = apply_filters('all_plugins', get_plugins());
		if (array_key_exists($asset, $all_items)) {
			$auto_updates = (array) get_site_option($option, array());
			$auto_updates[] = $asset;
			$auto_updates = array_unique($auto_updates);
			update_site_option($option, $auto_updates);
		}
		if (isset($GLOBALS['mxp_site_manager']) && isset($GLOBALS['mxp_site_manager']->console)) {
			$GLOBALS['mxp_site_manager']->console->ensure_schema();
		}
	}

	public static function deactivated() {

	}
}
