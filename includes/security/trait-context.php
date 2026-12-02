<?php
/**
 * Security request context, risk state, and data sanitation.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSecurityMonitorContext {
	private function find_login_user($username) {
		$username = trim((string) $username);
		if ($username === '') {
			return false;
		}
		$user = get_user_by('login', $username);
		if (!$user && is_email($username)) {
			$user = get_user_by('email', $username);
		}
		return $user;
	}

	private function is_privileged_user($user) {
		return $user instanceof \WP_User && (is_super_admin($user->ID) || user_can($user, 'manage_options'));
	}

	private function user_id($user) {
		return $user instanceof \WP_User ? (int) $user->ID : 0;
	}

	private function actor_is_risky($user_id) {
		return $user_id > 0 && (bool) get_transient($this->user_risk_key($user_id));
	}
	private function escalate_actor_incident($user_id, $rule_id) {
		if ($user_id <= 0) {
			return;
		}
		$risk = get_transient($this->user_risk_key($user_id));
		if (is_array($risk) && !empty($risk['incident_id'])) {
			$this->store->append_incident_escalation((int) $risk['incident_id'], $rule_id);
		}
	}


	private function request_ip_details($user_id = 0, $record_login = false, $resolved_ip = '') {
		$context = MDTRequestIp::context($resolved_ip);
		$details = array(
			'ip' => $context['ip'] !== '' ? $context['ip'] : '(unknown)',
			'ip_network_type' => $context['ip_network_type'],
			'ip_route' => $context['ip_route'],
		);
		if (!empty($context['ip_country'])) {
			$details['ip_country'] = $context['ip_country'];
		}
		$user_agent = $this->request_user_agent();
		if ($user_agent !== '') {
			$details['user_agent'] = $user_agent;
		}
		if ((int) $user_id > 0) {
			$details = array_merge($details, $this->login_source_details((int) $user_id, $context['ip'], (bool) $record_login));
		}
		return $details;
	}

	private function notification_ip_intelligence($details, $allow_remote_intelligence = true) {
		if (empty($details['ip']) || !filter_var($details['ip'], FILTER_VALIDATE_IP)) {
			return $details;
		}
		$urls = MDTIPIntelligence::investigation_urls($details['ip']);
		if (!empty($urls)) {
			$details['ip_investigation_urls'] = $urls;
		}
		if (MDT_SECURITY_IP_INTELLIGENCE) {
			$intelligence = $allow_remote_intelligence
				? MDTIPIntelligence::lookup($details['ip'])
				: MDTIPDatabase::lookup($details['ip']);
			if (!empty($intelligence)) {
				$details = array_merge($details, $intelligence);
			}
		}
		return $details;
	}

	private function request_user_agent() {
		if (!isset($_SERVER['HTTP_USER_AGENT'])) {
			return '';
		}
		$user_agent = wp_unslash($_SERVER['HTTP_USER_AGENT']);
		return is_scalar($user_agent) ? $this->bounded_text($user_agent, 500) : '';
	}

	private function login_source_details($user_id, $ip, $record_login) {
		if ($user_id <= 0 || !filter_var($ip, FILTER_VALIDATE_IP)) {
			return array('login_source_status' => 'unknown');
		}
		$now = time();
		$cutoff = $now - 360 * DAY_IN_SECONDS;
		$stored = get_user_meta($user_id, self::LOGIN_SOURCE_META, true);
		$history = array();
		foreach (is_array($stored) ? $stored : array() as $source) {
			if (!is_array($source) || !isset($source['hash']) || !is_string($source['hash']) || !preg_match('/\A[a-f0-9]{64}\z/', $source['hash']) || empty($source['last_seen']) || (int) $source['last_seen'] < $cutoff) {
				continue;
			}
			$history[] = array(
				'hash' => $this->bounded_text($source['hash'], 64),
				'first_seen' => isset($source['first_seen']) ? (int) $source['first_seen'] : (int) $source['last_seen'],
				'last_seen' => (int) $source['last_seen'],
				'count' => isset($source['count']) ? max(1, (int) $source['count']) : 1,
			);
		}
		$hash = $this->store->hash_ip($ip);
		$matched = null;
		foreach ($history as $index => $source) {
			if (hash_equals($source['hash'], $hash)) {
				$matched = $index;
				break;
			}
		}
		$details = array('login_source_status' => null === $matched ? 'new' : 'known');
		if (null !== $matched) {
			$details['login_source_previous_seen_at'] = $history[$matched]['last_seen'];
			$details['login_source_seen_count'] = $history[$matched]['count'];
		}
		if ($record_login) {
			if (null === $matched) {
				$history[] = array('hash' => $hash, 'first_seen' => $now, 'last_seen' => $now, 'count' => 1);
				$details['login_source_seen_count'] = 1;
			} else {
				$history[$matched]['last_seen'] = $now;
				$history[$matched]['count']++;
				$details['login_source_seen_count'] = $history[$matched]['count'];
			}
			usort($history, function ($left, $right) {
				return $right['last_seen'] <=> $left['last_seen'];
			});
			update_user_meta($user_id, self::LOGIN_SOURCE_META, array_slice($history, 0, 5));
		}
		return $details;
	}

	private function ip_network_type_label($type) {
		$labels = array(
			'public' => __('Public network address', 'mxp-dev-tools'),
			'private_or_reserved' => __('Private/reserved address (common on internal networks, proxies, or test environments)', 'mxp-dev-tools'),
			'unknown' => __('Unable to determine', 'mxp-dev-tools'),
		);
		return isset($labels[$type]) ? $labels[$type] : __('Unable to determine', 'mxp-dev-tools');
	}

	private function ip_route_label($route) {
		$labels = array(
			'cloudflare' => __('Verified Cloudflare proxy', 'mxp-dev-tools'),
			'trusted_proxy' => __('Configured trusted proxy', 'mxp-dev-tools'),
			'direct' => __('Direct connection/no trusted proxy', 'mxp-dev-tools'),
			'unknown' => __('Unable to determine (runtime did not provide a connection address)', 'mxp-dev-tools'),
		);
		return isset($labels[$route]) ? $labels[$route] : __('Unable to determine', 'mxp-dev-tools');
	}

	private function login_source_status_label($status) {
		$labels = array(
			'new' => __('Not seen among this account\'s successful login sources in the past 360 days (not evidence of malicious activity on its own)', 'mxp-dev-tools'),
			'known' => __('Previously used for successful logins to this account', 'mxp-dev-tools'),
			'unknown' => __('Not enough data to compare', 'mxp-dev-tools'),
		);
		return isset($labels[$status]) ? $labels[$status] : __('Not enough data to compare', 'mxp-dev-tools');
	}

	private function admin_login_dedupe_state($user_id, $ip, $user_agent) {
		$window = defined('MDT_SECURITY_ADMIN_LOGIN_DEDUP_WINDOW')
			? (int) MDT_SECURITY_ADMIN_LOGIN_DEDUP_WINDOW
			: HOUR_IN_SECONDS;
		$window = (int) apply_filters('mxp_security_admin_login_dedup_window', $window, (int) $user_id);
		$window = min(DAY_IN_SECONDS, max(5 * MINUTE_IN_SECONDS, $window));
		$source_identity = hash_hmac(
			'sha256',
			$this->store->hash_ip($ip) . '|' . hash('sha256', (string) $user_agent),
			wp_salt('secure_auth')
		);
		$transient_key = self::LOGIN_NOTIFICATION_PREFIX . get_current_blog_id() . '_' . (int) $user_id . '_' . substr($source_identity, 0, 40);
		$existing = get_site_transient($transient_key);
		if (is_string($existing) && $existing !== '') {
			return array(
				'fingerprint_source' => $existing,
				'transient_key' => $transient_key,
				'notify' => false,
			);
		}
		$fingerprint_source = 'admin-login|' . (int) $user_id . '|' . $source_identity . '|' . floor(time() / $window);
		set_site_transient($transient_key, $fingerprint_source, $window);
		return array(
			'fingerprint_source' => $fingerprint_source,
			'transient_key' => $transient_key,
			'notify' => true,
		);
	}

	private function should_queue_notification($rule_id, $source) {
		if (in_array($source, array('wp-cli', 'wp-cron'), true)) {
			return false;
		}
		return in_array($rule_id, array(
			'admin_login',
			'login_bruteforce_account',
			'login_password_spray',
			'login_distributed_admin_attack',
			'admin_login_after_failures',
			'login_after_failures',
		), true);
	}

	private function schedule_notification($incident_id, $delay = 0) {
		return self::schedule_notification_event($incident_id, $delay, true);
	}

	private static function schedule_notification_event($incident_id, $delay, $spawn) {
		$args = array((int) $incident_id);
		if (!wp_next_scheduled(self::NOTIFICATION_HOOK, $args)) {
			wp_schedule_single_event(time() + max(0, (int) $delay), self::NOTIFICATION_HOOK, $args);
		}
		$scheduled = (bool) wp_next_scheduled(self::NOTIFICATION_HOOK, $args);
		if ($scheduled && $spawn && function_exists('spawn_cron') && (!defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON) && (!defined('WP_CLI') || !WP_CLI)) {
			spawn_cron(time());
		}
		return $scheduled;
	}

	private static function requeue_pending_notifications() {
		$lock_key = self::notification_requeue_lock_key();
		if (get_site_transient($lock_key)) {
			return;
		}
		set_site_transient($lock_key, 1, 5 * MINUTE_IN_SECONDS);
		$store = new MDTSecurityStore();
		foreach ($store->pending_notifications(50) as $pending) {
			if (!is_array($pending) || empty($pending['id'])) {
				continue;
			}
			$next_attempt = !empty($pending['notification_next_attempt_at'])
				? strtotime((string) $pending['notification_next_attempt_at'] . ' UTC')
				: time();
			$delay = false === $next_attempt ? 0 : max(0, $next_attempt - time());
			self::schedule_notification_event((int) $pending['id'], $delay, false);
		}
	}

	private static function notification_requeue_lock_key() {
		return self::NOTIFICATION_REQUEUE_LOCK . '_' . get_current_blog_id();
	}

	private function set_ip_pow_risk($ip_hash, $difficulty, $ttl) {
		set_transient($this->ip_risk_key($ip_hash), min(24, max(8, (int) $difficulty)), max(MINUTE_IN_SECONDS, (int) $ttl));
	}

	private function ip_risk_key($ip_hash) {
		return self::IP_RISK_PREFIX . get_current_blog_id() . '_' . substr((string) $ip_hash, 0, 24);
	}

	private function user_risk_key($user_id) {
		return self::USER_RISK_PREFIX . get_current_blog_id() . '_' . (int) $user_id;
	}

	private function pending_plugin_key($plugin) {
		return self::PENDING_PLUGIN_PREFIX . substr(hash('sha256', get_current_blog_id() . '|' . plugin_basename((string) $plugin)), 0, 32);
	}

	private function request_source() {
		if (defined('WP_CLI') && WP_CLI) {
			return 'wp-cli';
		}
		if (function_exists('wp_doing_cron') && wp_doing_cron()) {
			return 'wp-cron';
		}
		if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
			return 'ajax';
		}
		if (defined('REST_REQUEST') && REST_REQUEST) {
			return 'rest';
		}
		return 'web';
	}

	private function safe_account_label($account) {
		$account = $this->bounded_text($account, 191);
		if (is_email($account)) {
			$parts = explode('@', $account, 2);
			return substr($parts[0], 0, 2) . '***@' . $parts[1];
		}
		return $account;
	}

	private function sanitize_details($value, $depth = 0) {
		if ($depth > 4) {
			return '(depth limit)';
		}
		if (is_array($value)) {
			$clean = array();
			$count = 0;
			foreach ($value as $key => $item) {
				if (++$count > 50) {
					break;
				}
				$clean[$this->bounded_text($key, 80)] = $this->sanitize_details($item, $depth + 1);
			}
			return $clean;
		}
		if (is_bool($value) || is_int($value) || is_float($value) || null === $value) {
			return $value;
		}
		return $this->bounded_text($value, 500);
	}

	private function bounded_text($value, $length) {
		$value = sanitize_text_field((string) $value);
		return function_exists('mb_substr') ? mb_substr($value, 0, (int) $length) : substr($value, 0, (int) $length);
	}
}
