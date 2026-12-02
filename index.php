<?php
/**
 * Plugin Name: Dev Tools - Mxp.TW
 * Plugin URI: https://www.mxp.tw/plugins/mxp-dev-tools/
 * Description: A collection of Mxp.TW development tools and frequently used WordPress features.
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

if (!defined('WPINC')) {
	die;
}
require_once __DIR__ . '/includes/class-package.php';
register_mxp_dev_tools_textdomain(__FILE__);

// 分割檔案大小的數量
if (!defined('MDT_PACK_LARGE_SPLIT_NUM')) {
	define('MDT_PACK_LARGE_SPLIT_NUM', 200);
}
// 暫存資料夾要放 /tmp 還是上傳目錄？預設 /tmp
if (!defined('MDT_TMP_DIR')) {
	define('MDT_TMP_DIR', 'TMP');
}

require_once __DIR__ . '/includes/bootstrap/main.php';

class MxpDevTools {
	use PluginsList;
	use DatabaseOptimize;
	use SearchReplace;
	use Utility;
	use PluginReplace;
	use MxpDevToolsDiagnostics;
	use MxpDevToolsDatabasePages;
	use MxpDevToolsContentTools;
    static $VERSION = MDTPackage::VERSION;
	private $themeforest_api_base_url = 'https://api.envato.com/v3';
	protected static $instance = null;
	public $plugin_slug = 'mxp_wp_dev_tools';
	private $installed_plugins = null;
	private function __construct() {
		$this->init();
	}

	public function init() {
		// index.php
		add_filter('auto_update_plugin', array($this, 'enable_plugin_auto_updates'), 11, 2);
		// 有其他外掛加入自動更新時也一並加入
		add_filter("pre_update_site_option_auto_update_plugins", array($this, 'pre_update_site_option_auto_update_plugins'), 11, 4);
		add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'add_action_links'));
		add_action('admin_init', array($this, 'mxp_init_author_plugins_table'));
		add_action('admin_enqueue_scripts', array($this, 'load_assets'));
		if (is_multisite()) {
			add_action('network_admin_menu', array($this, 'create_plugin_menu'));
		} else {
			add_action('admin_menu', array($this, 'create_plugin_menu'));
		}
		// 拆至 includes/plugins-list.php
		add_filter('plugin_action_links', array($this, 'modify_action_link'), 11, 4);
		add_filter('plugin_action_links', array($this, 'mxp_add_plugin_download_link'), 11, 4);
		add_action('wp_ajax_mxp_install_plugin', array($this, 'mxp_ajax_install_plugin'));
		add_action('wp_ajax_mxp_install_plugin_from_url', array($this, 'mxp_ajax_install_plugin_from_url'));
		add_action('wp_ajax_mxp_activate_plugin', array($this, 'mxp_ajax_activate_plugin'));
		add_action('wp_ajax_mxp_install_theme', array($this, 'mxp_ajax_install_theme'));
		add_action('wp_ajax_mxp_current_plugin_download', array($this, 'mxp_ajax_current_plugin_download_action'));
		// 拆至 includes/db-optimize.php
		add_action('wp_ajax_mxp_ajax_mysqldump', array($this, 'mxp_ajax_mysqldump'));
		add_action('wp_ajax_mxp_ajax_mysqldump_large', array($this, 'mxp_ajax_mysqldump_large'));
		add_action('wp_ajax_mxp_background_pack', array($this, 'mxp_ajax_background_pack_action'));
		add_action('wp_ajax_mxp_background_pack_batch_mode', array($this, 'mxp_ajax_background_pack_action_batch_mode'));
		add_action('wp_ajax_mxp_ajax_db_optimize', array($this, 'mxp_ajax_db_optimize'));
		add_action('wp_ajax_mxp_ajax_db_optimize_postmeta', array($this, 'mxp_ajax_db_optimize_postmeta'));
		add_action('wp_ajax_mxp_ajax_db_optimize_usermeta', array($this, 'mxp_ajax_db_optimize_usermeta'));
		add_action('wp_ajax_mxp_ajax_clean_orphan', array($this, 'mxp_ajax_clean_orphan'));
		add_action('wp_ajax_mxp_ajax_clean_mxpdev', array($this, 'mxp_ajax_clean_mxpdev'));
		add_action('wp_ajax_mxp_ajax_reset_user_metabox', array($this, 'mxp_ajax_reset_user_metabox'));
		add_action('wp_ajax_mxp_ajax_set_autoload_no', array($this, 'mxp_ajax_set_autoload_no'));
		add_action('wp_ajax_mxp_ajax_reset_wp', array($this, 'mxp_ajax_reset_wp'));
		// 拆至 includes/search-replace.php
		add_action('wp_ajax_mxp_ajax_search_replace_db', array($this, 'mxp_ajax_search_replace_db'));
		// 拆至 includes/plugin-replace.php
		add_action('wp_ajax_mxp_upload_replace_package', array($this, 'mxp_ajax_upload_replace_package'));
		add_action('wp_ajax_mxp_confirm_replace', array($this, 'mxp_ajax_confirm_replace'));
		add_action('wp_ajax_mxp_replace_set_status', array($this, 'mxp_ajax_replace_set_status'));
		add_action('wp_ajax_mxp_replace_rollback', array($this, 'mxp_ajax_replace_rollback'));
	}

	public static function get_instance() {
		if (!isset(self::$instance) && is_super_admin()) {
			self::$instance = new self;
		}
		return self::$instance;
	}

	public function load_assets() {
		$plugin_url = plugin_dir_url(__FILE__);
		$plugin_pages = array_column($this->admin_screen_definitions(), 'slug');
		if (MDTAdminScreenRegistry::is_current_page($plugin_pages)) {
			enqueue_mxp_dev_tools_admin_table_styles(__FILE__);
			wp_enqueue_style(
				'mxp-dev-tools-admin-navigation',
				$plugin_url . 'includes/assets/css/common/admin-navigation.css',
				array(),
				self::$VERSION
			);
		}
		wp_register_script($this->plugin_slug . '-ajax-helpers', $plugin_url . 'includes/assets/js/common/mxp-ajax-helpers.js', array('wp-i18n'), self::$VERSION, false);
		wp_register_script($this->plugin_slug . '-plugins-list', $plugin_url . 'includes/assets/js/plugins-list/app.js', array('jquery', 'wp-i18n', $this->plugin_slug . '-ajax-helpers'), self::$VERSION, false);
		wp_register_script($this->plugin_slug . '-themeforest-list', $plugin_url . 'includes/assets/js/themeforest-list/app.js', array('jquery', 'wp-i18n', $this->plugin_slug . '-ajax-helpers'), self::$VERSION, false);
		wp_register_script($this->plugin_slug . '-search-plugins', $plugin_url . 'includes/assets/js/search-plugins/app.js', array('jquery', 'wp-i18n', $this->plugin_slug . '-ajax-helpers'), self::$VERSION, false);
		wp_register_script($this->plugin_slug . '-db-search-replace', $plugin_url . 'includes/assets/js/search-replace/app.js', array('jquery', 'wp-i18n'), self::$VERSION, false);
		wp_register_script($this->plugin_slug . '-db-optimize', $plugin_url . 'includes/assets/js/db-optimize/app.js', array('jquery', 'wp-i18n'), self::$VERSION, false);
		wp_register_script($this->plugin_slug . '-dashboard', $plugin_url . 'includes/assets/js/dashboard/app.js', array('jquery', 'wp-i18n'), self::$VERSION, false);
		wp_register_script($this->plugin_slug . '-plugin-replace', $plugin_url . 'includes/assets/js/plugin-replace/app.js', array('jquery', 'wp-i18n', $this->plugin_slug . '-ajax-helpers'), self::$VERSION, false);
		wp_register_script('jquery-ui-datepicker-google', $plugin_url . 'includes/assets/js/main/vendor/jquery-ui-1.13.2.min.js', array('jquery'), self::$VERSION, false);
		wp_register_script('jquery-ui-datepicker-google-i18n', $plugin_url . 'includes/assets/js/main/vendor/jquery-ui-i18n-1.11.2.min.js', array('jquery-ui-datepicker-google'), self::$VERSION, false);
		wp_register_style('jquery-ui-datepicker-style', $plugin_url . 'includes/assets/css/main/vendor/jquery-ui-smoothness-1.13.2.css', array(), self::$VERSION);
		$localized_scripts = array(
			$this->plugin_slug . '-ajax-helpers',
			$this->plugin_slug . '-plugins-list',
			$this->plugin_slug . '-themeforest-list',
			$this->plugin_slug . '-search-plugins',
			$this->plugin_slug . '-db-search-replace',
			$this->plugin_slug . '-db-optimize',
			$this->plugin_slug . '-dashboard',
			$this->plugin_slug . '-plugin-replace',
		);
		foreach ($localized_scripts as $handle) {
			wp_set_script_translations($handle, 'mxp-dev-tools', __DIR__ . '/languages');
		}
	}

	private function admin_screen_definitions() {
		$capability = MDTAdministrativeAccessPolicy::main_menu_capability();
		$definitions = array(
			array('type' => 'top', 'page_title' => __('Mxp.TW Developer Toolbox', 'mxp-dev-tools'), 'menu_title' => __('Developer Toolbox', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => $this->plugin_slug, 'callback' => array($this, 'main_page_cb'), 'icon' => 'dashicons-admin-generic', 'category' => 'overview', 'risk' => 'change'),
			array('parent' => $this->plugin_slug, 'page_title' => __('Plugin Search', 'mxp-dev-tools'), 'menu_title' => __('Plugin Search', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => 'mxp-search-plugins', 'callback' => array($this, 'searchplugin_page_cb'), 'category' => 'plugins', 'risk' => 'read'),
			array('parent' => $this->plugin_slug, 'page_title' => 'Themeforest List', 'menu_title' => 'Themeforest List', 'capability' => $capability, 'slug' => 'mxp-themeforest-list', 'callback' => array($this, 'themeforest_page_cb'), 'category' => 'plugins', 'risk' => 'change'),
			array('parent' => $this->plugin_slug, 'page_title' => __('Theme Packaging Tool', 'mxp-dev-tools'), 'menu_title' => __('Theme Packaging Tool', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => 'mxp-theme-archive', 'callback' => array($this, 'themearchive_page_cb'), 'category' => 'plugins', 'risk' => 'change'),
			array('parent' => $this->plugin_slug, 'page_title' => __('Plugin/Theme Replacement', 'mxp-dev-tools'), 'menu_title' => __('Plugin/Theme Replacement', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => 'mxp-plugin-replace', 'callback' => array($this, 'pluginreplace_page_cb'), 'category' => 'plugins', 'risk' => 'destructive'),
			array('parent' => $this->plugin_slug, 'page_title' => __('Change Content Author', 'mxp-dev-tools'), 'menu_title' => __('Change Content Author', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => 'mxp-change-post-owner', 'callback' => array($this, 'changepostowner_page_cb'), 'category' => 'content', 'risk' => 'destructive'),
			array('parent' => $this->plugin_slug, 'page_title' => __('View Site Settings', 'mxp-dev-tools'), 'menu_title' => __('View Site Settings', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => 'mxp-get-wp-config', 'callback' => array($this, 'getwpconfig_page_cb'), 'category' => 'diagnostics', 'risk' => 'read'),
		);
		if (function_exists('phpinfo')) {
			$definitions[] = array('parent' => $this->plugin_slug, 'page_title' => __('Server PHP Settings', 'mxp-dev-tools'), 'menu_title' => __('Server PHP Settings', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => 'mxp-get-php-info', 'callback' => array($this, 'getphpinfo_page_cb'), 'category' => 'diagnostics', 'risk' => 'read');
		}
		$definitions[] = array('parent' => $this->plugin_slug, 'page_title' => __('View Recently Modified Files', 'mxp-dev-tools'), 'menu_title' => __('View Recently Modified Files', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => 'mxp-recently-mod_files', 'callback' => array($this, 'recentlymodfiles_page_cb'), 'category' => 'diagnostics', 'risk' => 'read');
		$definitions[] = array('parent' => $this->plugin_slug, 'page_title' => __('Browse and Export Databases', 'mxp-dev-tools'), 'menu_title' => __('Browse and Export Databases', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => 'mxp-db-op-methods', 'callback' => array($this, 'dbopmethods_page_cb'), 'category' => 'database', 'risk' => 'read');
		$definitions[] = array('parent' => $this->plugin_slug, 'page_title' => __('Database Search and Replace', 'mxp-dev-tools'), 'menu_title' => __('Database Search and Replace', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => 'mxp-db-replace-methods', 'callback' => array($this, 'dbreplacemethods_page_cb'), 'category' => 'database', 'risk' => 'destructive');
		$definitions[] = array('parent' => $this->plugin_slug, 'page_title' => __('WP Database Optimization', 'mxp-dev-tools'), 'menu_title' => __('WP Database Optimization', 'mxp-dev-tools'), 'capability' => $capability, 'slug' => 'mxp-wpdb-optimize-methods', 'callback' => array($this, 'wpdboptimizemethods_page_cb'), 'category' => 'database', 'risk' => 'destructive');
		return $definitions;
	}

	public function create_plugin_menu() {
		MDTAdminScreenRegistry::instance()->register_many('main', $this->admin_screen_definitions());
	}

	public function add_action_links($links) {
		$mxp_links = array(
			'<a href="' . esc_url(admin_url('admin.php?page=mxp_wp_dev_tools')) . __('"><font color=red>Configure here</font></a>', 'mxp-dev-tools'),
		);
		return array_merge($links, $mxp_links);
	}

	public function main_page_cb() {
		$this->page_wraper(__('Developer Toolbox', 'mxp-dev-tools'), function () {
			echo MDTAdminView::tool_directory(
				MDTAdminScreenRegistry::instance()->definitions('main'),
				MDTAdminScreenRegistry::current_page_slug()
			);
			echo '<section class="mxp-toolbox-plugins"><h2>' . esc_html__('Development Plugins', 'mxp-dev-tools') . '</h2>';
			require_once dirname(__FILE__) . '/includes/class_plugins_list_table.php';

			$plugins_list = new \Mxp_Plugins_List_Table();
			$plugins_list->prepare_items();
			echo '<div class="mxp-admin-table-scroll mxp-plugins-list-table">';
			$plugins_list->display();
			echo '</div>';
			wp_localize_script($this->plugin_slug . '-plugins-list', 'Mxp_AJAX', array(
				'ajaxurl' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('mxp-ajax-nonce-for-plugin-list'),
			));

			wp_enqueue_script($this->plugin_slug . '-plugins-list');
			echo '</section>';
		});
	}
	public function mxp_init_author_plugins_table($args) {
		add_filter('install_plugins_table_api_args_mxp-plugins', function ($args) {
			global $paged;
			return [
				'page' => $paged,
				'per_page' => 100,
				'locale' => get_user_locale(),
				'author' => 'mxp',
			];
		});
		add_filter('install_plugins_nonmenu_tabs', function ($tabs) {
			$tabs[] = 'mxp-plugins';
			return $tabs;
		});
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

add_action('plugins_loaded', array('\MxpDevTools\MxpDevTools', 'get_instance'));
register_activation_hook(__FILE__, array('\MxpDevTools\MxpDevTools', 'activated'));
