<?php
/**
 * Plugin Name: Dev Tools: Site Manager - Mxp.TW
 * Plugin URI: https://www.mxp.tw/plugins/mxp-dev-tools/
 * Description: Manage multiple WordPress sites from one secure operations console.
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

// 是否顯示此外掛於外掛清單上
if (!defined('MDT_SITEMANAGER_DISPLAY')) {
	if (defined('MDT_DISALLOW_FILE_MODS') && MDT_DISALLOW_FILE_MODS == true) {
		define('MDT_SITEMANAGER_DISPLAY', false);
	} else {
		define('MDT_SITEMANAGER_DISPLAY', true);
	}
}

// 紀錄在哪個欄位的名稱
if (!defined('MDT_SITES_INFO_KEY')) {
	define('MDT_SITES_INFO_KEY', 'mxp_dev_sites_info_db');
}

require_once __DIR__ . '/includes/bootstrap/site-manager.php';

class MDTSiteManager {
	use MDTSiteManagerAdmin;
	use MDTSiteManagerSiteProtocol;
	use MDTSiteManagerTransport;
	use MDTSiteManagerLifecycle;

	public $plugin_slug = 'mdt-site-manager';
	public $console;
    static $VERSION = MDTPackage::VERSION;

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

}
if (!defined('MDT_SITE_PASSKEY')) {
	define('MDT_SITE_PASSKEY', MDTSiteManager::site_passkey());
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