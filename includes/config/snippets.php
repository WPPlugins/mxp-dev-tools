<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

// 是否顯示此外掛於外掛清單上
if (!defined('MDT_SNIPPETS_DISPLAY')) {
	if (defined('MDT_DISALLOW_FILE_MODS') && MDT_DISALLOW_FILE_MODS == true) {
		define('MDT_SNIPPETS_DISPLAY', false);
	} else {
		define('MDT_SNIPPETS_DISPLAY', true);
	}
}
// 接收網站發生錯誤時的通知信收件人
if (!defined('MDT_RECOVERY_MODE_EMAIL')) {
	define('MDT_RECOVERY_MODE_EMAIL', get_option('admin_email'));
}
// 影像大小限制，預設 500kb
if (!defined('MDT_IMAGE_SIZE_LIMIT')) {
	define('MDT_IMAGE_SIZE_LIMIT', 500);
}
// 預設不刪除 xmlrpc.php 檔案
if (!defined('MDT_DELETE_XMLRPC_PHP')) {
	define('MDT_DELETE_XMLRPC_PHP', false);
}
// 預設刪除 install.php 檔案
if (!defined('MDT_DELETE_INSTALL_PHP')) {
	define('MDT_DELETE_INSTALL_PHP', true);
}
// 停用縮圖機制
if (!defined('MDT_DISABLE_IMAGE_SIZE')) {
	define('MDT_DISABLE_IMAGE_SIZE', true);
}
// 上傳圖片補上 meta
if (!defined('MDT_ADD_IMAGE_CONTENT')) {
	define('MDT_ADD_IMAGE_CONTENT', true);
}
// 留言隱藏留言人網址
if (!defined('MDT_HIDE_COMMENT_URL')) {
	define('MDT_HIDE_COMMENT_URL', true);
}
// 停用自己 ping 自己網站的功能
if (!defined('MDT_DISABLE_SELF_PING')) {
	define('MDT_DISABLE_SELF_PING', true);
}
// 預設阻擋未驗證來源內容的 Trackback，不改寫 WordPress ping_status 或討論設定
if (!defined('MDT_DISABLE_TRACKBACKS')) {
	define('MDT_DISABLE_TRACKBACKS', true);
}
// 預設維持 WordPress 接受外部 Pingback；設為 false 時只允許同站已發布文章互相引用
if (!defined('MDT_ALLOW_EXTERNAL_PINGBACKS')) {
	define('MDT_ALLOW_EXTERNAL_PINGBACKS', true);
}
// 停用 xmlrpc.php 功能
if (!defined('MDT_XMLRPC_DISABLE')) {
	define('MDT_XMLRPC_DISABLE', true);
}
// 停用 REST API 首頁顯示 API 功能
if (!defined('MDT_DISABLE_REST_INDEX')) {
	define('MDT_DISABLE_REST_INDEX', true);
}
// 停用沒授權的存取 REST API Users API 功能
if (!defined('MDT_DISABLE_NO_AUTH_ACCESS_REST_USER')) {
	define('MDT_DISABLE_NO_AUTH_ACCESS_REST_USER', true);
}
// 啟用安全性 HTTP 標頭功能
if (!defined('MDT_ENABLE_SECURITY_HEADERS')) {
	define('MDT_ENABLE_SECURITY_HEADERS', true);
}
// 隱藏前端作者連結
if (!defined('MDT_HIDE_AUTHOR_LINK')) {
	define('MDT_HIDE_AUTHOR_LINK', true);
}
// 隱藏前端作者名稱
if (!defined('MDT_HIDE_AUTHOR_NAME')) {
	define('MDT_HIDE_AUTHOR_NAME', true);
}
// 隱藏前端作者名稱的預設顯示名
if (!defined('MDT_AUTHOR_DISPLAY_NAME')) {
	define('MDT_AUTHOR_DISPLAY_NAME', '小編');
}
// 關閉全球大頭貼功能
if (!defined('MDT_DISABLE_AVATAR')) {
	define('MDT_DISABLE_AVATAR', true);
}
// 最佳化主題相關功能
if (!defined('MDT_ENABLE_OPTIMIZE_THEME')) {
	define('MDT_ENABLE_OPTIMIZE_THEME', true);
}
// 關閉網站狀態工具功能
if (!defined('MDT_DISABLE_SITE_HEALTH')) {
	define('MDT_DISABLE_SITE_HEALTH', false);
}
// 預設不啟用全部信件轉寄功能
if (!defined('MDT_OVERWRITE_EMAIL')) {
	define('MDT_OVERWRITE_EMAIL', false);
}
// 全部信件轉寄給指定信箱
if (!defined('MDT_OVERWRITE_EMAIL_RECEIVER')) {
	define('MDT_OVERWRITE_EMAIL_RECEIVER', '');
}
// 關閉後台檔案形式操作
if (!defined('MDT_DISALLOW_FILE_MODS')) {
	define('MDT_DISALLOW_FILE_MODS', true);
}
// 單獨給指定的管理員開啟後台檔案形式操作，陣列指定管理員ID
if (!defined('MDT_DISALLOW_FILE_MODS_ADMINS')) {
	// 沒指定的話，預設先抓當前所有管理員
	global $wpdb;

	$admin_ids = [];

	// 當前站點的 capabilities meta_key
	$cap_meta_key = $wpdb->get_blog_prefix() . 'capabilities';

	// 取得當前站點 Administrator ID
	$site_admin_ids = $wpdb->get_col($wpdb->prepare(
		"SELECT user_id
         FROM {$wpdb->usermeta}
         WHERE meta_key = %s
           AND meta_value LIKE %s",
		$cap_meta_key,
		'%\"administrator\"%'
	));
	$admin_ids = array_merge($admin_ids, array_map('intval', $site_admin_ids));

	// 如果是 Multisite，抓取 Super Admin
	if (is_multisite()) {
		// 取得 super admin 帳號名稱
		$super_admins = maybe_unserialize($wpdb->get_var($wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s",
			'site_admins'
		)));

		if (is_array($super_admins) && $super_admins) {
			// 轉換 super admin 帳號名稱為 ID
			$placeholders = implode(',', array_fill(0, count($super_admins), '%s'));
			$sql = "SELECT ID FROM {$wpdb->users} WHERE user_login IN ($placeholders)";
			$super_admin_ids = $wpdb->get_col($wpdb->prepare($sql, ...$super_admins));
			$admin_ids = array_merge($admin_ids, array_map('intval', $super_admin_ids));
		}
	}

	// 去重；篩選器預設保留既有結果，供後續政策強化使用。
	$admin_ids = array_values(array_unique($admin_ids));
	$admin_ids = apply_filters('mxp_dev_tools_protected_admin_ids', $admin_ids);
	define('MDT_DISALLOW_FILE_MODS_ADMINS', $admin_ids);
}
// 顯示後台內容的系統編號
if (!defined('MDT_SHOW_IDS')) {
	define('MDT_SHOW_IDS', true);
}
// 登入畫面的LOGO替換
if (!defined('MDT_LOGINPAGE_LOGO_URL')) {
	define('MDT_LOGINPAGE_LOGO_URL', '');
}
// 鎖定與更新管理員信箱
if (!defined('MDT_ADMIN_EMAIL')) {
	define('MDT_ADMIN_EMAIL', '');
}
// 預設關閉使用者註冊，把這功能交給其他會員外掛處理
if (!defined('MDT_USER_CAN_REG')) {
	define('MDT_USER_CAN_REG', 0);
}
// 預設關閉自動回報功能，打開此設定需要重新啟用外掛
if (!defined('MDT_SITE_HEALTH_REPORT_CRON')) {
	define('MDT_SITE_HEALTH_REPORT_CRON', false);
}
// 預設開啟網域到期日檢查，可在 wp-config.php 設為 false 關閉
if (!defined('MDT_DOMAIN_EXPIRY_CHECK')) {
	define('MDT_DOMAIN_EXPIRY_CHECK', true);
}
// 網域到期提醒門檻，支援陣列或逗號分隔字串
if (!defined('MDT_DOMAIN_EXPIRY_NOTICE_DAYS')) {
	define('MDT_DOMAIN_EXPIRY_NOTICE_DAYS', array(90, 60, 30, 14, 7, 3, 1));
}
// 額外指定要檢查的網域，支援陣列或逗號分隔字串
if (!defined('MDT_DOMAIN_EXPIRY_EXTRA_DOMAINS')) {
	define('MDT_DOMAIN_EXPIRY_EXTRA_DOMAINS', '');
}
// 是否自動觀察並記錄非設定來源的 HTTP_HOST，預設關閉，避免 wildcard / 掃描 Host 汙染網域清單
if (!defined('MDT_DOMAIN_EXPIRY_OBSERVE_HOSTS')) {
	define('MDT_DOMAIN_EXPIRY_OBSERVE_HOSTS', false);
}
// 自動觀察到的 HTTP_HOST 紀錄保留天數
if (!defined('MDT_DOMAIN_EXPIRY_OBSERVED_HOST_RETENTION_DAYS')) {
	define('MDT_DOMAIN_EXPIRY_OBSERVED_HOST_RETENTION_DAYS', 180);
}
// 單次 RDAP / WHOIS 查詢逾時秒數
if (!defined('MDT_DOMAIN_EXPIRY_QUERY_TIMEOUT')) {
	define('MDT_DOMAIN_EXPIRY_QUERY_TIMEOUT', 8);
}
// 每次排程最多查詢需要更新快取的網域數，避免 WP-Cron 卡住訪客請求
if (!defined('MDT_DOMAIN_EXPIRY_MAX_DOMAINS_PER_RUN')) {
	define('MDT_DOMAIN_EXPIRY_MAX_DOMAINS_PER_RUN', 20);
}
// 儲存每次 RDAP / WHOIS 查詢原始回應，僅管理員可在後台檢視；WHOIS 可能包含註冊聯絡資料
if (!defined('MDT_DOMAIN_EXPIRY_STORE_RAW_DATA')) {
	define('MDT_DOMAIN_EXPIRY_STORE_RAW_DATA', true);
}
// 原始回應單筆最大儲存 bytes，避免 option 過大
if (!defined('MDT_DOMAIN_EXPIRY_RAW_DATA_MAX_BYTES')) {
	define('MDT_DOMAIN_EXPIRY_RAW_DATA_MAX_BYTES', 200000);
}
// 預設顯示使用者註冊時間排序功能
if (!defined('MDT_ENABLE_RECENTLY_REGISTERED')) {
	define('MDT_ENABLE_RECENTLY_REGISTERED', true);
}
// 預設對非管理員隱藏「自訂」連結
if (!defined('MDT_HIDE_CUSTOMIZE_LINK')) {
	define('MDT_HIDE_CUSTOMIZE_LINK', true);
}
// 預設對非管理員隱藏前端 Admin Bar 選項
if (!defined('MDT_HIDE_FRONTEND_ADMIN_BAR')) {
	define('MDT_HIDE_FRONTEND_ADMIN_BAR', true);
}
// 允許 WordPress 原生背景更新器在 WP-Cron 內更新 Core minor 與已啟用自動更新的項目
if (!defined("MDT_ENABLE_CRON_AUTO_UPDATE")) {
	define('MDT_ENABLE_CRON_AUTO_UPDATE', true);
}
// 預設啟用輕量資安事件偵測、通知與 360 天事件保留
if (!defined('MDT_ENABLE_SECURITY_MONITOR')) {
	define('MDT_ENABLE_SECURITY_MONITOR', true);
}
if (!defined('MDT_SECURITY_NOTIFICATION_EMAIL')) {
	define('MDT_SECURITY_NOTIFICATION_EMAIL', '');
}
if (!defined('MDT_SECURITY_RETENTION_DAYS')) {
	define('MDT_SECURITY_RETENTION_DAYS', 360);
}
if (!defined('MDT_SECURITY_CORE_CHECKSUM')) {
	define('MDT_SECURITY_CORE_CHECKSUM', true);
}
if (!defined('MDT_SECURITY_IP_INTELLIGENCE')) {
	define('MDT_SECURITY_IP_INTELLIGENCE', true);
}
if (!defined('MDT_SECURITY_IP_INTELLIGENCE_MODE')) {
	define('MDT_SECURITY_IP_INTELLIGENCE_MODE', 'local_with_remote_enrichment');
}
if (!defined('MDT_SECURITY_IP_DATABASE_UPDATE_INTERVAL')) {
	define('MDT_SECURITY_IP_DATABASE_UPDATE_INTERVAL', 7 * DAY_IN_SECONDS);
}
if (!defined('MDT_SECURITY_IP_DATABASE_TIMEOUT')) {
	define('MDT_SECURITY_IP_DATABASE_TIMEOUT', 30);
}
if (!defined('MDT_SECURITY_IP_INTELLIGENCE_TIMEOUT')) {
	define('MDT_SECURITY_IP_INTELLIGENCE_TIMEOUT', 1.0);
}
if (!defined('MDT_SECURITY_IP_INTELLIGENCE_CACHE_TTL')) {
	define('MDT_SECURITY_IP_INTELLIGENCE_CACHE_TTL', 30 * DAY_IN_SECONDS);
}
if (!defined('MDT_SECURITY_NOTIFY_LOGIN_USER')) {
	define('MDT_SECURITY_NOTIFY_LOGIN_USER', true);
}
if (!defined('MDT_SECURITY_ADMIN_LOGIN_DEDUP_WINDOW')) {
	define('MDT_SECURITY_ADMIN_LOGIN_DEDUP_WINDOW', HOUR_IN_SECONDS);
}
// 只有 REMOTE_ADDR 位於 Cloudflare 或明確設定的可信代理 CIDR 時，才採信轉送來源標頭
if (!defined('MDT_SECURITY_TRUST_PROXY_HEADERS')) {
	define('MDT_SECURITY_TRUST_PROXY_HEADERS', true);
}
if (!defined('MDT_SECURITY_ADDITIONAL_TRUSTED_PROXY_CIDRS')) {
	define('MDT_SECURITY_ADDITIONAL_TRUSTED_PROXY_CIDRS', '');
}
if (!defined('MDT_SECURITY_CLOUDFLARE_IPS_AUTO_UPDATE')) {
	define('MDT_SECURITY_CLOUDFLARE_IPS_AUTO_UPDATE', true);
}
if (!defined('MDT_SECURITY_CLOUDFLARE_IPS_CACHE_TTL')) {
	define('MDT_SECURITY_CLOUDFLARE_IPS_CACHE_TTL', 7 * DAY_IN_SECONDS);
}
// 預設開啟使用者封鎖登入功能
if (!defined("MDT_ENABLE_BLOCK_USER_FUNCTION")) {
	define('MDT_ENABLE_BLOCK_USER_FUNCTION', true);
}
// 預設允許同一帳號保有多個有效登入工作階段；開啟後每個帳號只允許一個 Cookie Session
if (!defined('MDT_DISALLOW_CONCURRENT_USER_SESSIONS')) {
	define('MDT_DISALLOW_CONCURRENT_USER_SESSIONS', false);
}
// 啟用 WordPress.org Two Factor 政策整合與管理介面；實際強制政策預設關閉，須由管理員設定
if (!defined('MDT_ENABLE_TWO_FACTOR_INTEGRATION')) {
	define('MDT_ENABLE_TWO_FACTOR_INTEGRATION', true);
}
// 預設開啟所有連線請求
if (!defined("MDT_BLOCK_ALL_NETWORK_FUNCTION")) {
	define('MDT_BLOCK_ALL_NETWORK_FUNCTION', false);
}
// 預設開啟登入後分權限轉址
if (!defined("MDT_ENABLE_LOGIN_REDIRECT")) {
	define('MDT_ENABLE_LOGIN_REDIRECT', true);
}
// 後台 Heartbeat 最短輪詢秒數；限制在 15 至 120 秒，兼顧多人操作負載與 150 秒編輯鎖
if (!defined('MDT_HEARTBEAT_INTERVAL')) {
	define('MDT_HEARTBEAT_INTERVAL', 60);
}
// 預設停用公開前台 Heartbeat；後台、登入頁與 Customizer 預覽不受影響
if (!defined('MDT_DISABLE_FRONTEND_HEARTBEAT')) {
	define('MDT_DISABLE_FRONTEND_HEARTBEAT', true);
}
// 開啟子主題下的 languages 目錄繼承翻譯 mo 檔案的功能
if (!defined("MDT_ENABLE_OVERWRITE_I18N_MO_FILE")) {
	define('MDT_ENABLE_OVERWRITE_I18N_MO_FILE', true);
}
// 預設啟用移除資源自帶版本號的功能
if (!defined("MDT_ENABLE_REMOVE_VERSION_QUERY")) {
	define('MDT_ENABLE_REMOVE_VERSION_QUERY', true);
}
// 預設啟用公開留言表單保護
if (!defined('MDT_ENABLE_COMMENT_FORM_PROTECTION')) {
	define('MDT_ENABLE_COMMENT_FORM_PROTECTION', true);
}
// 預設關閉非白名單 post type 的新內容留言；既有內容會執行一次性狀態正規化
if (!defined('MDT_ENABLE_COMMENT_DEFAULT_CLOSED')) {
	define('MDT_ENABLE_COMMENT_DEFAULT_CLOSED', true);
}
// 新內容預設開放留言的 post type；單篇儲存的 comment_status 始終是最終狀態
if (!defined('MDT_COMMENT_DEFAULT_OPEN_POST_TYPES')) {
	define('MDT_COMMENT_DEFAULT_OPEN_POST_TYPES', array('post'));
}
// 公開留言驗證失敗時顯示的中性處理指引
if (!defined('MDT_COMMENT_FORM_REJECTION_MESSAGE')) {
	define('MDT_COMMENT_FORM_REJECTION_MESSAGE', 'We could not verify this comment submission. Please reload the page and try again. If the problem continues, contact the site administrator. 無法驗證這次留言送出。請重新整理頁面後再試一次；若問題持續發生，請聯絡網站管理員。');
}
// 預設啟用登入、註冊及密碼表單保護
if (!defined('MDT_ENABLE_LOGIN_FORM_PROTECTION')) {
	define('MDT_ENABLE_LOGIN_FORM_PROTECTION', true);
}
// Contact Form 7 Honeypot 整合預設開啟；未安裝 CF7 時不註冊實際表單
if (!defined('MDT_ENABLE_CONTACT_FORM_7_HONEYPOT')) {
	define('MDT_ENABLE_CONTACT_FORM_7_HONEYPOT', true);
}
// WooCommerce Honeypot 整合預設開啟；未安裝 WooCommerce 時保持無作用
if (!defined('MDT_ENABLE_WOOCOMMERCE_HONEYPOT')) {
	define('MDT_ENABLE_WOOCOMMERCE_HONEYPOT', true);
}
// 登入、註冊及密碼表單驗證失敗時顯示的中性處理指引
if (!defined('MDT_LOGIN_FORM_REJECTION_MESSAGE')) {
	define('MDT_LOGIN_FORM_REJECTION_MESSAGE', 'We could not verify this request. Please reload the page and try again. If the problem continues, contact the site administrator. 無法驗證這次請求。請重新整理頁面後再試一次；若問題持續發生，請聯絡網站管理員。');
}
// Honeypot 表單最短填寫秒數
if (!defined('MDT_HONEYPOT_MIN_SECONDS')) {
	define('MDT_HONEYPOT_MIN_SECONDS', 2);
}
// 所有受保護表單的無狀態 PoW SHA-256 前導零位元難度
if (!defined('MDT_HONEYPOT_POW_DIFFICULTY')) {
	define('MDT_HONEYPOT_POW_DIFFICULTY', 18);
}
// 所有受保護表單的 PoW challenge 最長有效秒數
if (!defined('MDT_HONEYPOT_POW_MAX_SECONDS')) {
	define('MDT_HONEYPOT_POW_MAX_SECONDS', 60);
}
// 網站前端開啟 Basic Authentication 保護內容的功能（預設關閉）
if (!defined("MDT_ENABLE_FRONTEND_BASIC_AUTH_PROTECT")) {
	define('MDT_ENABLE_FRONTEND_BASIC_AUTH_PROTECT', false);
}
// Basic Authentication 帳號
if (!defined("MDT_BASIC_AUTH_USERNAME")) {
	define('MDT_BASIC_AUTH_USERNAME', '');
}
// Basic Authentication 密碼
if (!defined("MDT_BASIC_AUTH_PASSWORD")) {
	define('MDT_BASIC_AUTH_PASSWORD', '');
}
// Basic Authentication 登入失敗顯示字串
if (!defined("MDT_BASIC_AUTH_ERROR_DISPLAY_TEXT")) {
	define('MDT_BASIC_AUTH_ERROR_DISPLAY_TEXT', 'Authorization Required. 需要授權才能查看內容。');
}
// Basic Authentication 登入功能暫時關閉的 GET param 參數鍵值名
if (!defined("MDT_BASIC_AUTH_BYPASS_KEY")) {
	define('MDT_BASIC_AUTH_BYPASS_KEY', 'passkey');
}
// Basic Authentication 登入功能暫時關閉的時間預設一個月
if (!defined("MDT_BASIC_AUTH_BYPASS_IN_SECONDS")) {
	define('MDT_BASIC_AUTH_BYPASS_IN_SECONDS', MONTH_IN_SECONDS);
}
// 解除授權管理員的上傳限制（媒體類型、媒體大小）
if (!defined("MDT_ENABLE_ADMIN_FILE_UPLOAD_UNLIMITED")) {
	define('MDT_ENABLE_ADMIN_FILE_UPLOAD_UNLIMITED', true);
}
// 預設上傳檔案大小限制，預設 1MB
if (!defined('MDT_UPLOAD_FILE_SIZE_LIMIT')) {
	define('MDT_UPLOAD_FILE_SIZE_LIMIT', 1024000);
}

// 新啟用 Snippets 時預設安裝匿名頁面快取；既有啟用中的網站不會因更新而自動接管 drop-in
if (!defined('MDT_ENABLE_PAGE_CACHE')) {
	define('MDT_ENABLE_PAGE_CACHE', true);
}
// 匿名頁面快取有效秒數
if (!defined('MDT_PAGE_CACHE_TTL')) {
	define('MDT_PAGE_CACHE_TTL', HOUR_IN_SECONDS);
}
// 回應中提供快取命中與略過原因，便於管理員診斷
if (!defined('MDT_PAGE_CACHE_DEBUG_HEADER')) {
	define('MDT_PAGE_CACHE_DEBUG_HEADER', true);
}
// 額外排除的 URL path 前綴
if (!defined('MDT_PAGE_CACHE_EXCLUDED_PATHS')) {
	define('MDT_PAGE_CACHE_EXCLUDED_PATHS', array());
}
// 預設不快取任何 query string；僅明確列出的純量參數可進入快取鍵
if (!defined('MDT_PAGE_CACHE_ALLOWED_QUERY_ARGS')) {
	define('MDT_PAGE_CACHE_ALLOWED_QUERY_ARGS', array());
}
// 額外排除的完整 Cookie 名稱
if (!defined('MDT_PAGE_CACHE_REJECTED_COOKIE_NAMES')) {
	define('MDT_PAGE_CACHE_REJECTED_COOKIE_NAMES', array());
}
// 額外排除的 Cookie 名稱前綴
if (!defined('MDT_PAGE_CACHE_REJECTED_COOKIE_PREFIXES')) {
	define('MDT_PAGE_CACHE_REJECTED_COOKIE_PREFIXES', array());
}

