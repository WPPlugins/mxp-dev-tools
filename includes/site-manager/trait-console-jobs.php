<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSiteManagerConsoleJobs {
	public function run_remote_action($site_key, $action, $payload = array()) {
		$row = $this->get_site_row($site_key);
		if (!$row) {
			return array('success' => false, 'message' => 'Site not found.');
		}
		if (!$this->policy_allows($row, $action)) {
			$this->event('remote_job_failed', intval($row['id']), $row['site_key'], 0, array('action' => $action, 'reason' => 'policy'));
			return array('success' => false, 'message' => 'Action blocked by policy.');
		}
		$credential = $this->credential_for_site(intval($row['id']));
		if (!$credential) {
			return array('success' => false, 'message' => 'Site is not paired.');
		}
		$risk = intval($this->actions[$action]['risk']);
		$level2_lock = '';
		if ($risk >= 2) {
			$level2_lock = $this->acquire_level2_lock(intval($row['id']));
			if ($level2_lock === '') {
				return array('success' => false, 'message' => 'Another Level 2 job is already running for this site.');
			}
		}
		$job_payload = $payload;
		$rotation_secret = '';
		if ($action === 'rotate_pair_credential') {
			$rotation_secret = bin2hex(random_bytes(32));
			$job_payload['rotation_id'] = bin2hex(random_bytes(12));
			$job_payload['new_secret'] = $rotation_secret;
		}
		$job_id = $this->create_job(intval($row['id']), $action, $job_payload, $risk, $risk >= 2 && isset($job_payload['mode']) && $job_payload['mode'] === 'execute');
		$this->job_log($job_id, 'info', 'Remote job created.', array('action' => $action));
		$response = $this->send_signed_request($row, $credential, $action, $job_payload, $job_id);
		if ($response['success'] && $action === 'rotate_pair_credential' && $rotation_secret !== '') {
			$this->store_remote_credential(intval($row['id']), $credential['hub_id'], $rotation_secret, $this->agent_capabilities(), 'paired');
			$this->update_site_pair_status(intval($row['id']), 'paired', $this->agent_capabilities());
			$this->event('pair_rotated', intval($row['id']), $row['site_key'], $job_id, array('rotation_id' => isset($job_payload['rotation_id']) ? $job_payload['rotation_id'] : '', 'role' => 'hub'));
		}
		$status = $response['success'] ? 'success' : 'failed';
		$this->finish_job($job_id, $status, $this->safe_job_summary($action, $response['summary']));
		$this->event($response['success'] ? 'remote_job_completed' : 'remote_job_failed', intval($row['id']), $row['site_key'], $job_id, array('action' => $action));
		if ($response['success'] && $action === 'capabilities') {
			$capabilities = $this->capabilities_from_summary($response['summary']);
			if (!empty($capabilities)) {
				$this->update_site_pair_status(intval($row['id']), 'paired', $capabilities);
			}
		}
		$snapshot = $this->snapshot_from_summary($response['summary']);
		if ($response['success'] && in_array($action, array('inventory', 'refresh_snapshot', 'heartbeat'), true) && !empty($snapshot)) {
			$this->apply_remote_snapshot($row, $snapshot);
		}
		if ($level2_lock !== '') {
			$this->release_level2_lock(intval($row['id']), $level2_lock);
		}
		return array('success' => $response['success'], 'message' => $response['success'] ? 'Remote action completed.' : 'Remote action failed.', 'job_id' => $job_id, 'summary' => $response['summary']);
	}

	private function send_signed_request($site, $credential, $action, $payload, $job_id = 0) {
		$route = isset($this->actions[$action]['route']) ? $this->actions[$action]['route'] : '/agent/job';
		$body_data = array('action' => $action, 'payload' => $payload, 'job_id' => intval($job_id));
		$body = $this->json_encode($body_data);
		$body_hash = hash('sha256', $body);
		$request_id = bin2hex(random_bytes(16));
		$timestamp = time();
		$hub_id = $credential['hub_id'];
		$site_key = $site['site_key'];
		$canonical = implode("\n", array($hub_id, $site_key, $action, $request_id, $timestamp, $body_hash));
		$signature = hash_hmac('sha256', $canonical, $credential['secret']);
		$headers = array(
			'Content-Type' => 'application/json',
			'X-MXP-SM-Hub' => $hub_id,
			'X-MXP-SM-Site' => $site_key,
			'X-MXP-SM-Action' => $action,
			'X-MXP-SM-Request' => $request_id,
			'X-MXP-SM-Timestamp' => $timestamp,
			'X-MXP-SM-Body-SHA256' => $body_hash,
			'X-MXP-SM-Signature' => $signature,
		);
		if ($this->is_current_site_row($site)) {
			$local = $this->dispatch_local_agent_request($route, $headers, $body, 'verify_signed_request', $this->signed_callback_for_action($action));
			$decoded = $local['body'];
			if ($local['code'] !== 200 || !is_array($decoded) || empty($decoded['ok'])) {
				return array('success' => false, 'summary' => array('error' => 'agent_rejected', 'code' => $local['code']));
			}
			return array('success' => true, 'summary' => isset($decoded['result']['summary']) ? $decoded['result']['summary'] : $decoded);
		}
		if (!$this->is_https_site_url($site['site_url'])) {
			return array('success' => false, 'summary' => array('error' => 'insecure_scheme'));
		}
		$url = trailingslashit($site['site_url']) . 'wp-json/' . self::REST_NAMESPACE . $route;
		$response = wp_remote_post($url, array('timeout' => 20, 'redirection' => 0, 'sslverify' => true, 'headers' => $headers, 'body' => $body));
		if (is_wp_error($response)) {
			return array('success' => false, 'summary' => array('error' => 'http_error'));
		}
		$decoded = json_decode(wp_remote_retrieve_body($response), true);
		if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($decoded) || empty($decoded['ok'])) {
			return array('success' => false, 'summary' => array('error' => 'agent_rejected', 'code' => wp_remote_retrieve_response_code($response)));
		}
		return array('success' => true, 'summary' => isset($decoded['result']['summary']) ? $decoded['result']['summary'] : $decoded);
	}

	private function safe_job_summary($action, $summary) {
		if (!is_array($summary)) {
			return array();
		}
		if ($action === 'issue_login_ticket') {
			return array('issued' => !empty($summary['mdt_access_token']), 'target_url' => isset($summary['target_url']) ? esc_url_raw($summary['target_url'], array('http', 'https')) : '');
		}
		$safe = array();
		foreach ($summary as $key => $value) {
			$key = sanitize_key((string) $key);
			if ($key === '' || in_array($key, array('secret', 'new_secret', 'passkey', 'token', 'mdt_access_token', 'hmac', 'signature'), true)) {
				continue;
			}
			$safe[$key] = is_array($value) ? $this->safe_job_summary('', $value) : (is_scalar($value) ? sanitize_text_field((string) $value) : '');
		}
		return $safe;
	}

	private function snapshot_from_summary($summary) {
		if (!is_array($summary)) {
			return array();
		}
		if (isset($summary['snapshot']) && is_array($summary['snapshot'])) {
			return $summary['snapshot'];
		}
		if (isset($summary['wp_version']) || isset($summary['php_version']) || isset($summary['plugins']) || isset($summary['themes']) || isset($summary['active_theme'])) {
			return $summary;
		}
		return array();
	}

	private function capabilities_from_summary($summary) {
		if (!is_array($summary)) {
			return array();
		}
		if (isset($summary['capabilities']) && is_array($summary['capabilities'])) {
			return $summary['capabilities'];
		}
		if (isset($summary['actions']) && is_array($summary['actions'])) {
			return $summary;
		}
		return array();
	}

	private function apply_remote_snapshot($site, $snapshot) {
		global $wpdb;
		$t = $this->table_names();
		$status = $this->derive_status($snapshot);
		$this->insert_snapshot(intval($site['id']), 'remote_inventory', $snapshot, $status);
		$wpdb->update($t['sites'], array('latest_snapshot' => $this->json_encode($snapshot), 'status' => $status, 'last_refresh' => $this->now(), 'last_heartbeat' => $this->now(), 'updated_at' => $this->now()), array('id' => intval($site['id'])));
	}

	private function level2_lock_key($site_id) {
		return 'mxp_sm_l2_lock_' . md5((string) intval($site_id));
	}

	private function acquire_level2_lock($site_id) {
		$key = $this->level2_lock_key($site_id);
		$token = bin2hex(random_bytes(16));
		$claim = array('token' => $token, 'expires' => time() + 900);
		if (add_site_option($key, $claim)) {
			return $token;
		}
		$existing = get_site_option($key, array());
		if (!is_array($existing) || empty($existing['expires']) || intval($existing['expires']) >= time()) {
			return '';
		}
		$cleanup_key = $key . '_cleanup';
		if (!add_site_option($cleanup_key, array('token' => $token, 'expires' => time() + 30))) {
			$cleanup = get_site_option($cleanup_key, array());
			if (is_array($cleanup) && !empty($cleanup['expires']) && intval($cleanup['expires']) < time()) {
				delete_site_option($cleanup_key);
				if (!add_site_option($cleanup_key, array('token' => $token, 'expires' => time() + 30))) {
					return '';
				}
			} else {
				return '';
			}
		}
		$current = get_site_option($key, array());
		if (is_array($current) && isset($current['token'], $current['expires']) && hash_equals((string) $existing['token'], (string) $current['token']) && intval($current['expires']) < time()) {
			delete_site_option($key);
		}
		$acquired = add_site_option($key, $claim);
		delete_site_option($cleanup_key);
		return $acquired ? $token : '';
	}

	private function release_level2_lock($site_id, $token) {
		$key = $this->level2_lock_key($site_id);
		$existing = get_site_option($key, array());
		if (is_array($existing) && isset($existing['token']) && hash_equals((string) $existing['token'], (string) $token)) {
			delete_site_option($key);
		}
	}

	private function create_job($site_id, $action, $payload, $risk, $confirmed = false) {
		global $wpdb;
		$t = $this->table_names();
		$now = $this->now();
		$wpdb->insert($t['jobs'], array(
			'site_id' => intval($site_id),
			'action' => sanitize_key($action),
			'payload_hash' => hash('sha256', $this->json_encode($payload)),
			'requested_by' => get_current_user_id(),
			'status' => 'running',
			'risk_level' => intval($risk),
			'confirmation_status' => intval($risk) >= 2 ? ($confirmed ? 'confirmed' : 'dry_run') : 'not_required',
			'created_at' => $now,
			'started_at' => $now,
		));
		$job_id = intval($wpdb->insert_id);
		$this->event('remote_job_created', $site_id, '', $job_id, array('action' => $action, 'risk' => intval($risk)));
		return $job_id;
	}

	private function finish_job($job_id, $status, $summary) {
		global $wpdb;
		$t = $this->table_names();
		$wpdb->update($t['jobs'], array('status' => sanitize_key($status), 'result_summary' => $this->json_encode($summary), 'finished_at' => $this->now()), array('id' => intval($job_id)));
		$this->job_log($job_id, $status === 'success' ? 'info' : 'error', 'Remote job finished.', array('status' => $status));
	}

	private function job_log($job_id, $level, $message, $metadata = array()) {
		global $wpdb;
		$t = $this->table_names();
		$wpdb->insert($t['job_logs'], array('job_id' => intval($job_id), 'level' => sanitize_key($level), 'message' => sanitize_text_field($message), 'metadata' => $this->json_encode($metadata), 'created_at' => $this->now()));
	}

	public function event($type, $site_id = 0, $site_key = '', $job_id = 0, $metadata = array()) {
		global $wpdb;
		$t = $this->table_names();
		$user = wp_get_current_user();
		$ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		$ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		$wpdb->insert($t['events'], array(
			'event_type' => sanitize_key($type),
			'site_id' => intval($site_id),
			'site_key' => sanitize_text_field($site_key),
			'job_id' => intval($job_id),
			'actor_user_id' => get_current_user_id(),
			'actor_login' => $user && $user->exists() ? $user->user_login : '',
			'ip_hash' => $ip !== '' ? hash('sha256', $ip) : '',
			'user_agent_hash' => $ua !== '' ? hash('sha256', $ua) : '',
			'metadata' => $this->json_encode($this->safe_metadata($metadata)),
			'created_at' => $this->now(),
		));
	}

	private function safe_metadata($metadata) {
		if (!is_array($metadata)) {
			return array();
		}
		$safe = array();
		foreach ($metadata as $key => $value) {
			$key = sanitize_key((string) $key);
			if ($key === '' || in_array($key, array('secret', 'passkey', 'token', 'hmac', 'signature'), true)) {
				continue;
			}
			$safe[$key] = is_scalar($value) ? sanitize_text_field((string) $value) : (is_array($value) ? array_map('sanitize_text_field', array_map('strval', $value)) : '');
		}
		return $safe;
	}
}
