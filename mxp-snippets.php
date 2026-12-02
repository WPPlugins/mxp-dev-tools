<?php
/**
 * Plugin Name: Dev Tools: Snippets - Mxp.TW
 * Plugin URI: https://www.mxp.tw/plugins/mxp-dev-tools/
 * Description: Configurable WordPress behavior, security, privacy, login, and maintenance snippets.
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

require_once __DIR__ . '/includes/bootstrap/snippets.php';

class MDTSnippets {
	use MDTSnippetsCorePolicy;
	use MDTSnippetsLoginAdmin;
	use MDTSnippetsContentPolicy;
	use MDTSnippetsPrivacyPolicy;
	use MDTSnippetsDiagnostics;
	use MDTSnippetsDomainExpiry;

	private $comment_policy;
	private $ping_policy;
	private $honeypot;
	private $security_monitor;
	private $user_session_manager;
	private $two_factor_integration;
	private $page_cache;
	private $page_cache_admin;
	private $honeypot_integrations = array();
	private $login_logo_url = '';

	public function __construct() {
		$this->ping_policy = new MDTPingPolicy(
			MDT_DISABLE_TRACKBACKS,
			MDT_ALLOW_EXTERNAL_PINGBACKS
		);
		$this->comment_policy = new MDTCommentPolicy(
			MDT_ENABLE_COMMENT_DEFAULT_CLOSED,
			MDT_COMMENT_DEFAULT_OPEN_POST_TYPES
		);
		$this->user_session_manager = new MDTUserSessionManager(MDT_DISALLOW_CONCURRENT_USER_SESSIONS);
		$this->page_cache = new MDTPageCache();
		$this->page_cache_admin = new MDTPageCacheAdmin($this->page_cache);
		if (MDT_ENABLE_SECURITY_MONITOR) {
			$this->security_monitor = new MDTSecurityMonitor();
		}
		$honeypot_enabled = MDT_ENABLE_LOGIN_FORM_PROTECTION
			|| MDT_ENABLE_COMMENT_FORM_PROTECTION
			|| MDT_ENABLE_WOOCOMMERCE_HONEYPOT
			|| MDT_ENABLE_CONTACT_FORM_7_HONEYPOT
			|| MDT_ENABLE_TWO_FACTOR_INTEGRATION;
		if ($honeypot_enabled) {
			$this->honeypot = new MDTHoneypot();
			$comment_router = new MDTHoneypotCommentRouter($this->honeypot);
			$registry = new MDTHoneypotIntegrationRegistry($this->honeypot, $comment_router);
			$this->honeypot_integrations = $registry->register_all(array(
				new MDTHoneypotWordPressForms(
					MDT_ENABLE_LOGIN_FORM_PROTECTION,
					MDT_ENABLE_COMMENT_FORM_PROTECTION
				),
				new MDTHoneypotWooCommerce(MDT_ENABLE_WOOCOMMERCE_HONEYPOT),
				new MDTHoneypotContactForm7(MDT_ENABLE_CONTACT_FORM_7_HONEYPOT),
			));
		}
		if (MDT_ENABLE_TWO_FACTOR_INTEGRATION) {
			$this->two_factor_integration = new MDTTwoFactorIntegration($this->honeypot);
		}
		// 註冊程式碼片段的勾點
		$this->add_hooks();
	}

	public function add_hooks() {
		add_action('plugins_loaded', array($this, 'plugins_loaded_action'));
		add_filter('plugin_action_links', array($this, 'modify_action_link'), 11, 4);
		// 隱藏 Freemius 的擾人通知
		if (class_exists('Freemius')) {
			remove_all_actions('admin_notices');
			remove_all_actions('network_admin_notices');
			remove_all_actions('all_admin_notices');
			remove_all_actions('user_admin_notices');
		}
		add_action('pre_current_active_plugins', array($this, 'plugin_display_none'));
		add_filter('site_transient_update_plugins', array($this, 'disable_this_plugin_updates'), 11, 1);
		// 有其他外掛加入自動更新時也一並加入
		add_filter("pre_update_site_option_auto_update_plugins", array($this, 'pre_update_site_option_auto_update_plugins'), 11, 4);
		// v5.8.0 後提供的客製化更新勾點
		// add_filter("update_plugins_snippets.dev.mxp.tw", array($this, 'update_plugins_snippets'), 11, 4);
		// 限制後台 Heartbeat 最短間隔，避免多分頁把文章、訂單鎖定輪詢放大成伺服器負載
		if (is_admin()) {
			add_filter('heartbeat_settings', array($this, 'heartbeat_settings'), PHP_INT_MAX, 1);
			add_action('admin_enqueue_scripts', array($this, 'enqueue_legacy_heartbeat_control'), PHP_INT_MAX);
			add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_table_styles'));
		}
		// 公開前台不需要 Core Heartbeat；在 enqueue 結束與 footer 列印前各清除一次，涵蓋延遲 enqueue
		if (MDT_DISABLE_FRONTEND_HEARTBEAT) {
			add_action('wp_enqueue_scripts', array($this, 'disable_frontend_heartbeat'), PHP_INT_MAX);
			add_action('wp_print_footer_scripts', array($this, 'disable_frontend_heartbeat'), 9);
		}


		if (MDT_ENABLE_OPTIMIZE_THEME) {
			// 主題相關最佳化
			add_action('after_setup_theme', array($this, 'optimize_theme_setup'));
		}
		if (MDT_DISABLE_IMAGE_SIZE) {
			// 取消縮圖機制
			add_filter('wp_get_attachment_metadata', array($this, 'remove_attachment_metadata_size'), 11, 2);
			add_filter('intermediate_image_sizes', '__return_empty_array');
			add_filter('intermediate_image_sizes_advanced', '__return_empty_array');
			add_filter('fallback_intermediate_image_sizes', '__return_empty_array');
			// 禁用 WC 背景縮圖功能
			add_filter('woocommerce_background_image_regeneration', '__return_false');
		}
		// 取消預設 2560 寬高限制
		add_filter('big_image_size_threshold', '__return_false');
		if (MDT_ADD_IMAGE_CONTENT) {
			// 上傳檔案時判斷為圖片時自動加上標題、替代標題、摘要、描述等內容
			add_action('add_attachment', array($this, 'set_image_meta_upon_image_upload'));
		}
		// 修改「網站遭遇技術性問題」通知信收件人
		add_filter('recovery_mode_email', array($this, 'change_recovery_mode_email'), 11, 2);
		// 去除有管理權限之外人的通知訊息
		add_action('admin_head', array($this, 'hide_update_msg_non_admins'), 1);
		// 開啟隱私權頁面修改權限
		add_filter('map_meta_cap', array($this, 'add_privacy_page_edit_cap'), 10, 4);
		// Contact Form 7 強化功能
		add_action('admin_init', array($this, 'cf7_optimize'));
		// 刪除文章前的防呆提醒機制
		add_action('admin_footer', array($this, 'delete_post_confirm_action'));
		// 限制上傳大小以及轉正JPG影像（如果有EXIF資訊的話）https://www.mxp.tw/9318/
		add_filter('wp_handle_upload_prefilter', array($this, 'image_size_and_image_orientation'));
		// 預設不直接更新大版本，僅安全性版本更新
		add_filter('allow_major_auto_core_updates', '__return_false');
		// 每次更新完後檢查 xmlrpc.php | install.php 還在不在，在就砍掉，避免後患
		add_action('upgrader_process_complete', array($this, 'check_files_after_upgrade_action'), 10, 2);
		if (MDT_HIDE_COMMENT_URL) {
			// 遮蔽所有留言中留言人提供的網址
			add_filter('get_comment_author_url', array($this, 'hide_comment_author_url'), 11, 3);
		}
		if (MDT_DISABLE_SELF_PING) {
			// 停用自己站內的引用
			add_action('pre_ping', array($this, 'disable_self_ping'), 11, 3);
		}
		if (MDT_XMLRPC_DISABLE) {
			//預設關閉 XML_RPC
			add_filter('xmlrpc_enabled', '__return_false');
		}
		if (MDT_ENABLE_SECURITY_HEADERS) {
			// 輸出 X-Frame-Options HTTP Header
			add_action('send_headers', 'send_frame_options_header', 10, 0);
			// 輸出安全性的 HTTP 標頭
			add_filter('wp_headers', array($this, 'add_security_headers'));
		}
		// 關閉 HTTP Header 中出現的 Links
		add_filter('oembed_discovery_links', '__return_null');
		remove_action('wp_head', 'rest_output_link_wp_head', 10);
		remove_action('template_redirect', 'rest_output_link_header', 11);
		remove_action('template_redirect', 'wp_shortlink_header', 11);
		if (MDT_DISABLE_REST_INDEX) {
			// 關閉 wp-json 首頁顯示的 API 清單
			add_filter('rest_index', array($this, 'rest_response_empty_array'), 11, 1);
		}
		if (MDT_DISABLE_NO_AUTH_ACCESS_REST_USER) {
			// 在 REST 驗證完成後統一擋下匿名 Users API，避免空資料仍洩露筆數、ID 是否存在與查詢命中狀態。
			add_filter('rest_pre_dispatch', array($this, 'block_unauthenticated_rest_users'), 10, 3);
		}
		if (MDT_HIDE_AUTHOR_LINK) {
			// 以公開顯示名稱的專用搜尋取代作者彙整頁，避免重新暴露 user_nicename 或數字 ID。
			add_filter('author_link', array($this, 'hide_author_link'), 3, 100);
			add_filter('query_vars', array($this, 'register_public_author_query_var'));
			add_action('pre_get_posts', array($this, 'prepare_public_author_search'));
			add_filter('posts_search', array($this, 'replace_public_author_search_clause'), 10, 2);
			add_action('template_redirect', array($this, 'redirect_hidden_author_archive'), 1);
			add_filter('wp_sitemaps_add_provider', array($this, 'hide_author_sitemap_provider'), 10, 2);
		}
		if (MDT_HIDE_AUTHOR_NAME) {
			// 同時涵蓋傳統佈景、區塊佈景與 oEmbed；各入口共用相同的公開顯示名規則。
			add_filter('the_author', array($this, 'hide_author_name'), 11, 1);
			add_filter('get_the_author_display_name', array($this, 'hide_author_display_name'), 11, 3);
			add_filter('get_comment_author', array($this, 'hide_comment_author_name'), 11, 3);
			add_filter('rest_prepare_comment', array($this, 'hide_rest_comment_author'), 11, 3);
		}
		if (MDT_HIDE_AUTHOR_NAME || MDT_HIDE_AUTHOR_LINK) {
			add_filter('oembed_response_data', array($this, 'hide_oembed_author'), 20, 4);
		}
		if (MDT_DISABLE_AVATAR) {
			// 取消站內的全球大頭貼功能，全改為預設大頭貼
			add_filter('pre_get_avatar_data', array($this, 'empty_avatar_data'), PHP_INT_MAX, 2);
		}
		// 內對外請求管制方法
		add_filter("pre_http_request", array($this, "block_external_request"), 11, 3);
		if (MDT_DISABLE_SITE_HEALTH) {
			// 關閉 site health 檢測功能
			add_filter('site_status_tests', '__return_empty_array', 100, 1);
			add_filter('debug_information', '__return_empty_array', 100, 1);
		}
		if (MDT_OVERWRITE_EMAIL) {
			// 全部信件轉寄功能
			add_filter('wp_mail', array($this, 'overwrite_wp_mail_receiver'), 11, 1);
		}
		// 給內建的檔案編輯鎖多一點彈性，可以指定管理員開放
		add_action('init', array($this, 'overwrite_file_mods'));
		add_filter('file_mod_allowed', array($this, 'filter_file_mod_allowed'), 9999999, 2);
		// 鎖定對總管理員的保護操作
		add_filter('user_row_actions', array($this, 'filter_user_row_actions'), 11, 2);
		add_filter('ms_user_row_actions', array($this, 'filter_user_row_actions'), 11, 2);
		add_filter('get_edit_user_link', array($this, 'get_edit_user_link'), 11, 2);
		if (MDT_SHOW_IDS) {
			add_action('admin_enqueue_scripts', array($this, 'enqueue_ids_column_style'));
			// 客製化CPT等的ID
			add_action('admin_init', array($this, 'add_custom_object_ids'));
			// 文章的ID
			add_filter('manage_posts_columns', array($this, 'add_ids_column'));
			add_action('manage_posts_custom_column', array($this, 'add_ids_value'), 10, 2);
			// 頁面的ID
			add_filter('manage_pages_columns', array($this, 'add_ids_column'));
			add_action('manage_pages_custom_column', array($this, 'add_ids_value'), 10, 2);
			// 媒體庫的ID
			add_filter('manage_media_columns', array($this, 'add_ids_column'));
			add_action('manage_media_custom_column', array($this, 'add_ids_value'), 10, 2);
			// For Link Management.
			add_filter('manage_link-manager_columns', array($this, 'add_ids_column'));
			add_action('manage_link_custom_column', array($this, 'add_ids_value'), 10, 2);
			// 分類的ID
			add_action('manage_edit-link-categories_columns', array($this, 'add_ids_column'));
			add_filter('manage_link_categories_custom_column', array($this, 'add_return_ids_value'), 10, 3);
			// 使用者的ID
			add_action('manage_users_columns', array($this, 'add_ids_column'));
			add_filter('manage_users_custom_column', array($this, 'add_return_ids_value'), 10, 3);
			// 留言的ID
			add_action('manage_edit-comments_columns', array($this, 'add_ids_column'));
			add_action('manage_comments_custom_column', array($this, 'add_ids_value'),
				10, 2);
		}
		// 預設改變登入上方帶入連結與文字標題
		add_filter('login_headerurl', array($this, 'login_page_url'));
		add_filter('login_headertext', array($this, 'login_page_url_title'));
		if (MDT_ENABLE_LOGIN_REDIRECT) {
			add_filter('login_redirect', array($this, 'login_redirect'), 11, 3);
		}
		$this->login_logo_url = $this->normalize_login_logo_url(MDT_LOGINPAGE_LOGO_URL);
		if ($this->login_logo_url !== '') {
			add_action('login_enqueue_scripts', array($this, 'login_css_enqueues'));
		}
		// 快速更改系統管理員信箱
		if (MDT_ADMIN_EMAIL != '' && filter_var(MDT_ADMIN_EMAIL, FILTER_VALIDATE_EMAIL)) {
			delete_option("adminhash");
			delete_option("new_admin_email");
			add_filter('send_site_admin_email_change_email', '__return_false', 11, 3);
			if (get_option('admin_email') != MDT_ADMIN_EMAIL) {
				add_action('init', array($this, 'update_admin_email'));
			}
		}
		// 預設關閉使用者註冊
		if (MDT_USER_CAN_REG != get_option('users_can_register')) {
			update_option('users_can_register', MDT_USER_CAN_REG !== 0 ? 1 : 0);
		}
		// 設定 Cron 來回報網站狀態
		add_filter('cron_schedules', array($this, 'add_cron_schedules'));
		add_action('mxp_site_health_report_cron', array($this, 'mxp_site_health_report_cron_action'));
		// 網域到期檢查：查詢層在 includes/class-domain-expiry.php，這裡只負責 WP hooks
		add_action('mxp_domain_expiry_check_cron', array($this, 'domain_expiry_cron_action'));
		add_action('wp_dashboard_setup', array($this, 'domain_expiry_dashboard_setup'));
		add_action('admin_post_mxp_domain_expiry_refresh', array($this, 'domain_expiry_manual_refresh'));
		add_action('admin_post_mxp_domain_expiry_detail', array($this, 'domain_expiry_detail'));
		add_action('admin_post_mxp_domain_expiry_observed_hosts', array($this, 'domain_expiry_observed_hosts_detail'));
		add_action('admin_post_mxp_domain_expiry_delete_observed_host', array($this, 'domain_expiry_delete_observed_host'));
		add_action('init', array($this, 'domain_expiry_observe_current_host'), 20);
		// 顯示使用者帳號的註冊時間，移植此款外掛 https://tw.wordpress.org/plugins/recently-registered/
		if (MDT_ENABLE_RECENTLY_REGISTERED) {
			add_action('admin_init', array($this, 'recently_registered'));
		}
		if (MDT_HIDE_CUSTOMIZE_LINK) {
			add_action('admin_menu', array($this, 'remove_customize_link'));
		}
		if (MDT_HIDE_FRONTEND_ADMIN_BAR) {
			add_action('admin_bar_menu', array($this, 'hide_frontend_admin_bar'), 99999, 1);
		}

		// 清除 OPCache 快取方法
		if ((isset($_REQUEST['opcache_reset']) || isset($_REQUEST['flush_opcache']) || isset($_REQUEST['opcache_flush']) || isset($_REQUEST['debug'])) && function_exists('opcache_reset')) {
			opcache_reset();
		}
		if (defined('MDT_DISALLOW_FILE_MODS_ADMINS') && is_array(MDT_DISALLOW_FILE_MODS_ADMINS)) {
			add_filter('users_list_table_query_args', array($this, 'filter_user_query_qrgs'), 99999, 1);
			add_filter('map_meta_cap', array($this, 'restrict_user_editing'), 99999, 4);
			add_filter('pre_count_users', array($this, 'filter_user_counts'), 99999, 3);
			// 預設管理員都打開最完整的上傳媒體與容量限制（除了伺服器外的設定）
			if (MDT_ENABLE_ADMIN_FILE_UPLOAD_UNLIMITED) {
				/**
				 * 允許指定使用者上傳任意副檔名
				 */
				add_filter('upload_mimes', array($this, 'mxp_upload_mimes'), 99999, 2);
				/**
				 * 覆寫 WordPress 的檔案類型檢查，保留真實 MIME
				 */
				add_filter('wp_check_filetype_and_ext', array($this, 'mxp_wp_check_filetype_and_ext'), 99999, 4);
			}
		}
		/**
		 * 檔案大小限制設定
		 */
		add_filter('upload_size_limit', array($this, 'mxp_upload_size_limit'), 99999, 3);
		if (MDT_ENABLE_OVERWRITE_I18N_MO_FILE) {
			add_filter('load_textdomain_mofile', array($this, 'load_custom_translation_mo_file'), 12, 2);
		}
		if (MDT_ENABLE_FRONTEND_BASIC_AUTH_PROTECT) {
			add_action('template_redirect', array($this, 'basic_auth_protect'));
		}
		add_filter('mxp_dev_basic_auth_bypass_check', array($this, 'mxp_dev_basic_auth_bypass_filter'));

	}

	public function enqueue_admin_table_styles() {
		if (MDTAdminScreenRegistry::is_current_page(MDTTwoFactorIntegration::PAGE_SLUG)) {
			enqueue_mxp_dev_tools_admin_table_styles(__FILE__);
		}
	}

	public static function cron_scheduled() {
		if (MDT_SITE_HEALTH_REPORT_CRON || apply_filters('mxp_dev_site_health_report_cron', false)) {
			if (!wp_next_scheduled('mxp_site_health_report_cron')) {
				wp_schedule_event(time(), 'mxpdev_2h', 'mxp_site_health_report_cron');
			}
		} else {
			wp_clear_scheduled_hook('mxp_site_health_report_cron');
		}
		if (class_exists('\\MxpDevTools\\DomainExpiry\\DomainExpiryRepository') && \MxpDevTools\DomainExpiry\DomainExpiryRepository::feature_enabled()) {
			if (!wp_next_scheduled('mxp_domain_expiry_check_cron')) {
				wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'mxp_domain_expiry_check_cron');
			}
		} else {
			wp_clear_scheduled_hook('mxp_domain_expiry_check_cron');
		}
		if (class_exists('\\MxpDevTools\\MDTSecurityMonitor')) {
			MDTSecurityMonitor::schedule();
		}
		MDTPageCache::schedule_gc();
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
		if (class_exists('\\MxpDevTools\\DomainExpiry\\DomainExpiryRepository')) {
			\MxpDevTools\DomainExpiry\DomainExpiryRepository::activate();
		}
		if (class_exists('\\MxpDevTools\\MDTSecurityMonitor')) {
			if (MDT_ENABLE_SECURITY_MONITOR) {
				MDTSecurityMonitor::activate();
			} else {
				MDTSecurityMonitor::unschedule();
			}
		}
		self::cron_scheduled();
		MDTPageCache::activate();
	}

	public static function deactivated() {
		wp_clear_scheduled_hook('mxp_site_health_report_cron');
		wp_clear_scheduled_hook('mxp_domain_expiry_check_cron');
		if (class_exists('\\MxpDevTools\\MDTSecurityMonitor')) {
			MDTSecurityMonitor::unschedule();
		}
		MDTPageCache::deactivate();
	}
}

$mxp_dev_snippets = new MDTSnippets();
add_action('plugins_loaded', array($mxp_dev_snippets, 'cron_scheduled'));
register_activation_hook(__FILE__, array($mxp_dev_snippets, 'activated'));
register_deactivation_hook(__FILE__, array($mxp_dev_snippets, 'deactivated'));
