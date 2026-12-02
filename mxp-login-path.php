<?php
/**
 * Plugin Name: Dev Tools: Hide Login Page - Mxp.TW
 * Plugin URI: https://www.mxp.tw/plugins/mxp-dev-tools/
 * Description: Hide the default login URL and use the path configured by MDT_LOGIN_PATH.
 * Requires at least: 5.5
 * Requires PHP: 7.4
 * Tested up to: 7.1
 * Version: 3.6.46
 * Stable tag: 3.6.46
 * Text Domain: mxp-dev-tools
 * Domain Path: /languages
 * Author: Chun
 * Author URI: https://www.mxp.tw/contact/
 * License: GPL v3
 */
namespace MxpDevTools;

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}
require_once __DIR__ . '/includes/class-package.php';
register_mxp_dev_tools_textdomain(__FILE__);

if (!defined('MDT_LOGIN_PATH')) {
	define('MDT_LOGIN_PATH', 'admin-staff');
}

if (!defined('MDT_LOGIN_PATH_DISPLAY')) {
	define('MDT_LOGIN_PATH_DISPLAY', true);
}

// Reference plugin: https://tw.wordpress.org/plugins/hide-login-page/
class MDTHideLoginPage {

	// 判斷當前請求是不是登入連結
	private $wp_login_php = false;
	// 修改登入的連結關鍵字
	private $login_path = MDT_LOGIN_PATH;

	public function __construct() {
		// 移除內建的登入轉址方法
		remove_action('template_redirect', 'wp_redirect_admin_locations', 1000);
		$this->add_hooks();
	}

	public function add_hooks() {
		add_filter('plugin_action_links', array($this, 'modify_action_link'), 11, 4);
		add_action('pre_current_active_plugins', array($this, 'plugin_display_none'));
		add_filter('site_transient_update_plugins', array($this, 'disable_this_plugin_updates'), 11, 1);
		// 有其他外掛加入自動更新時也一並加入
		add_filter("pre_update_site_option_auto_update_plugins", array($this, 'pre_update_site_option_auto_update_plugins'), 11, 4);
		add_action('plugins_loaded', array($this, 'plugins_loaded_action'), 9999);
		add_action('wp_loaded', array($this, 'wp_loaded_action'));

		add_filter('network_site_url', array($this, 'site_url_filter'), 10, 3);
		add_filter('site_url', array($this, 'site_url_filter'), 10, 3);

		add_filter('wp_redirect', array($this, 'wp_redirect_filter'), 10, 2);
		// 註冊發送通知信
		add_filter('site_option_welcome_email', array($this, 'site_option_welcome_email_filter'));
		add_action('template_redirect', array($this, 'redirect_page_email_notif_wc'));
		// Fires before the theme is loaded.
		add_action('setup_theme', array($this, 'setup_theme_action'), 1);

	}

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
		$h = array('mxp-dev-tools/mxp-login-path.php');
		$myplugins = $wp_list_table->items;
		foreach ($myplugins as $key => $val) {
			if (in_array($key, $h) && !MDT_LOGIN_PATH_DISPLAY) {
				unset($wp_list_table->items[$key]);
			}
		}
	}

	public function disable_this_plugin_updates($value) {
		$pluginsNotUpdatable = [
			'mxp-dev-tools/mxp-login-path.php',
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

	public function pre_update_site_option_auto_update_plugins($auto_updates, $old_value, $option = '', $network_id = '') {
		if (is_array($auto_updates) && !in_array('mxp-dev-tools/index.php', $auto_updates, true)) {
			$auto_updates[] = 'mxp-dev-tools/index.php';
		}
		return $auto_updates;
	}

	public function plugins_loaded_action() {
		global $pagenow;

		$request_uri = rawurldecode($_SERVER['REQUEST_URI'] ?? '/');
		$request = parse_url($request_uri);
		$request_path = is_array($request) && isset($request['path']) ? $request['path'] : '/';

		$denied_slugs = array('wp-login', 'login', 'wp-activate', 'wp-register');

		if (!is_multisite()) {
			$denied_slugs[] = 'wp-signup';
		}

		$denied_slugs_to_regex = implode('|', $denied_slugs);

		$is_wp_login = preg_match('#^\/(' . $denied_slugs_to_regex . ')(\.php)?$#i', untrailingslashit($request_path));

		if ($is_wp_login && $this->is_public_postpass_request()) {
			// 讓目前正在執行的 wp-login.php 繼續處理文章密碼 POST；不切換成登入頁流程。
		} elseif ($is_wp_login && !is_admin()) {
			$this->wp_login_php = true;
			$pagenow = 'index.php';
		} elseif ((untrailingslashit($request_path) === home_url(MDT_LOGIN_PATH, 'relative')) || (!get_option('permalink_structure') && isset($_GET[MDT_LOGIN_PATH]) && empty($_GET[MDT_LOGIN_PATH]))) {
			$_SERVER['SCRIPT_NAME'] = MDT_LOGIN_PATH;
			$pagenow = 'wp-login.php';
		}
	}

	public function str_contains($string, $find, $case_sensitive = true) {
		if (empty($string) || empty($find)) {
			return false;
		}

		$pos = $case_sensitive ? strpos($string, $find) : stripos($string, $find);

		return !($pos === false);
	}
	public function wp_loaded_action() {
		global $pagenow, $error;

		$request_uri = rawurldecode($_SERVER['REQUEST_URI'] ?? '/');
		$request = parse_url($request_uri);
		$request_path = is_array($request) && isset($request['path']) ? $request['path'] : '/';
		if ($this->is_public_postpass_request()) {
			return;
		}

		if (is_admin() && !is_user_logged_in() && !defined('WP_CLI') && !defined('DOING_AJAX') && !defined('DOING_CRON') && $pagenow !== 'admin-post.php') {
			$this->redirect_to_404();
		}

		// 請求登入情境
		if ($pagenow === 'wp-login.php' && $request_path !== $this->user_trailingslashit($request_path) && get_option('permalink_structure')) {
			$query_string = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
			if (empty($_SERVER['QUERY_STRING']) && $request_path != home_url(MDT_LOGIN_PATH, 'relative')) {
				$this->set_error_404();
			}

			wp_safe_redirect($this->user_trailingslashit(MDT_LOGIN_PATH) . $query_string);
			die();
		} elseif ($this->wp_login_php) {
			// 是請求登入連結的情況下
			$new_login_redirect = false;
			$referer = wp_get_referer();
			$parse_referer = parse_url($referer);

			if ($referer && $this->str_contains($referer, 'wp-activate.php') && $parse_referer && !empty($parse_referer['query'])) {

				parse_str($parse_referer['query'], $parse_referer);

				if (!empty($parse_referer['key']) && ($result = wpmu_activate_signup($parse_referer['key'])) && is_wp_error($result) && ($result->get_error_code() === 'already_active' || $result->get_error_code() === 'blog_taken')) {
					$new_login_redirect = true;
				}
			}

			if ($new_login_redirect) {
				$query_string = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';

				if ($this->is_permalink()) {
					$redirect_uri = MDT_LOGIN_PATH . $query_string;
				} else {
					$redirect_uri = home_url() . '/' . add_query_arg(array(
						MDT_LOGIN_PATH => '',
					), $query_string);
				}

				if ($this->str_contains($_SERVER['REQUEST_URI'], 'wp-signup')) {
					$redirect_uri = add_query_arg(array(
						'action' => 'register',
					), $redirect_uri);
				}

				wp_safe_redirect($redirect_uri);
				die();
			}
			$this->set_error_404();
		} elseif ($pagenow === 'wp-login.php') {
			if (is_user_logged_in() && !isset($_REQUEST['action'])) {
				wp_safe_redirect(admin_url());
				die();
			}

			if (!defined('DONOTCACHEPAGE')) {
				define('DONOTCACHEPAGE', true);
			}

			$user_login = '';
			if (isset($_POST['user_login']) && is_string($_POST['user_login'])) {
				$user_login = wp_unslash($_POST['user_login']);
			}
			@require_once ABSPATH . 'wp-login.php';

			die();
		}
	}

	public function set_error_404() {
		global $pagenow, $wp_query;

		$pagenow = 'index.php';
		$_SERVER['REQUEST_URI'] = $this->user_trailingslashit('/404');

		if (!defined('WP_USE_THEMES')) {
			define('WP_USE_THEMES', true);
		}

		wp();

		if ($wp_query && is_object($wp_query)) {
			$wp_query->set_404();
		}

		$this->prepare_frontend_template_context();

		if (function_exists('status_header')) {
			status_header(404);
			nocache_headers();
		}

		require_once ABSPATH . WPINC . '/template-loader.php';
		exit();
	}

	private function redirect_to_404() {
		wp_safe_redirect($this->not_found_url());
		exit();
	}

	private function not_found_url($scheme = null) {
		return $this->user_trailingslashit(home_url('/', $scheme) . '404');
	}

	private function prepare_frontend_template_context() {
		if (!function_exists('WC') || !function_exists('wc_load_cart') || !function_exists('did_action') || !did_action('before_woocommerce_init')) {
			return;
		}

		$woocommerce = WC();

		if (!$woocommerce || !is_object($woocommerce)) {
			return;
		}

		if (method_exists($woocommerce, 'frontend_includes')) {
			$woocommerce->frontend_includes();
		}

		if (is_null($woocommerce->cart)) {
			wc_load_cart();
		}
	}

	public function site_url_filter($url, $path, $scheme) {
		if ($this->is_postpass_path($path)) {
			return $url;
		}
		return $this->filter_wp_login_php($url, $scheme);
	}

	public function wp_redirect_filter($location, $status) {
		return $this->filter_wp_login_php($location);
	}

	public function filter_wp_login_php($url, $scheme = null) {
		if (strpos($url, 'wp-login.php') !== false) {
			if (is_ssl()) {
				$scheme = 'https';
			}

			$args = explode('?', $url);

			if (isset($args[1])) {
				parse_str($args[1], $args);
				$url = add_query_arg($args, $this->new_login_url($scheme));
			} else {
				$url = $this->new_login_url($scheme);
			}
		}

		return $url;
	}

	private function is_public_postpass_request() {
		return isset($_SERVER['REQUEST_METHOD'], $_SERVER['SCRIPT_NAME'], $_GET['action'])
			&& 'POST' === strtoupper((string) $_SERVER['REQUEST_METHOD'])
			&& 'wp-login.php' === basename((string) $_SERVER['SCRIPT_NAME'])
			&& is_string($_GET['action'])
			&& 'postpass' === $_GET['action'];
	}

	private function is_postpass_path($value) {
		if (!is_string($value) || '' === $value) {
			return false;
		}
		$parts = parse_url($value);
		if (!is_array($parts) || empty($parts['path']) || 'wp-login.php' !== basename($parts['path']) || empty($parts['query'])) {
			return false;
		}
		parse_str($parts['query'], $query);
		return isset($query['action']) && is_string($query['action']) && 'postpass' === $query['action'];
	}

	public function use_trailing_slashes() {
		return ('/' === substr(get_option('permalink_structure'), -1, 1));
	}

	public function user_trailingslashit($string) {
		return $this->use_trailing_slashes() ? trailingslashit($string) : untrailingslashit($string);
	}
	public function is_permalink() {
		global $wp_rewrite;

		if (!isset($wp_rewrite) || !is_object($wp_rewrite) || !$wp_rewrite->using_permalinks()) {
			return false;
		}

		return true;
	}
	public function site_option_welcome_email_filter($value) {
		return $value = str_replace('wp-login.php', $this->user_trailingslashit(MDT_LOGIN_PATH), $value);
	}

	public function new_login_url($scheme = null) {
		if ($this->is_permalink()) {
			return $this->user_trailingslashit(home_url('/', $scheme) . MDT_LOGIN_PATH);
		} else {
			return home_url('/', $scheme) . '?' . MDT_LOGIN_PATH;
		}
	}

	/**
	 * Update redirect for Woocommerce email notification
	 */
	public function redirect_page_email_notif_wc() {
		if (!class_exists('WC_Form_Handler')) {
			return false;
		}

		if (!empty($_GET) && isset($_GET['action']) && 'rp' === $_GET['action'] && isset($_GET['key']) && isset($_GET['login'])) {
			wp_redirect($this->new_login_url());
			exit();
		}
	}

	public function setup_theme_action() {
		global $pagenow;

		if (!is_user_logged_in() && 'customize.php' === $pagenow) {
			wp_die('Restricted request.', 403);
		}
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
	}
}

$mxp_hide_login_page = new MDTHideLoginPage();
register_activation_hook(__FILE__, array($mxp_hide_login_page, 'activated'));