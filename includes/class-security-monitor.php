<?php
/**
 * Lightweight, reaction-focused security monitoring for Snippets.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}
require_once __DIR__ . '/security/trait-events.php';
require_once __DIR__ . '/security/trait-notifications.php';
require_once __DIR__ . '/security/trait-context.php';


final class MDTSecurityMonitor {
	use MDTSecurityMonitorEvents;
	use MDTSecurityMonitorNotifications;
	use MDTSecurityMonitorContext;

	const MAINTENANCE_HOOK = 'mxp_security_maintenance_cron';
	const NOTIFICATION_HOOK = 'mxp_security_notification_cron';
	const NOTIFICATION_REQUEUE_LOCK = 'mxp_security_notification_requeue_lock';
	const LOGIN_NOTIFICATION_PREFIX = 'mxp_sec_admin_login_';
	const PENDING_PLUGIN_PREFIX = 'mxp_sec_uploaded_plugin_';
	const USER_RISK_PREFIX = 'mxp_sec_user_risk_';
	const IP_RISK_PREFIX = 'mxp_sec_pow_ip_';
	const GLOBAL_RISK_KEY = 'mxp_sec_pow_global';
	const LOGIN_SOURCE_META = '_mxp_security_login_sources';

	private $store;
	private $core_monitor;
	private $privilege_notified = array();

	public function __construct() {
		$this->store = new MDTSecurityStore();
		$this->core_monitor = new MDTCoreIntegrityMonitor($this);
		$this->register_hooks();
	}

	public function register_hooks() {
		add_action('plugins_loaded', array($this->store, 'maybe_install'), 5);
		add_action('wp_login_failed', array($this, 'login_failed'), 10, 2);
		add_action('wp_login', array($this, 'login_succeeded'), 10, 2);
		add_action('user_register', array($this, 'user_registered'), 20, 2);
		add_action('set_user_role', array($this, 'user_role_set'), 20, 3);
		add_action('add_user_role', array($this, 'user_role_added'), 20, 2);
		add_action('added_user_meta', array($this, 'user_capabilities_changed'), 20, 4);
		add_action('updated_user_meta', array($this, 'user_capabilities_changed'), 20, 4);
		add_action('granted_super_admin', array($this, 'super_admin_granted'), 20, 1);
		add_action('wp_create_application_password', array($this, 'application_password_created'), 10, 4);
		add_action('upgrader_process_complete', array($this, 'plugin_installed'), 15, 2);
		add_action('activated_plugin', array($this, 'plugin_activated'), 10, 2);
		add_filter('mxp_honeypot_pow_difficulty', array($this, 'dynamic_pow_difficulty'), 10, 2);
		add_action(self::MAINTENANCE_HOOK, array($this, 'maintenance'));
		add_action(self::NOTIFICATION_HOOK, array($this, 'send_queued_notification'), 10, 1);
		add_action(MDTIPDatabase::INITIAL_UPDATE_HOOK, array(MDTIPDatabase::class, 'maybe_update'));
		$this->core_monitor->register_hooks();
	}

	public static function schedule() {
		if (!MDT_ENABLE_SECURITY_MONITOR) {
			wp_clear_scheduled_hook(self::MAINTENANCE_HOOK);
			wp_clear_scheduled_hook(self::NOTIFICATION_HOOK);
			delete_site_transient(self::notification_requeue_lock_key());
			MDTCoreIntegrityMonitor::unschedule();
			MDTIPDatabase::unschedule();
			return;
		}
		if (!wp_next_scheduled(self::MAINTENANCE_HOOK)) {
			$spread = abs(crc32((string) home_url('/'))) % (4 * HOUR_IN_SECONDS);
			wp_schedule_event(time() + HOUR_IN_SECONDS + $spread, 'daily', self::MAINTENANCE_HOOK);
		}
		MDTCoreIntegrityMonitor::schedule();
		MDTIPDatabase::schedule_initial_update();
		self::requeue_pending_notifications();
	}

	public static function activate() {
		$store = new MDTSecurityStore();
		$store->install();
		self::schedule();
	}

	public static function unschedule() {
		wp_clear_scheduled_hook(self::MAINTENANCE_HOOK);
		wp_clear_scheduled_hook(self::NOTIFICATION_HOOK);
		delete_site_transient(self::notification_requeue_lock_key());
		MDTCoreIntegrityMonitor::unschedule();
		MDTIPDatabase::unschedule();
	}




}
