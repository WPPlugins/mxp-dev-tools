<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSiteManagerAdmin {
	public function modify_action_link($actions, $plugin_file, $plugin_data, $context) {
		if (strpos($plugin_file, 'mxp-dev-tools') === 0 && isset($actions['delete'])) {
			unset($actions['delete']);
			return $actions;
		} else {
			return $actions;
		}
	}

	public function plugin_display_none() {
		global $wp_list_table;
		$h = array('mxp-dev-tools/mxp-site-manager.php');
		$myplugins = $wp_list_table->items;
		foreach ($myplugins as $key => $val) {
			if (in_array($key, $h) && !MDT_SITEMANAGER_DISPLAY) {
				unset($wp_list_table->items[$key]);
			}
		}
	}

	public function admin_menu() {
		$display = MDT_SITEMANAGER_DISPLAY;
		if (defined('MDT_DISALLOW_FILE_MODS') && MDT_DISALLOW_FILE_MODS == true && defined('MDT_DISALLOW_FILE_MODS_ADMINS') && is_array(MDT_DISALLOW_FILE_MODS_ADMINS) && count(MDT_DISALLOW_FILE_MODS_ADMINS) > 0 && in_array(get_current_user_id(), MDT_DISALLOW_FILE_MODS_ADMINS)) {
			$display = true;
		}
		if (apply_filters('mxp_dev_overwrite_site_manager_display', $display)) {
			MDTAdminScreenRegistry::instance()->register('site_manager', array(
				'parent' => 'tools.php',
				'page_title' => 'Site Manager',
				'menu_title' => 'Site Manager',
				'capability' => $this->site_manager_menu_capability(false),
				'slug' => 'mxp-site-manager',
				'callback' => array($this, 'settings_page'),
				'category' => 'site-management',
				'risk' => 'destructive',
			));
		}
	}

	public function network_admin_menu() {
		$display = MDT_SITEMANAGER_DISPLAY;
		if (defined('MDT_DISALLOW_FILE_MODS') && MDT_DISALLOW_FILE_MODS == true && defined('MDT_DISALLOW_FILE_MODS_ADMINS') && is_array(MDT_DISALLOW_FILE_MODS_ADMINS) && count(MDT_DISALLOW_FILE_MODS_ADMINS) > 0 && in_array(get_current_user_id(), MDT_DISALLOW_FILE_MODS_ADMINS)) {
			$display = true;
		}
		if (apply_filters('mxp_dev_overwrite_site_manager_mu_display', $display)) {
			MDTAdminScreenRegistry::instance()->register('site_manager', array(
				'type' => 'top',
				'page_title' => 'Site Manager',
				'menu_title' => 'Site Manager',
				'capability' => $this->site_manager_menu_capability(true),
				'slug' => $this->plugin_slug,
				'callback' => array($this, 'settings_page'),
				'icon' => 'dashicons-admin-generic',
				'category' => 'site-management',
				'risk' => 'destructive',
			));
		}
	}

	private function site_manager_capability() {
		$default_capability = is_multisite() ? 'manage_network_options' : 'manage_options';
		return $this->normalize_capability(apply_filters('mxp_dev_site_manager_required_capability', $default_capability));
	}

	private function normalize_capability($capability) {
		$capability = is_string($capability) ? trim($capability) : '';
		if ($capability === '' || $capability === 'administrator') {
			return is_multisite() ? 'manage_network_options' : 'manage_options';
		}
		return $capability;
	}

	private function current_user_can_manage() {
		$capabilities = is_multisite() ? array($this->site_manager_menu_capability(false), $this->site_manager_menu_capability(true)) : array($this->site_manager_menu_capability(false));
		foreach (array_unique($capabilities) as $capability) {
			if ($capability !== '' && current_user_can($capability)) {
				return true;
			}
		}
		return false;
	}

	private function site_manager_menu_capability($network = false) {
		$capability = $this->site_manager_capability();
		if ($network) {
			return $this->normalize_capability(apply_filters('mxp_dev_overwrite_site_manager_mu_cap', $capability));
		}
		return $this->normalize_capability(apply_filters('mxp_dev_overwrite_site_manager_cap', $capability));
	}

	private function nonce_action($method) {
		return 'mxp-site-manager-dashboard-' . sanitize_key($method);
	}

	public function load_assets() {
		$plugin_file = dirname(dirname(__DIR__)) . '/mxp-site-manager.php';
		$plugin_url = plugin_dir_url($plugin_file);

		wp_register_script($this->plugin_slug . '-dashboard', $plugin_url . 'includes/assets/js/site-manager/app.js', array('jquery', 'wp-i18n'), self::$VERSION, false);
		wp_register_script($this->plugin_slug . '-datatables-js', $plugin_url . 'includes/assets/js/site-manager/vendor/datatables.min.js', array('jquery'), self::$VERSION, false);
		wp_register_style($this->plugin_slug . '-datatables-css', $plugin_url . 'includes/assets/css/site-manager/vendor/datatables.min.css', array(), self::$VERSION);
		wp_register_style(
			$this->plugin_slug . '-dashboard-css',
			$plugin_url . 'includes/assets/css/site-manager/app.css',
			array($this->plugin_slug . '-datatables-css', 'mxp-dev-tools-admin-tables'),
			self::$VERSION
		);
		wp_set_script_translations($this->plugin_slug . '-dashboard', 'mxp-dev-tools', dirname(dirname(__DIR__)) . '/languages');

		if (MDTAdminScreenRegistry::is_current_page(array('mxp-site-manager', $this->plugin_slug))) {
			enqueue_mxp_dev_tools_admin_table_styles($plugin_file);
			wp_enqueue_style($this->plugin_slug . '-dashboard-css');
		}
	}

	public function settings_page() {
		$this->console->ensure_schema();
		$dashboard = $this->console->dashboard_payload();
		$methods = array('import', 'export', 'delete', 'reset', 'login', 'dashboard', 'metadata', 'pair', 'unpair', 'remote_action', 'job');
		$nonces = array();
		foreach ($methods as $method) {
			$nonces[$method] = wp_create_nonce($this->nonce_action($method));
		}
		wp_localize_script($this->plugin_slug . '-dashboard', 'MXPSiteManager', array(
			'ajaxurl' => esc_url_raw(admin_url('admin-ajax.php')),
			'nonces' => $nonces,
			'nonce' => wp_create_nonce('mxp-ajax-nonce-for-site-manager-dashboard'),
			'dashboard' => $dashboard,
			'sites' => isset($dashboard['sites']) ? $dashboard['sites'] : array(),
			'all_site_info' => isset($dashboard['sites']) ? $dashboard['sites'] : array(),
		));
		wp_enqueue_script($this->plugin_slug . '-dashboard');
		wp_enqueue_script($this->plugin_slug . '-datatables-js');
		wp_enqueue_style($this->plugin_slug . '-datatables-css');
		echo MDTAdminView::open_page(__('Site Manager', 'mxp-dev-tools'), array('classes' => 'mxp-sm-wrap'));
		echo '<p class="description">' . esc_html__('Manage assets across sites, monitor health, and securely control sites remotely. Treat export strings and pairing credentials as highly privileged credentials.', 'mxp-dev-tools') . '</p>';
		echo '<div id="mxp-sm-app"></div>';
		echo MDTAdminView::close_page();
	}

	public function disable_this_plugin_updates($value) {
		$pluginsNotUpdatable = [
			'mxp-dev-tools/mxp-site-manager.php',
		];
		if (isset($value) && is_object($value)) {
			foreach ($pluginsNotUpdatable as $plugin) {
				if (isset($value->response[$plugin])) {
					unset($value->response[$plugin]);
				}
			}
		}
		return $value;
	}

}
