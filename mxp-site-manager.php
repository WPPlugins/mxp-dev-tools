<?php
/**
 * Plugin Name: Dev Tools: Site Manager - Mxp.TW
 * Plugin URI: https://www.mxp.tw/plugins/mxp-dev-tools/
 * Description: 管理多個 WordPress 站點的工具。
 * Requires at least: 5.5
 * Requires PHP: 7.4
 * Tested up to: 7.1
 * Stable tag: 3.6.22
 * Version: 3.6.22
 * Author: Chun
 * Author URI: https://www.mxp.tw/contact/
 * License: GPL v3
 */
namespace MxpDevTools;

// Exit if accessed directly
if (!defined('ABSPATH')) {
	exit;
}
// 是否顯示此外掛於外掛清單上
if (!defined('MDT_SITEMANAGER_DISPLAY')) {
	if (defined('MDT_DISALLOW_FILE_MODS') && MDT_DISALLOW_FILE_MODS == true) {
		define('MDT_SITEMANAGER_DISPLAY', false);
	} else {
		define('MDT_SITEMANAGER_DISPLAY', true);
	}
}

if (!defined('MDT_SITE_PASSKEY')) {
	define('MDT_SITE_PASSKEY', MDTSiteManager::site_passkey());
}

// 紀錄在哪個欄位的名稱
if (!defined('MDT_SITES_INFO_KEY')) {
	define('MDT_SITES_INFO_KEY', 'mxp_dev_sites_info_db');
}

require_once dirname(__FILE__) . '/includes/class-site-manager-console.php';

class MDTSiteManager {
	public $plugin_slug = 'mdt-site-manager';
	public $console;
	public static $VERSION = '3.6.22';

	public function __construct() {
		$this->console = new MDTSiteManagerConsole($this);
		// 註冊程式碼片段的勾點
		$this->add_hooks();
	}

	public function add_hooks() {
		add_filter('auto_update_plugin', array($this, 'enable_plugin_auto_updates'), 11, 2);
		// 有其他外掛加入自動更新時也一並加入
		add_filter("pre_update_site_option_auto_update_plugins", array($this, 'pre_update_site_option_auto_update_plugins'), 11, 4);
		add_filter('plugin_action_links', array($this, 'modify_action_link'), 11, 4);
		add_action('pre_current_active_plugins', array($this, 'plugin_display_none'));
		add_filter('site_transient_update_plugins', array($this, 'disable_this_plugin_updates'), 11, 1);
		add_action('template_redirect', array($this, 'verify_login_request'), -1);
		add_action('wp_ajax_mxp_ajax_site_mamager', array($this, 'ajax_action'));
		add_action('plugins_loaded', array($this, 'plugins_loaded'));
		add_action('admin_enqueue_scripts', array($this, 'load_assets'));
		add_action('rest_api_init', array($this->console, 'register_rest_routes'));
		add_action('admin_init', array($this->console, 'ensure_schema'));
	}

	public function plugins_loaded() {
		// 新增「設定」中的外掛選單
		if (is_multisite()) {
			add_action('network_admin_menu', array($this, 'network_admin_menu'));
		}
		add_action('admin_menu', array($this, 'admin_menu'));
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
			add_management_page(
				'Site Manager',
				'Site Manager',
				$this->site_manager_menu_capability(false),
				'mxp-site-manager',
				array(
					$this,
					'settings_page',
				)
			);
		}
	}

	public function network_admin_menu() {
		$display = MDT_SITEMANAGER_DISPLAY;
		if (defined('MDT_DISALLOW_FILE_MODS') && MDT_DISALLOW_FILE_MODS == true && defined('MDT_DISALLOW_FILE_MODS_ADMINS') && is_array(MDT_DISALLOW_FILE_MODS_ADMINS) && count(MDT_DISALLOW_FILE_MODS_ADMINS) > 0 && in_array(get_current_user_id(), MDT_DISALLOW_FILE_MODS_ADMINS)) {
			$display = true;
		}
		if (apply_filters('mxp_dev_overwrite_site_manager_mu_display', $display)) {
			add_menu_page('Site Manager', 'Site Manager', $this->site_manager_menu_capability(true), $this->plugin_slug, array($this, 'settings_page'), 'dashicons-admin-generic');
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
		wp_register_script($this->plugin_slug . '-dashboard', plugin_dir_url(__FILE__) . 'includes/assets/js/site-manager/app.js', array('jquery'), self::$VERSION, false);
		wp_register_script($this->plugin_slug . '-datatables-js', 'https://cdn.datatables.net/v/dt/dt-1.13.8/datatables.min.js', array('jquery'), self::$VERSION, false);
		wp_register_style($this->plugin_slug . '-datatables-css', 'https://cdn.datatables.net/v/dt/dt-1.13.8/datatables.min.css', array(), self::$VERSION);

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
		echo '<div class="wrap mxp-sm-wrap">';
		echo '<h1>' . esc_html__('Site Manager', 'mxp-dev-tools') . '</h1>';
		echo '<p class="description">' . esc_html__('多站資產管理、健康主控台與安全遠端控制。匯出字串與配對憑證皆視為高權限憑證。', 'mxp-dev-tools') . '</p>';
		echo '<div id="mxp-sm-app"></div>';
		echo '</div>';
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

	public function ajax_action() {
		$method = isset($_POST['method']) ? sanitize_key(wp_unslash($_POST['method'])) : '';
		$allowed_methods = array('import', 'export', 'delete', 'reset', 'login', 'dashboard', 'metadata', 'pair', 'unpair', 'remote_action', 'job');
		if ($method === '' || !in_array($method, $allowed_methods, true) || !isset($_POST['data'])) {
			wp_send_json(array('code' => 401, 'msg' => '錯誤的請求參數。'));
		}
		if (!$this->current_user_can_manage()) {
			wp_send_json(array('code' => 403, 'msg' => '權限不足，僅授權管理員可執行此操作。'));
		}
		$nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
		if ($nonce === '' || (!wp_verify_nonce($nonce, $this->nonce_action($method)) && !wp_verify_nonce($nonce, 'mxp-ajax-nonce-for-site-manager-dashboard'))) {
			wp_send_json(array('code' => 401, 'msg' => '錯誤的請求驗證。'));
		}
		$raw_data = is_scalar($_POST['data']) ? trim((string) wp_unslash($_POST['data'])) : '';
		if ($raw_data === '' && !in_array($method, array('dashboard'), true)) {
			wp_send_json(array('code' => 401, 'msg' => '錯誤的請求參數。'));
		}
		$data = in_array($method, array('import', 'metadata', 'remote_action'), true) ? $raw_data : sanitize_text_field($raw_data);
		switch ($method) {
		case 'dashboard':
		case 'metadata':
		case 'pair':
		case 'unpair':
		case 'remote_action':
		case 'job':
			$this->console->ajax_action($method, $data);
			break;
		case 'import':
			$site_key = $this->update_site_info($data);
			if ($site_key) {
				$pair_result = $this->console->pair_site((string) $site_key);
				$msg = !empty($pair_result['success']) ? '匯入並完成配對。' : '匯入成功；配對未完成。';
				wp_send_json(array('code' => 200, 'msg' => $msg, 'data' => $this->console->dashboard_payload(), 'pairing' => $pair_result, 'site_key' => (string) $site_key));
			} else {
				wp_send_json(array('code' => 500, 'msg' => '匯入指定網站設定失敗，請確認資料格式與來源。', 'data' => '', 'pairing' => array('success' => false, 'message' => 'Import data rejected.')));
			}
			break;
		case 'export':
			$site = $this->get_current_site_info();
			if ($site === false) {
				wp_send_json(array('code' => 500, 'msg' => '匯出本站設定失敗。', 'data' => ''));
			}
			wp_send_json(array('code' => 200, 'msg' => 'Done', 'data' => $site));
			break;
		case 'delete':
			$res = $this->delete_site_info($data);
			if ($res) {
				$this->console->record_deleted_site($data);
				wp_send_json(array('code' => 200, 'msg' => 'Done', 'data' => $this->console->dashboard_payload()));
			} else {
				wp_send_json(array('code' => 500, 'msg' => '刪除指定網站設定失敗。', 'data' => ''));
			}
			break;
		case 'reset':
			$res = $this->reset_site_passkey();
			if ($res) {
				$this->console->record_passkey_reset();
				wp_send_json(array('code' => 200, 'msg' => 'Done', 'data' => $this->console->dashboard_payload()));
			} else {
				wp_send_json(array('code' => 500, 'msg' => '重置當前網站設定失敗。', 'data' => ''));
			}
			break;
		case 'login':
			$site = $this->generate_login_request_data($data);
			if ($site !== false) {
				wp_send_json(array('code' => 200, 'msg' => '', 'data' => $site));
			} else {
				wp_send_json(array('code' => 404, 'msg' => '找不到可登入的網站設定資料', 'data' => ''));
			}
			break;
		}
		wp_send_json(array('code' => 500, 'msg' => '請求方法不存在。'));
	}

	public function generate_login_request_data($site_key = '') {
		if ($site_key == '') {
			return false;
		}
		$site_info = $this->get_site_info($site_key);
		if (empty($site_info) || empty($site_info['site_url']) || empty($site_info['passkey'])) {
			return false;
		}
		$target_url = esc_url_raw($site_info['site_url'], array('http', 'https'));
		if (!$this->is_valid_site_url($target_url)) {
			return false;
		}
		$passkey = (string) $site_info['passkey'];
		$current_timestamp = intval(self::get_current_time());
		if ($this->site_supports_hardened_login($site_info)) {
			$payload = array(
				'type' => 'MDT_SITE_LOGIN_REQUEST',
				'iat' => $current_timestamp,
				'jti' => bin2hex(random_bytes(16)),
				'aud' => untrailingslashit($target_url),
				'iss' => untrailingslashit(get_site_url()),
				'protocol' => 2,
			);
			$mdt_access_token = self::encryp_for_crypto_version(wp_json_encode($payload), $passkey, isset($site_info['crypto_version']) ? intval($site_info['crypto_version']) : 1);
			$hmac = $this->hmac_token($mdt_access_token, $passkey, 'sha256');
		} else {
			$mdt_access_token = self::encryp_legacy('MDT_SITE_LOGIN_REQUEST|' . $current_timestamp, $passkey);
			$hmac = $this->hmac_token($mdt_access_token, $passkey, 'sha1');
		}
		if ($mdt_access_token === false || $hmac === false) {
			return false;
		}
		return array(
			'target_url' => $target_url,
			'hmac' => $hmac,
			'mdt_access_token' => $mdt_access_token,
		);
	}

	// 驗證請求並給予登入
	public function verify_login_request() {
		if (!isset($_POST['mdt_access_token']) || $_POST['mdt_access_token'] == '' || !isset($_POST['hmac']) || $_POST['hmac'] == '') {
			return;
		}
		$mdt_access_token = sanitize_text_field(wp_unslash($_POST['mdt_access_token']));
		$client_hmac = sanitize_text_field(wp_unslash($_POST['hmac']));
		$algorithm = $this->token_uses_authenticated_crypto($mdt_access_token) ? 'sha256' : 'sha1';
		$server_hmac = $this->hmac_token($mdt_access_token, MDT_SITE_PASSKEY, $algorithm);
		if ($server_hmac === false || !hash_equals($server_hmac, $client_hmac)) {
			return;
		}
		$decryp_msg = self::decryp($mdt_access_token);
		if (!is_string($decryp_msg) || $decryp_msg === '') {
			return;
		}
		$login_request = $this->parse_login_request($decryp_msg, $mdt_access_token);
		if ($login_request === false) {
			return;
		}
		$current_timestamp = intval(self::get_current_time());
		if (abs($current_timestamp - $login_request['iat']) >= 15) {
			return;
		}
		if (!$this->login_audience_matches($login_request['aud'])) {
			return;
		}
		if (!$this->login_issuer_is_valid($login_request['iss'])) {
			return;
		}
		$user_id = $this->get_site_manager_login_user_id();
		if ($user_id <= 0) {
			return;
		}
		if (!$this->consume_login_request_once($login_request['jti'])) {
			return;
		}
		if (is_user_logged_in()) {
			wp_clear_auth_cookie();
		}
		wp_set_auth_cookie($user_id, false, is_ssl());
		wp_set_current_user($user_id);
		wp_safe_redirect(admin_url());
		exit;
	}

	// 匯出網站資訊
	public function get_current_site_info() {
		$site_url = get_site_url();
		$info = array(
			'site_url' => $site_url,
			'site_name' => sanitize_text_field(get_option('blogname')),
			'admin_email' => sanitize_email(get_option('admin_email')),
			'ipv4' => self::get_server_ipv4(),
			'ipv6' => self::get_server_ipv6(),
			'dns_record' => array(),
			'whois' => $this->get_whois($site_url),
			'site_manager_version' => self::$VERSION,
			'crypto_version' => self::crypto_version(),
			'login_protocol' => 2,
			'exported_at' => gmdate('c'),
			'home_url' => home_url(),
			'admin_url' => admin_url(),
			'snapshot' => $this->console->current_export_snapshot(),
			'agent_capabilities' => $this->console->agent_capabilities(),
		);
		$dns_record = array();
		if ($info['whois'] !== false && isset($info['whois']['data']['domain']) && $info['whois']['data']['domain'] != '' && isset($info['whois']['data']['registrar']) && $info['whois']['data']['registrar'] != 'localhost' && function_exists('dns_get_record')) {
			$whois_domain = sanitize_text_field($info['whois']['data']['domain']);
			$domain = strtolower((string) wp_parse_url($site_url, PHP_URL_HOST));
			$dns_record['DNS_NS'] = $whois_domain !== '' ? (dns_get_record($whois_domain, DNS_NS) ?: array()) : array();
			$dns_record['DNS_A'] = $domain !== '' ? (dns_get_record($domain, DNS_A) ?: array()) : array();
			$info['dns_record'] = $dns_record;
		}

		$payload = wp_json_encode($info);
		if (!is_string($payload)) {
			return false;
		}
		$encrypted = self::encryp_for_crypto_version($payload, MDT_SITE_PASSKEY, 1);
		return $encrypted === false ? false : MDT_SITE_PASSKEY . '$@$' . $encrypted;
	}

	// 不輸入 key 值就回傳全部資訊
	public function get_site_info($site_key = '') {
		$all_site_info = get_site_option(MDT_SITES_INFO_KEY, array());
		if (!is_array($all_site_info)) {
			$all_site_info = array();
		}
		if ($site_key == '') {
			return $all_site_info;
		}
		if (!isset($all_site_info[$site_key]) || !is_array($all_site_info[$site_key])) {
			return array();
		}
		return $all_site_info[$site_key];
	}

	public function get_public_site_info() {
		$all_site_info = $this->get_site_info();
		foreach ($all_site_info as $site_key => $site_info) {
			if (!is_array($site_info)) {
				unset($all_site_info[$site_key]);
				continue;
			}
			unset($all_site_info[$site_key]['passkey']);
			$all_site_info[$site_key]['credential_status'] = !empty($site_info['passkey']) ? 'stored' : 'missing';
		}
		return $all_site_info;
	}

	// 匯入網站資訊
	public function update_site_info($site = '') {
		if (!is_string($site) || strlen($site) > 262144) {
			return false;
		}
		$site_info = explode('$@$', trim($site), 2);
		if (count($site_info) != 2) {
			return false;
		}
		$passkey = trim($site_info[0]);
		if (!$this->is_valid_passkey($passkey)) {
			return false;
		}
		$decrypted = self::decryp(trim($site_info[1]), $passkey);
		if (!is_string($decrypted) || $decrypted === '') {
			return false;
		}
		$info = json_decode($decrypted, true);
		if (json_last_error() !== JSON_ERROR_NONE || !is_array($info)) {
			return false;
		}
		$info = $this->sanitize_imported_site_info($info);
		if ($info === false) {
			return false;
		}
		$info_key = $this->site_key_from_url($info['site_url']);
		if ($info_key === '') {
			return false;
		}
		$info['passkey'] = $passkey;
		$all_site_info = $this->get_site_info();
		$all_site_info[$info_key] = $info;
		$updated = update_site_option(MDT_SITES_INFO_KEY, $all_site_info);
		$current = $this->get_site_info($info_key);
		if (!$updated && $current !== $info) {
			return false;
		}
		$this->console->record_imported_site($info_key, $info, 'import');
		return $info_key;
	}

	public function delete_site_info($site_key = '') {
		$all_site_info = $this->get_site_info();
		if ($site_key == '' || empty($all_site_info[$site_key])) {
			return false;
		}
		unset($all_site_info[$site_key]);
		return update_site_option(MDT_SITES_INFO_KEY, $all_site_info);
	}

	private function is_valid_site_url($url) {
		$parts = wp_parse_url((string) $url);
		return is_array($parts) && !empty($parts['scheme']) && in_array(strtolower($parts['scheme']), array('http', 'https'), true) && !empty($parts['host']);
	}

	private function is_valid_passkey($passkey) {
		return is_string($passkey) && strlen($passkey) >= 32 && strlen($passkey) <= 256 && strpos($passkey, '$@$') === false && preg_match('/^[A-Za-z0-9_\-:.+=\/]+$/', $passkey);
	}

	private function site_key_from_url($url) {
		if (!$this->is_valid_site_url($url)) {
			return '';
		}
		$parts = wp_parse_url($url);
		$host = strtolower($parts['host']);
		$port = isset($parts['port']) ? ':' . intval($parts['port']) : '';
		$path = isset($parts['path']) ? '/' . trim($parts['path'], '/') : '';
		$path = $path === '/' ? '' : $path;
		return $host . $port . $path;
	}

	private function sanitize_imported_site_info($info) {
		$site_url = isset($info['site_url']) ? esc_url_raw((string) $info['site_url'], array('http', 'https')) : '';
		if (!$this->is_valid_site_url($site_url)) {
			return false;
		}
		$sanitized = array(
			'site_url' => $site_url,
			'site_name' => isset($info['site_name']) ? sanitize_text_field((string) $info['site_name']) : '',
			'admin_email' => isset($info['admin_email']) ? sanitize_email((string) $info['admin_email']) : '',
			'ipv4' => isset($info['ipv4']) ? sanitize_text_field((string) $info['ipv4']) : 'NONE',
			'ipv6' => isset($info['ipv6']) ? sanitize_text_field((string) $info['ipv6']) : 'NONE',
			'dns_record' => isset($info['dns_record']) && is_array($info['dns_record']) ? $this->sanitize_recursive_scalar_array($info['dns_record'], 3) : array(),
			'whois' => isset($info['whois']) && is_array($info['whois']) ? $this->sanitize_recursive_scalar_array($info['whois'], 4) : false,
			'site_manager_version' => isset($info['site_manager_version']) ? sanitize_text_field((string) $info['site_manager_version']) : '',
			'crypto_version' => isset($info['crypto_version']) ? intval($info['crypto_version']) : 0,
			'login_protocol' => isset($info['login_protocol']) ? intval($info['login_protocol']) : 1,
			'exported_at' => isset($info['exported_at']) ? sanitize_text_field((string) $info['exported_at']) : '',
			'home_url' => isset($info['home_url']) ? esc_url_raw((string) $info['home_url'], array('http', 'https')) : $site_url,
			'admin_url' => isset($info['admin_url']) ? esc_url_raw((string) $info['admin_url'], array('http', 'https')) : trailingslashit($site_url) . 'wp-admin/',
			'snapshot' => isset($info['snapshot']) && is_array($info['snapshot']) ? $this->sanitize_recursive_scalar_array($info['snapshot'], 4) : array(),
			'agent_capabilities' => isset($info['agent_capabilities']) && is_array($info['agent_capabilities']) ? $this->sanitize_recursive_scalar_array($info['agent_capabilities'], 3) : array(),
		);
		return $sanitized;
	}

	private function sanitize_recursive_scalar_array($value, $depth = 3) {
		if ($depth < 0) {
			return array();
		}
		if (!is_array($value)) {
			return is_scalar($value) ? sanitize_text_field((string) $value) : '';
		}
		$sanitized = array();
		$count = 0;
		foreach ($value as $key => $item) {
			if ($count >= 100) {
				break;
			}
			$clean_key = is_int($key) ? $key : preg_replace('/[^A-Za-z0-9_\\-]/', '', (string) $key);
			if ($clean_key === '' || $clean_key === null) {
				$clean_key = $count;
			}
			$sanitized[$clean_key] = is_array($item) ? $this->sanitize_recursive_scalar_array($item, $depth - 1) : (is_scalar($item) ? sanitize_text_field((string) $item) : '');
			$count++;
		}
		return $sanitized;
	}

	private function site_supports_hardened_login($site_info) {
		return !empty($site_info['login_protocol']) && intval($site_info['login_protocol']) >= 2;
	}

	private function token_uses_authenticated_crypto($token) {
		return is_string($token) && (strpos($token, 'v2:') === 0 || strpos($token, 'v1:') === 0);
	}

	private function hmac_token($token, $passkey, $algorithm = 'sha256') {
		if (!is_string($token) || $token === '' || !in_array($algorithm, array('sha1', 'sha256'), true)) {
			return false;
		}
		return bin2hex(hash_hmac($algorithm, $token, (string) $passkey, true));
	}

	private function parse_login_request($message, $token) {
		$payload = json_decode($message, true);
		if (json_last_error() === JSON_ERROR_NONE && is_array($payload)) {
			if (empty($payload['type']) || $payload['type'] !== 'MDT_SITE_LOGIN_REQUEST' || empty($payload['iat']) || !is_numeric($payload['iat']) || empty($payload['jti'])) {
				return false;
			}
			return array(
				'iat' => intval($payload['iat']),
				'jti' => sanitize_key((string) $payload['jti']),
				'aud' => isset($payload['aud']) ? esc_url_raw((string) $payload['aud'], array('http', 'https')) : '',
				'iss' => isset($payload['iss']) ? esc_url_raw((string) $payload['iss'], array('http', 'https')) : '',
			);
		}
		$msg_parts = explode('|', $message);
		if (count($msg_parts) != 2 || $msg_parts[0] != 'MDT_SITE_LOGIN_REQUEST' || !is_numeric($msg_parts[1])) {
			return false;
		}
		return array(
			'iat' => intval($msg_parts[1]),
			'jti' => hash('sha256', $token),
			'aud' => '',
			'iss' => '',
		);
	}

	private function consume_login_request_once($jti) {
		$jti = sanitize_key((string) $jti);
		if ($jti === '') {
			return false;
		}
		$key = 'mdt_site_login_replay_' . md5($jti);
		$now = time();
		$expires = $now + (2 * MINUTE_IN_SECONDS);
		$existing = intval(get_site_option($key, 0));
		if ($existing > $now) {
			return false;
		}
		if ($existing > 0) {
			delete_site_option($key);
		}
		return add_site_option($key, $expires);
	}

	private function normalize_login_audience($url) {
		if (!$this->is_valid_site_url($url)) {
			return '';
		}
		$parts = wp_parse_url($url);
		$scheme = strtolower($parts['scheme']);
		$host = strtolower($parts['host']);
		$port = isset($parts['port']) ? ':' . intval($parts['port']) : '';
		$path = isset($parts['path']) ? '/' . trim($parts['path'], '/') : '';
		$path = $path === '/' ? '' : $path;
		return $scheme . '://' . $host . $port . $path;
	}

	private function login_audience_matches($audience) {
		if ($audience === '') {
			return true;
		}
		$normalized_audience = $this->normalize_login_audience($audience);
		if ($normalized_audience === '') {
			return false;
		}
		$current_audiences = array_filter(array(
			$this->normalize_login_audience(get_site_url()),
			$this->normalize_login_audience(home_url()),
		));
		return in_array($normalized_audience, $current_audiences, true);
	}

	private function login_issuer_is_valid($issuer) {
		return $issuer === '' || $this->is_valid_site_url($issuer);
	}

	private function get_site_manager_login_user_id() {
		if (defined('MDT_DISALLOW_FILE_MODS_ADMINS') && is_array(MDT_DISALLOW_FILE_MODS_ADMINS) && count(MDT_DISALLOW_FILE_MODS_ADMINS) > 0) {
			foreach (MDT_DISALLOW_FILE_MODS_ADMINS as $admin_id) {
				$admin_id = intval($admin_id);
				if ($admin_id > 0 && get_user_by('id', $admin_id) && (is_super_admin($admin_id) || user_can($admin_id, 'manage_options'))) {
					return $admin_id;
				}
			}
		}
		$user_ids = get_users(array('login__in' => get_super_admins(), 'fields' => 'ID', 'number' => 1));
		if (!empty($user_ids)) {
			return intval($user_ids[0]);
		}
		$user_ids = get_users(array('role__in' => array('administrator'), 'fields' => 'ID', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1));
		return empty($user_ids) ? 0 : intval($user_ids[0]);
	}

	public static function get_server_ipv4() {
		set_error_handler(function ($errno, $errstr, $errfile, $errline) {
			// error was suppressed with the @-operator
			if (0 === error_reporting()) {
				return false;
			}
			throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
		});

		$ipv4 = 'NONE';
		if (function_exists('socket_create') && function_exists('socket_connect') && function_exists('socket_getsockname') && function_exists('socket_close')) {
			$sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
			try {
				socket_connect($sock, "8.8.8.8", 53);
				socket_getsockname($sock, $qname);
				socket_close($sock);
				$ipv4 = $qname;
			} catch (\Exception $ex) {
				$ipv4 = 'NONE';
			}
		}
		if (function_exists('fsockopen') && 'NONE' === $ipv4 && function_exists('stream_socket_get_name')) {
			try {
				$fp = fsockopen('tcp://8.8.8.8', 53, $errno, $errstr, 5);
				if (!$fp) {
					$ipv4 = "NONE";
				} else {
					$local_endpoint = stream_socket_get_name($fp, false); // 拿到本機請求的 socket 資源
					$ip_parts = explode(':', $local_endpoint);
					$ipv4 = current($ip_parts);
					fclose($fp);
				}
			} catch (\Exception $ex) {
				$ipv4 = 'NONE';
			}
		}
		restore_error_handler();
		return $ipv4;
	}

	public function get_whois($domain) {
		$site_url = esc_url_raw((string) $domain, array('http', 'https'));
		if (!$this->is_valid_site_url($site_url)) {
			return false;
		}
		$args = array(
			'headers' => array(
				'Authorization' => 'Bearer MXP_DEV:' . self::get_current_time(),
			),
			'sslverify' => true,
			'timeout' => 5,
		);
		$url = add_query_arg('site_url', $site_url, 'https://api.undo.im/wp-json/mxp_knockers/v1/app/whois');
		$response = wp_remote_post($url, $args);
		if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
			return false;
		}
		$body = json_decode(wp_remote_retrieve_body($response), true);
		return json_last_error() === JSON_ERROR_NONE && is_array($body) ? $body : false;
	}

	public static function get_server_ipv6() {
		set_error_handler(function ($errno, $errstr, $errfile, $errline) {
			// error was suppressed with the @-operator
			if (0 === error_reporting()) {
				return false;
			}
			throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
		});
		$ipv6 = 'NONE';
		// 如果有 v4 那就來問問看 v6
		if (function_exists('socket_create') && function_exists('socket_connect') && function_exists('socket_getsockname') && function_exists('socket_close')) {
			$sock = socket_create(AF_INET6, SOCK_DGRAM, SOL_UDP);
			try {
				//cloudflare ipv6 dns
				socket_connect($sock, "2606:4700:4700::1111", 53);
				socket_getsockname($sock, $qname);
				socket_close($sock);
				$ipv6 = $qname;
			} catch (\Exception $ex) {
				$ipv6 = 'NONE';
			}
		}
		if (function_exists('fsockopen') && 'NONE' === $ipv6 && function_exists('stream_socket_get_name')) {
			try {
				$fp = fsockopen('tcp://[2606:4700:4700::1111]', 53, $errno, $errstr, 5);
				if (!$fp) {
					$ipv6 = "NONE";
				} else {
					$local_endpoint = stream_socket_get_name($fp, false); // 拿到本機請求的 socket 資源
					if (preg_match('/\[(.*?)\]/', $local_endpoint, $matches)) {
						$ipv6 = $matches[1];
					}
					fclose($fp);
				}
			} catch (\Exception $ex) {
				$ipv6 = 'NONE';
			}
		}
		restore_error_handler();
		return $ipv6;
	}

	public static function get_current_time_via_http() {
		$response = wp_remote_get('http://google.com',
			array(
				'timeout' => 3,
				'redirection' => 0,
				'httpversion' => '1.1',
			)
		);
		if (!is_wp_error($response)) {
			$header = wp_remote_retrieve_headers($response);
			if (isset($header['date'])) {
				return array('status' => 200, 'success' => true, 'msg' => '', 'data' => strtotime($header['date']));
			} else {
				return array('status' => 500, 'success' => false, 'msg' => 'Header not found.');
			}
		} else {
			$error_message = $response->get_error_message();
			return array('status' => 500, 'success' => false, 'msg' => $error_message);
		}
	}

	public static function get_current_time_via_ntp() {
		if (!function_exists('socket_create') || !function_exists('socket_strerror') || !function_exists('socket_last_error') || !function_exists('socket_sendto') || !function_exists('socket_recvfrom') || !function_exists('socket_close')) {
			return array('status' => 500, 'success' => false, 'msg' => 'socket method not found.');
		}
		$ntpServer = 'time.google.com';
		$ntpPort = 123;
		$ntpPacket = "\x1b" . str_repeat("\0", 47);
		$socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		if ($socket === false) {
			return array('status' => 500, 'success' => false, 'msg' => socket_strerror(socket_last_error()));
		}
		if (function_exists('socket_set_option')) {
			socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, array('sec' => 3, 'usec' => 0));
		}
		if (!socket_sendto($socket, $ntpPacket, strlen($ntpPacket), 0, $ntpServer, $ntpPort)) {
			$message = socket_strerror(socket_last_error($socket));
			socket_close($socket);
			return array('status' => 500, 'success' => false, 'msg' => $message);
		}
		$fromNtpServer = '';
		$bytes = socket_recvfrom($socket, $fromNtpServer, 1024, 0, $ntpServer, $ntpPort);
		socket_close($socket);
		if ($bytes === false || strlen($fromNtpServer) < 44) {
			return array('status' => 500, 'success' => false, 'msg' => 'Invalid NTP response.');
		}
		$timestamp = ord($fromNtpServer[40]) * pow(2, 24) +
		ord($fromNtpServer[41]) * pow(2, 16) +
		ord($fromNtpServer[42]) * pow(2, 8) +
		ord($fromNtpServer[43]) - 2208988800;
		return array('status' => 200, 'success' => true, 'msg' => '', 'data' => $timestamp);
	}

	public static function get_current_time() {
		$current = self::get_current_time_via_ntp();
		if ($current['success']) {
			return $current['data'];
		} else {
			$current = self::get_current_time_via_http();
			if ($current['success']) {
				return $current['data'];
			} else {
				return time();
			}
		}
	}

	// 產生 32 bytes 的隨機密碼
	public static function generate_random_password() {
		$length = 32;
		return bin2hex(random_bytes($length));
	}

	public static function crypto_version() {
		return function_exists('sodium_crypto_secretbox') && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES') ? 2 : 1;
	}

	private static function normalize_crypto_key($password) {
		$password = (string) $password;
		if (preg_match('/^[a-f0-9]{64}$/i', $password)) {
			$key = hex2bin($password);
			if ($key !== false && strlen($key) === 32) {
				return $key;
			}
		}
		return hash('sha256', $password, true);
	}

	// 加密
	public static function encryp($message, $password = MDT_SITE_PASSKEY) {
		$message = (string) $message;
		$key = self::normalize_crypto_key($password);
		if (function_exists('sodium_crypto_secretbox') && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) {
			$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			$encrypted = sodium_crypto_secretbox($message, $nonce, $key);
			return 'v2:' . base64_encode($nonce . $encrypted);
		}
		return self::encryp_for_crypto_version($message, $password, 1);
	}

	private static function encryp_for_crypto_version($message, $password = MDT_SITE_PASSKEY, $crypto_version = 2) {
		$message = (string) $message;
		$key = self::normalize_crypto_key($password);
		if (intval($crypto_version) >= 2 && function_exists('sodium_crypto_secretbox') && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) {
			$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			$encrypted = sodium_crypto_secretbox($message, $nonce, $key);
			return 'v2:' . base64_encode($nonce . $encrypted);
		}
		if (!function_exists('openssl_encrypt')) {
			return false;
		}
		$iv_length = openssl_cipher_iv_length('aes-256-cbc');
		if ($iv_length === false) {
			return false;
		}
		$iv = random_bytes($iv_length);
		$encrypted = openssl_encrypt($message, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
		if ($encrypted === false) {
			return false;
		}
		$mac = hash_hmac('sha256', $iv . $encrypted, $key, true);
		return 'v1:' . base64_encode($iv . $mac . $encrypted);
	}

	private static function encryp_legacy($message, $password = MDT_SITE_PASSKEY) {
		$ivLength = openssl_cipher_iv_length('aes-256-cbc');
		if ($ivLength === false) {
			return false;
		}
		$iv = random_bytes($ivLength);
		$encrypted = openssl_encrypt((string) $message, 'aes-256-cbc', (string) $password, OPENSSL_RAW_DATA, $iv);
		if ($encrypted === false) {
			return false;
		}
		return base64_encode($encrypted . '::' . base64_encode($iv));
	}

	// 解密
	public static function decryp($message, $password = MDT_SITE_PASSKEY) {
		$message = (string) $message;
		$key = self::normalize_crypto_key($password);
		if (strpos($message, 'v2:') === 0) {
			if (!function_exists('sodium_crypto_secretbox_open') || !defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) {
				return false;
			}
			$decoded = base64_decode(substr($message, 3), true);
			if ($decoded === false || strlen($decoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
				return false;
			}
			$nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			$ciphertext = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			return sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
		}
		if (strpos($message, 'v1:') === 0) {
			if (!function_exists('openssl_decrypt')) {
				return false;
			}
			$decoded = base64_decode(substr($message, 3), true);
			$iv_length = openssl_cipher_iv_length('aes-256-cbc');
			if ($decoded === false || $iv_length === false || strlen($decoded) <= $iv_length + 32) {
				return false;
			}
			$iv = substr($decoded, 0, $iv_length);
			$mac = substr($decoded, $iv_length, 32);
			$ciphertext = substr($decoded, $iv_length + 32);
			$expected_mac = hash_hmac('sha256', $iv . $ciphertext, $key, true);
			if (!hash_equals($expected_mac, $mac)) {
				return false;
			}
			return openssl_decrypt($ciphertext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
		}
		return self::decryp_legacy($message, $password);
	}

	private static function decryp_legacy($message, $password = MDT_SITE_PASSKEY) {
		$decodedData = base64_decode((string) $message, true);
		if ($decodedData === false || strpos($decodedData, '::') === false) {
			return false;
		}
		list($ciphertext, $ivBase64) = explode('::', $decodedData, 2);
		$iv = base64_decode($ivBase64, true);
		if ($iv === false) {
			return false;
		}
		return openssl_decrypt($ciphertext, 'aes-256-cbc', (string) $password, OPENSSL_RAW_DATA, $iv);
	}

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

class MDTSiteManagerCLI {
	private function manager() {
		if (!isset($GLOBALS['mxp_site_manager']) || !($GLOBALS['mxp_site_manager'] instanceof MDTSiteManager)) {
			\WP_CLI::error('Site Manager is not loaded.');
		}
		return $GLOBALS['mxp_site_manager'];
	}

	private function site_setting_from_args($args, $assoc_args) {
		if (isset($assoc_args['file'])) {
			$path = (string) $assoc_args['file'];
			$site_setting = is_readable($path) ? file_get_contents($path) : false;
			if (!is_string($site_setting)) {
				\WP_CLI::error('Cannot read site setting file.');
			}
			return trim($site_setting);
		}
		$source = isset($args[0]) ? (string) $args[0] : '-';
		if ($source === '-') {
			$site_setting = stream_get_contents(STDIN);
			if (!is_string($site_setting) || trim($site_setting) === '') {
				\WP_CLI::error('Pass the site setting string, --file=<path>, or pipe it to STDIN.');
			}
			return trim($site_setting);
		}
		return trim($source);
	}

	private function row($data, $fields, $assoc_args) {
		$format = isset($assoc_args['format']) ? sanitize_key((string) $assoc_args['format']) : 'table';
		if (!in_array($format, array('table', 'json'), true)) {
			\WP_CLI::error('Unsupported format. Use table or json.');
		}
		if ($format === 'json') {
			\WP_CLI::line(wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
			return;
		}
		\WP_CLI\Utils\format_items('table', array($data), $fields);
	}

	public function export($args, $assoc_args) {
		$site_setting = $this->manager()->get_current_site_info();
		if ($site_setting === false) {
			\WP_CLI::error('Export failed.');
		}
		\WP_CLI::line($site_setting);
	}

	public function import($args, $assoc_args) {
		$manager = $this->manager();
		$site_key = $manager->update_site_info($this->site_setting_from_args($args, $assoc_args));
		if (!$site_key) {
			\WP_CLI::error('Import failed.');
		}
		$skip_pair = isset($assoc_args['skip-pair']);
		$result = array(
			'site_key' => (string) $site_key,
			'imported' => true,
			'pair_attempted' => !$skip_pair,
			'pair_success' => false,
			'pair_message' => $skip_pair ? 'Pair skipped.' : '',
		);
		if (!$skip_pair) {
			$pair = $manager->console->pair_site((string) $site_key);
			$result['pair_success'] = !empty($pair['success']);
			$result['pair_message'] = isset($pair['message']) ? (string) $pair['message'] : '';
		}
		$this->row($result, array('site_key', 'imported', 'pair_attempted', 'pair_success', 'pair_message'), $assoc_args);
		if (!$skip_pair && empty($result['pair_success'])) {
			\WP_CLI::error('Imported, but pairing failed: ' . $result['pair_message']);
		}
		\WP_CLI::success($skip_pair ? 'Imported.' : 'Imported and paired.');
	}

	public function pair($args, $assoc_args) {
		if (empty($args[0])) {
			\WP_CLI::error('Site key is required.');
		}
		$site_key = (string) $args[0];
		$pair = $this->manager()->console->pair_site($site_key);
		$result = array(
			'site_key' => $site_key,
			'pair_success' => !empty($pair['success']),
			'pair_message' => isset($pair['message']) ? (string) $pair['message'] : '',
		);
		$this->row($result, array('site_key', 'pair_success', 'pair_message'), $assoc_args);
		if (empty($pair['success'])) {
			\WP_CLI::error($result['pair_message']);
		}
		\WP_CLI::success('Paired.');
	}

	public function list($args, $assoc_args) {
		$payload = $this->manager()->console->dashboard_payload();
		$items = array();
		foreach ((array) $payload['sites'] as $site) {
			$items[] = array(
				'site_key' => isset($site['site_key']) ? $site['site_key'] : '',
				'site_name' => isset($site['site_name']) ? $site['site_name'] : '',
				'site_url' => isset($site['site_url']) ? $site['site_url'] : '',
				'status' => isset($site['status']) ? $site['status'] : '',
				'pair_status' => isset($site['pair_status']) ? $site['pair_status'] : '',
				'environment' => isset($site['environment']) ? $site['environment'] : '',
			);
		}
		$format = isset($assoc_args['format']) ? sanitize_key((string) $assoc_args['format']) : 'table';
		if (!in_array($format, array('table', 'json', 'csv', 'yaml', 'count'), true)) {
			\WP_CLI::error('Unsupported format.');
		}
		\WP_CLI\Utils\format_items($format, $items, array('site_key', 'site_name', 'site_url', 'status', 'pair_status', 'environment'));
	}
}

$GLOBALS['mxp_site_manager_cli_command'] = null;
if (defined('WP_CLI') && WP_CLI) {
	$GLOBALS['mxp_site_manager_cli_command'] = \WP_CLI::add_command('mxp-site-manager', __NAMESPACE__ . '\\MDTSiteManagerCLI');
}

$GLOBALS['mxp_site_manager'] = $mxp_site_manager = new MDTSiteManager();
register_activation_hook(__FILE__, array($mxp_site_manager, 'activated'));
// register_deactivation_hook(__FILE__, array($mxp_site_manager, 'deactivated'));