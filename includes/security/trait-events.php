<?php
/**
 * Security event detection and incident recording.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSecurityMonitorEvents {
	public function login_failed($username, $error = null) {
		$ip = MDTRequestIp::resolve();
		$user = $this->find_login_user($username);
		$account = $user instanceof \WP_User ? $user->user_login : (string) $username;
		$account_hash = $this->store->hash_account($account);
		$ip_hash = $this->store->hash_ip($ip);
		$this->store->record_login_failure($account_hash, $ip_hash);
		$stats = $this->store->login_failure_stats($account_hash, $ip_hash);
		$details = array_merge(array(
			'account' => $this->safe_account_label($account),
			'account_attempts_10' => $stats['account_attempts_10'],
			'account_attempts_15' => $stats['account_attempts_15'],
			'account_ips_10' => $stats['account_ips_10'],
			'ip_attempts_10' => $stats['ip_attempts_10'],
			'ip_accounts_10' => $stats['ip_accounts_10'],
		), $this->request_ip_details(0, false, $ip));
		if (is_wp_error($error)) {
			$details['error_codes'] = array_slice($error->get_error_codes(), 0, 5);
		}

		if ($stats['account_attempts_15'] >= 10) {
			$this->set_ip_pow_risk($ip_hash, 22, 15 * MINUTE_IN_SECONDS);
			$this->event('login_bruteforce_account', 'high', 'account-high|' . $account_hash . '|' . floor(time() / 900), 0, $this->user_id($user), $details, true);
		} elseif ($stats['account_attempts_10'] >= 5) {
			$this->set_ip_pow_risk($ip_hash, 20, 10 * MINUTE_IN_SECONDS);
			$this->event('login_bruteforce_account', 'warning', 'account-warning|' . $account_hash . '|' . floor(time() / 600), 0, $this->user_id($user), $details, true);
		}

		if ($stats['ip_attempts_10'] >= 5 && $stats['ip_accounts_10'] >= 3) {
			$this->set_ip_pow_risk($ip_hash, 22, 15 * MINUTE_IN_SECONDS);
			$this->event('login_password_spray', 'high', 'ip-spray|' . $ip_hash . '|' . floor(time() / 600), 0, 0, $details, true);
		}

		if ($this->is_privileged_user($user) && $stats['account_attempts_10'] >= 5 && $stats['account_ips_10'] >= 3) {
			set_transient(self::GLOBAL_RISK_KEY, 20, 10 * MINUTE_IN_SECONDS);
			$this->event('login_distributed_admin_attack', 'high', 'distributed-admin|' . $account_hash . '|' . floor(time() / 600), 0, $this->user_id($user), $details, true);
		}
	}

	public function login_succeeded($user_login, $user) {
		$ip = MDTRequestIp::resolve();
		$account_hash = $this->store->hash_account($user->user_login);
		$ip_hash = $this->store->hash_ip($ip);
		$recent_failures = $this->store->recent_failure_count($account_hash, $ip_hash, 15);
		$details = array_merge(array(
			'user_id' => (int) $user->ID,
			'user_login' => $this->safe_account_label($user->user_login),
			'recent_failures' => $recent_failures,
		), $this->request_ip_details((int) $user->ID, true, $ip));
		if ($recent_failures >= 5) {
			$is_privileged = $this->is_privileged_user($user);
			$rule = $is_privileged ? 'admin_login_after_failures' : 'login_after_failures';
			$incident = $this->event($rule, 'critical', $rule . '|' . $user->ID . '|' . floor(time() / 900), $user->ID, $user->ID, $details, true);
			set_transient($this->user_risk_key($user->ID), array('incident_id' => isset($incident['id']) ? (int) $incident['id'] : 0), 30 * MINUTE_IN_SECONDS);
			return;
		}
		if ($this->is_privileged_user($user)) {
			$dedupe = $this->admin_login_dedupe_state($user->ID, $ip, isset($details['user_agent']) ? $details['user_agent'] : '');
			$incident = $this->event('admin_login', 'info', $dedupe['fingerprint_source'], $user->ID, $user->ID, $details, $dedupe['notify']);
			if ($dedupe['notify'] && !in_array(isset($incident['_notification_state']) ? $incident['_notification_state'] : '', array('queued', 'sent'), true)) {
				delete_site_transient($dedupe['transient_key']);
			}
		}
	}

	public function user_registered($user_id, $userdata = array()) {
		$this->notify_privileged_user((int) $user_id, 'created');
	}

	public function user_role_set($user_id, $role, $old_roles) {
		if ($role !== '' && !in_array($role, is_array($old_roles) ? $old_roles : array(), true)) {
			$this->notify_privileged_user((int) $user_id, 'role_set');
		}
	}

	public function user_role_added($user_id, $role) {
		$this->notify_privileged_user((int) $user_id, 'role_added');
	}
	public function user_capabilities_changed($meta_id, $user_id, $meta_key, $meta_value) {
		if (substr((string) $meta_key, -12) !== 'capabilities') {
			return;
		}
		clean_user_cache((int) $user_id);
		$this->notify_privileged_user((int) $user_id, 'capabilities_changed');
	}

	public function super_admin_granted($user_id) {
		clean_user_cache((int) $user_id);
		$this->notify_privileged_user((int) $user_id, 'super_admin_granted');
	}


	public function application_password_created($user_id, $item, $new_password, $args) {
		$user = get_userdata((int) $user_id);
		if (!$this->is_privileged_user($user)) {
			return;
		}
		$actor = get_current_user_id();
		$name = is_array($item) && isset($item['name']) ? (string) $item['name'] : '';
		$details = array_merge(array(
			'target_user_id' => (int) $user_id,
			'target_login' => $this->safe_account_label($user->user_login),
			'application_name' => $this->bounded_text($name, 200),
		), $this->request_ip_details($actor));
		$severity = $this->actor_is_risky($actor) ? 'critical' : 'high';
		$this->event('admin_application_password_created', $severity, 'application-password|' . $user_id . '|' . time() . '|' . $name, $actor, $user_id, $details, true);
		if ($severity === 'critical') {
			$this->escalate_actor_incident($actor, 'admin_application_password_created');
		}
	}

	public function plugin_installed($upgrader, $options) {
		if (!is_array($options) || ($options['type'] ?? '') !== 'plugin' || ($options['action'] ?? '') !== 'install') {
			return;
		}
		if (empty($_FILES['pluginzip']) || !is_object($upgrader) || !is_callable(array($upgrader, 'plugin_info'))) {
			return;
		}
		$plugin = $upgrader->plugin_info();
		if (!is_string($plugin) || $plugin === '') {
			return;
		}
		$actor = get_current_user_id();
		set_site_transient($this->pending_plugin_key($plugin), array(
			'plugin' => plugin_basename($plugin),
			'actor' => $actor,
			'uploaded_at' => time(),
			'risky' => $this->actor_is_risky($actor),
		), DAY_IN_SECONDS);
	}

	public function plugin_activated($plugin, $network_wide = false) {
		$plugin = plugin_basename((string) $plugin);
		$pending = get_site_transient($this->pending_plugin_key($plugin));
		if (!is_array($pending) || empty($pending['plugin']) || !hash_equals((string) $pending['plugin'], $plugin)) {
			return;
		}
		delete_site_transient($this->pending_plugin_key($plugin));
		$actor = get_current_user_id();
		$details = array_merge(array(
			'plugin' => $this->bounded_text($plugin, 300),
			'network_wide' => (bool) $network_wide,
			'uploaded_at' => isset($pending['uploaded_at']) ? (int) $pending['uploaded_at'] : 0,
			'uploaded_by' => isset($pending['actor']) ? (int) $pending['actor'] : 0,
		), $this->request_ip_details($actor));
		$risky = !empty($pending['risky']) || $this->actor_is_risky($actor);
		$this->event('uploaded_plugin_activated', $risky ? 'critical' : 'high', 'uploaded-plugin|' . $plugin . '|' . ($pending['uploaded_at'] ?? time()), $actor, 0, $details, true);
		if ($risky) {
			$this->escalate_actor_incident($actor, 'uploaded_plugin_activated');
			if (!empty($pending['actor']) && (int) $pending['actor'] !== $actor) {
				$this->escalate_actor_incident((int) $pending['actor'], 'uploaded_plugin_activated');
			}
		}
	}

	public function dynamic_pow_difficulty($difficulty, $action) {
		$difficulty = min(24, max(8, (int) $difficulty));
		if (!in_array($action, array('login', 'woocommerce_login'), true)) {
			return $difficulty;
		}
		$ip_hash = $this->store->hash_ip(MDTRequestIp::resolve());
		$ip_risk = (int) get_transient($this->ip_risk_key($ip_hash));
		$global_risk = (int) get_transient(self::GLOBAL_RISK_KEY);
		return min(24, max($difficulty, $ip_risk, $global_risk));
	}

	public function maintenance() {
		$this->store->maybe_install();
		$this->store->cleanup(MDT_SECURITY_RETENTION_DAYS);
		if (MDTRequestIp::cloudflare_ranges_are_stale()) {
			MDTRequestIp::refresh_cloudflare_ranges();
		}
		MDTIPDatabase::maybe_update();
		self::requeue_pending_notifications();
	}

	public function event($rule_id, $severity, $fingerprint_source, $actor_user_id, $target_user_id, $details, $notify) {
		$severity = in_array($severity, array('info', 'warning', 'high', 'critical'), true) ? $severity : 'warning';
		$rule_id = sanitize_key($rule_id);
		$source = $this->request_source();
		$details = $this->sanitize_details(is_array($details) ? $details : array());
		$fingerprint = hash_hmac('sha256', get_current_blog_id() . '|' . $rule_id . '|' . (string) $fingerprint_source, wp_salt('secure_auth'));
		$incident = $this->store->record_incident($fingerprint, $rule_id, $severity, (int) $actor_user_id, (int) $target_user_id, $source, $details);
		if (!$notify || empty($incident['id']) || !empty($incident['notification_count'])) {
			return $incident;
		}
		$incident_id = (int) $incident['id'];
		if (!$this->store->claim_notification($incident_id)) {
			return $incident;
		}
		$allow_remote_intelligence = true;
		if ($this->should_queue_notification($rule_id, $source)) {
			$recipients = $this->notification_recipients($rule_id, $severity, $target_user_id);
			$payload = array(
				'rule_id' => $rule_id,
				'severity' => $severity,
				'actor_user_id' => (int) $actor_user_id,
				'target_user_id' => (int) $target_user_id,
				'source' => $source,
				'details' => $details,
				'detected_at' => time(),
			);
			if (!empty($recipients) && $this->store->queue_notification($incident_id, $payload, $recipients)) {
				$this->schedule_notification($incident_id);
				$incident['_notification_state'] = 'queued';
				return $incident;
			}
			$this->store->cancel_queued_notification($incident_id);
			$allow_remote_intelligence = false;
		}
		if ($this->send_notification($rule_id, $severity, $actor_user_id, $target_user_id, $source, $details, $allow_remote_intelligence)) {
			$this->store->mark_notified($incident_id);
			$incident['_notification_state'] = 'sent';
		} else {
			$this->store->release_notification($incident_id);
			$incident['_notification_state'] = 'failed';
		}
		return $incident;
	}
}
