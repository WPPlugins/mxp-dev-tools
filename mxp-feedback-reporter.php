<?php
/**
 * Plugin Name: Dev Tools: Feedback Reporter - Mxp.TW
 * Plugin URI: https://www.mxp.tw/plugins/mxp-dev-tools/
 * Description: 登入用戶全站畫面回報工具，前台與後台可擷取頁面截圖、標註後由本站安全轉送指定 webhook。
 * Requires at least: 5.5
 * Requires PHP: 7.4
 * Tested up to: 7.1
 * Stable tag: 3.6.13
 * Version: 3.6.13
 * Author: Chun
 * Author URI: https://www.mxp.tw/contact/
 * License: GPL v3
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

if (!defined('MDT_FEEDBACK_REPORTER_ENABLE')) {
	define('MDT_FEEDBACK_REPORTER_ENABLE', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_DISPLAY')) {
	define('MDT_FEEDBACK_REPORTER_DISPLAY', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_BUTTON_POSITION')) {
	define('MDT_FEEDBACK_REPORTER_BUTTON_POSITION', 'bottom-right');
}

if (!defined('MDT_FEEDBACK_REPORTER_ADMIN_ENABLE')) {
	define('MDT_FEEDBACK_REPORTER_ADMIN_ENABLE', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_ADMIN_BUTTON_MODE')) {
	define('MDT_FEEDBACK_REPORTER_ADMIN_BUTTON_MODE', 'subtle-tab');
}

if (!defined('MDT_FEEDBACK_REPORTER_WEBHOOK_URL')) {
	define('MDT_FEEDBACK_REPORTER_WEBHOOK_URL', '');
}

if (!defined('MDT_FEEDBACK_REPORTER_WEBHOOK_SECRET')) {
	define('MDT_FEEDBACK_REPORTER_WEBHOOK_SECRET', '');
}

if (!defined('MDT_FEEDBACK_REPORTER_WEBHOOK_TIMEOUT')) {
	define('MDT_FEEDBACK_REPORTER_WEBHOOK_TIMEOUT', 8);
}

if (!defined('MDT_FEEDBACK_REPORTER_WEBHOOK_FORMAT')) {
	define('MDT_FEEDBACK_REPORTER_WEBHOOK_FORMAT', 'auto'); // auto|generic|discord|slack
}

if (!defined('MDT_FEEDBACK_REPORTER_WEBHOOK_REQUIRE_HTTPS')) {
	define('MDT_FEEDBACK_REPORTER_WEBHOOK_REQUIRE_HTTPS', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_WEBHOOK_SSL_VERIFY')) {
	define('MDT_FEEDBACK_REPORTER_WEBHOOK_SSL_VERIFY', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_ALLOWED_ROLES')) {
	define('MDT_FEEDBACK_REPORTER_ALLOWED_ROLES', array('administrator'));
}

if (!defined('MDT_FEEDBACK_REPORTER_ALLOWED_USER_IDS')) {
	define('MDT_FEEDBACK_REPORTER_ALLOWED_USER_IDS', array());
}

if (!defined('MDT_FEEDBACK_REPORTER_DENIED_USER_IDS')) {
	define('MDT_FEEDBACK_REPORTER_DENIED_USER_IDS', array());
}

if (!defined('MDT_FEEDBACK_REPORTER_ALLOWED_PATHS')) {
	define('MDT_FEEDBACK_REPORTER_ALLOWED_PATHS', array());
}

if (!defined('MDT_FEEDBACK_REPORTER_DENIED_PATHS')) {
	define('MDT_FEEDBACK_REPORTER_DENIED_PATHS', array('/wp-login.php'));
}

if (!defined('MDT_FEEDBACK_REPORTER_MAX_IMAGE_BYTES')) {
	define('MDT_FEEDBACK_REPORTER_MAX_IMAGE_BYTES', 5 * 1024 * 1024);
}

if (!defined('MDT_FEEDBACK_REPORTER_MAX_VIDEO_BYTES')) {
	define('MDT_FEEDBACK_REPORTER_MAX_VIDEO_BYTES', 50 * 1024 * 1024);
}

if (!defined('MDT_FEEDBACK_REPORTER_MAX_VIDEO_SECONDS')) {
	define('MDT_FEEDBACK_REPORTER_MAX_VIDEO_SECONDS', 60);
}

if (!defined('MDT_FEEDBACK_REPORTER_IMAGE_FORMAT')) {
	define('MDT_FEEDBACK_REPORTER_IMAGE_FORMAT', 'image/png');
}

if (!defined('MDT_FEEDBACK_REPORTER_CAPTURE_TARGET')) {
	define('MDT_FEEDBACK_REPORTER_CAPTURE_TARGET', 'body');
}

if (!defined('MDT_FEEDBACK_REPORTER_CAPTURE_VIEWPORT_ONLY')) {
	define('MDT_FEEDBACK_REPORTER_CAPTURE_VIEWPORT_ONLY', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_MAX_CANVAS_WIDTH')) {
	define('MDT_FEEDBACK_REPORTER_MAX_CANVAS_WIDTH', 3840);
}

if (!defined('MDT_FEEDBACK_REPORTER_MAX_CANVAS_HEIGHT')) {
	define('MDT_FEEDBACK_REPORTER_MAX_CANVAS_HEIGHT', 8192);
}

if (!defined('MDT_FEEDBACK_REPORTER_MAX_MESSAGE_LENGTH')) {
	define('MDT_FEEDBACK_REPORTER_MAX_MESSAGE_LENGTH', 2000);
}

if (!defined('MDT_FEEDBACK_REPORTER_MASK_SELECTORS')) {
	define('MDT_FEEDBACK_REPORTER_MASK_SELECTORS', array(
		'input[type="password"]',
		'input[type="email"]',
		'input[type="tel"]',
		'input[name*="card"]',
		'input[name*="credit"]',
		'input[name*="billing"]',
		'input[name*="shipping"]',
		'[data-mxp-feedback-mask]',
		'.mxp-feedback-mask',
	));
}

if (!defined('MDT_FEEDBACK_REPORTER_IGNORE_SELECTORS')) {
	define('MDT_FEEDBACK_REPORTER_IGNORE_SELECTORS', array(
		'[data-mxp-feedback-ignore]',
		'.mxp-feedback-ignore',
	));
}

if (!defined('MDT_FEEDBACK_REPORTER_LOG_RETENTION_DAYS')) {
	define('MDT_FEEDBACK_REPORTER_LOG_RETENTION_DAYS', 30);
}

if (!defined('MDT_FEEDBACK_REPORTER_MAX_LOG_FILES')) {
	define('MDT_FEEDBACK_REPORTER_MAX_LOG_FILES', 500);
}

if (!defined('MDT_FEEDBACK_REPORTER_LOG_DIR')) {
	define('MDT_FEEDBACK_REPORTER_LOG_DIR', '');
}

if (!defined('MDT_FEEDBACK_REPORTER_TRUST_PROXY_HEADERS')) {
	define('MDT_FEEDBACK_REPORTER_TRUST_PROXY_HEADERS', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_TRUSTED_PROXY_CIDRS')) {
	define('MDT_FEEDBACK_REPORTER_TRUSTED_PROXY_CIDRS', array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	));
}

if (!defined('MDT_FEEDBACK_REPORTER_ADDITIONAL_TRUSTED_PROXY_CIDRS')) {
	define('MDT_FEEDBACK_REPORTER_ADDITIONAL_TRUSTED_PROXY_CIDRS', array());
}

if (!defined('MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_AUTO_UPDATE')) {
	define('MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_AUTO_UPDATE', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_CACHE_TTL')) {
	define('MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_CACHE_TTL', 7 * DAY_IN_SECONDS);
}

if (!defined('MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_V4_URL')) {
	define('MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_V4_URL', 'https://www.cloudflare.com/ips-v4');
}

if (!defined('MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_V6_URL')) {
	define('MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_V6_URL', 'https://www.cloudflare.com/ips-v6');
}

if (!defined('MDT_FEEDBACK_REPORTER_CLEANUP_CRON')) {
	define('MDT_FEEDBACK_REPORTER_CLEANUP_CRON', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_DELETE_LOGS_ON_UNINSTALL')) {
	define('MDT_FEEDBACK_REPORTER_DELETE_LOGS_ON_UNINSTALL', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_RATE_LIMIT_WINDOW')) {
	define('MDT_FEEDBACK_REPORTER_RATE_LIMIT_WINDOW', 300);
}

if (!defined('MDT_FEEDBACK_REPORTER_RATE_LIMIT_MAX')) {
	define('MDT_FEEDBACK_REPORTER_RATE_LIMIT_MAX', 5);
}

if (!defined('MDT_FEEDBACK_REPORTER_ALLOW_ANONYMOUS')) {
	define('MDT_FEEDBACK_REPORTER_ALLOW_ANONYMOUS', false);
}

if (!defined('MDT_FEEDBACK_REPORTER_ANON_ALLOW_VIDEO')) {
	define('MDT_FEEDBACK_REPORTER_ANON_ALLOW_VIDEO', true);
}

if (!defined('MDT_FEEDBACK_REPORTER_ANON_MAX_IMAGE_BYTES')) {
	define('MDT_FEEDBACK_REPORTER_ANON_MAX_IMAGE_BYTES', 2 * 1024 * 1024);
}

if (!defined('MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_BYTES')) {
	define('MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_BYTES', 15 * 1024 * 1024);
}

if (!defined('MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_SECONDS')) {
	define('MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_SECONDS', 20);
}

if (!defined('MDT_FEEDBACK_REPORTER_ANON_RATE_LIMIT_WINDOW')) {
	define('MDT_FEEDBACK_REPORTER_ANON_RATE_LIMIT_WINDOW', HOUR_IN_SECONDS);
}

if (!defined('MDT_FEEDBACK_REPORTER_ANON_RATE_LIMIT_MAX')) {
	define('MDT_FEEDBACK_REPORTER_ANON_RATE_LIMIT_MAX', 5);
}

if (!defined('MDT_FEEDBACK_REPORTER_ANON_CHALLENGE_TTL')) {
	define('MDT_FEEDBACK_REPORTER_ANON_CHALLENGE_TTL', 30 * MINUTE_IN_SECONDS);
}

if (!defined('MDT_FEEDBACK_REPORTER_ANON_HONEYPOT_FIELD')) {
	define('MDT_FEEDBACK_REPORTER_ANON_HONEYPOT_FIELD', 'mxp_feedback_website');
}

require_once dirname(__FILE__) . '/includes/class-feedback-reporter.php';

$GLOBALS['mxp_feedback_reporter'] = $mxp_feedback_reporter = new MDTFeedbackReporter(__FILE__);
register_activation_hook(__FILE__, array($mxp_feedback_reporter, 'activated'));
register_deactivation_hook(__FILE__, array($mxp_feedback_reporter, 'deactivated'));
register_uninstall_hook(__FILE__, array('\\MxpDevTools\\MDTFeedbackReporter', 'uninstalled'));
