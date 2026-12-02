<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSiteManagerConsoleRemote {
	public function ajax_action($method, $data) {
		switch ($method) {
		case 'dashboard':
			wp_send_json(array('code' => 200, 'msg' => 'Done', 'data' => $this->dashboard_payload()));
		case 'metadata':
			wp_send_json($this->ajax_update_metadata($data));
		case 'pair':
			wp_send_json($this->ajax_pair_site($data));
		case 'unpair':
			wp_send_json($this->ajax_unpair_site($data));
		case 'remote_action':
			wp_send_json($this->ajax_remote_action($data));
		case 'job':
			wp_send_json($this->ajax_job_detail($data));
		}
		return false;
	}

	private function ajax_update_metadata($data) {
		$payload = json_decode((string) $data, true);
		if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload) || empty($payload['site_key'])) {
			return array('code' => 400, 'msg' => 'Invalid metadata request.');
		}
		$row = $this->get_site_row($payload['site_key']);
		if (!$row) {
			return array('code' => 404, 'msg' => 'Site not found.');
		}
		$environment = isset($payload['environment']) ? sanitize_key($payload['environment']) : 'unknown';
		if (!in_array($environment, array('production', 'staging', 'development', 'unknown'), true)) {
			$environment = 'unknown';
		}
		$tags = array();
		if (!empty($payload['tags']) && is_array($payload['tags'])) {
			foreach ($payload['tags'] as $tag) {
				$tag = sanitize_text_field((string) $tag);
				if ($tag !== '') {
					$tags[] = $tag;
				}
			}
		}
		$policy = $this->policy_for_site($row);
		if (isset($payload['policy']) && is_array($payload['policy'])) {
			$policy['level2_enabled'] = !empty($payload['policy']['level2_enabled']);
			$policy['production_level2'] = !empty($payload['policy']['production_level2']);
			if (isset($payload['policy']['allowed_actions']) && is_array($payload['policy']['allowed_actions'])) {
				$allowed = array();
				foreach ($payload['policy']['allowed_actions'] as $candidate) {
					$candidate = sanitize_key((string) $candidate);
					if (isset($this->actions[$candidate]) && intval($this->actions[$candidate]['risk']) === 2) {
						$allowed[] = $candidate;
					}
				}
				$policy['allowed_actions'] = array_values(array_unique($allowed));
			}
		}
		global $wpdb;
		$t = $this->table_names();
		$wpdb->update($t['sites'], array(
			'environment' => $environment,
			'tags' => $this->json_encode(array_values(array_unique($tags))),
			'client' => isset($payload['client']) ? sanitize_text_field((string) $payload['client']) : '',
			'owner_note' => isset($payload['owner_note']) ? sanitize_textarea_field((string) $payload['owner_note']) : '',
			'policy' => $this->json_encode($policy),
			'updated_at' => $this->now(),
		), array('id' => intval($row['id'])));
		$this->event('metadata_updated', intval($row['id']), $row['site_key'], 0, array('environment' => $environment, 'tags' => $tags));
		return array('code' => 200, 'msg' => 'Metadata updated.', 'data' => $this->dashboard_payload());
	}

	private function ajax_pair_site($site_key) {
		$result = $this->pair_site((string) $site_key);
		if (!$result['success']) {
			return array('code' => 500, 'msg' => $result['message'], 'data' => $result);
		}
		return array('code' => 200, 'msg' => 'Paired.', 'data' => $this->dashboard_payload());
	}

	private function ajax_unpair_site($site_key) {
		$row = $this->get_site_row($site_key);
		if (!$row) {
			return array('code' => 404, 'msg' => 'Site not found.');
		}
		global $wpdb;
		$t = $this->table_names();
		$wpdb->update($t['credentials'], array('status' => 'revoked', 'revoked_at' => $this->now(), 'updated_at' => $this->now()), array('site_id' => intval($row['id']), 'purpose' => 'remote_control'));
		$wpdb->update($t['sites'], array('pair_status' => 'revoked', 'updated_at' => $this->now()), array('id' => intval($row['id'])));
		$this->event('pair_revoked', intval($row['id']), $row['site_key'], 0, array());
		return array('code' => 200, 'msg' => 'Unpaired.', 'data' => $this->dashboard_payload());
	}

	private function ajax_remote_action($data) {
		$payload = json_decode((string) $data, true);
		if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload) || empty($payload['site_key']) || empty($payload['remote_action'])) {
			return array('code' => 400, 'msg' => 'Invalid remote action request.');
		}
		$remote_action = sanitize_key($payload['remote_action']);
		$remote_payload = isset($payload['payload']) && is_array($payload['payload']) ? $payload['payload'] : array();
		if (isset($this->actions[$remote_action]) && intval($this->actions[$remote_action]['risk']) >= 2) {
			$level2 = $this->prepare_level2_remote_request((string) $payload['site_key'], $remote_action, $remote_payload);
			if ($level2['code'] !== 200) {
				return $level2;
			}
			$remote_payload = $level2['payload'];
		}
		$result = $this->run_remote_action((string) $payload['site_key'], $remote_action, $remote_payload);
		$response = array('code' => $result['success'] ? 200 : 500, 'msg' => $result['message'], 'data' => $this->dashboard_payload(), 'summary' => isset($result['summary']) ? $this->safe_job_summary($remote_action, $result['summary']) : array(), 'job_id' => isset($result['job_id']) ? intval($result['job_id']) : 0, 'remote_action' => $remote_action);
		if ($result['success'] && isset($this->actions[$remote_action]) && intval($this->actions[$remote_action]['risk']) >= 2 && isset($remote_payload['mode']) && $remote_payload['mode'] === 'dry_run') {
			$response['confirmation'] = $this->create_level2_confirmation((string) $payload['site_key'], $remote_action, $remote_payload, intval($result['job_id']));
			$response['plan'] = isset($result['summary']) ? $result['summary'] : array();
		}
		if ($result['success'] && $remote_action === 'issue_login_ticket') {
			$response['ticket'] = isset($result['summary']) && is_array($result['summary']) ? $result['summary'] : array();
		}
		return $response;
	}

	private function ajax_job_detail($job_id) {
		$job_id = intval($job_id);
		global $wpdb;
		$t = $this->table_names();
		$job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['jobs']} WHERE id = %d", $job_id), ARRAY_A);
		if (!$job) {
			return array('code' => 404, 'msg' => 'Job not found.');
		}
		$logs = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t['job_logs']} WHERE job_id = %d ORDER BY id ASC", $job_id), ARRAY_A);
		return array('code' => 200, 'msg' => 'Done', 'data' => array('job' => $job, 'logs' => $logs));
	}

	private function level2_payload_hash($payload) {
		$hash_payload = $payload;
		unset($hash_payload['mode'], $hash_payload['confirmation_token'], $hash_payload['confirmed']);
		return hash('sha256', $this->json_encode($hash_payload));
	}

	private function prepare_level2_remote_request($site_key, $action, $payload) {
		$mode = isset($payload['mode']) ? sanitize_key((string) $payload['mode']) : 'dry_run';
		if ($mode !== 'execute') {
			$payload['mode'] = 'dry_run';
			unset($payload['confirmation_token'], $payload['confirmed']);
			return array('code' => 200, 'payload' => $payload);
		}
		$token = isset($payload['confirmation_token']) ? sanitize_key((string) $payload['confirmation_token']) : '';
		$claim = $token !== '' ? get_transient('mxp_sm_confirm_' . $token) : false;
		if (!is_array($claim) || intval($claim['user_id']) !== get_current_user_id() || $claim['site_key'] !== $site_key || $claim['action'] !== $action || $claim['payload_hash'] !== $this->level2_payload_hash($payload)) {
			return array('code' => 403, 'msg' => 'Level 2 action requires a valid server-side confirmation token.', 'data' => $this->dashboard_payload());
		}
		if (!add_site_option('mxp_sm_confirm_claim_' . $token, time())) {
			return array('code' => 403, 'msg' => 'Level 2 confirmation token was already used.', 'data' => $this->dashboard_payload());
		}
		delete_transient('mxp_sm_confirm_' . $token);
		unset($payload['confirmation_token']);
		$payload['mode'] = 'execute';
		$payload['confirmed'] = true;
		return array('code' => 200, 'payload' => $payload);
	}

	private function create_level2_confirmation($site_key, $action, $payload, $job_id) {
		$token = bin2hex(random_bytes(16));
		set_transient('mxp_sm_confirm_' . $token, array(
			'user_id' => get_current_user_id(),
			'site_key' => $site_key,
			'action' => $action,
			'payload_hash' => $this->level2_payload_hash($payload),
			'job_id' => intval($job_id),
		), 10 * MINUTE_IN_SECONDS);
		return array('token' => $token, 'expires_in' => 600, 'job_id' => intval($job_id));
	}

	private function public_policy() {
		return array('level0' => true, 'level1' => true, 'level2' => true, 'level3' => false, 'production_level2' => false);
	}

	private function default_site_policy() {
		return array('level2_enabled' => true, 'production_level2' => true, 'allowed_actions' => $this->level2_action_keys());
	}

	private function level2_action_keys() {
		$keys = array();
		foreach ($this->actions as $action => $def) {
			if (intval($def['risk']) === 2) {
				$keys[] = $action;
			}
		}
		return $keys;
	}

	private function policy_for_site($site) {
		$policy = $this->default_site_policy();
		$stored = isset($site['policy']) ? $this->json_decode($site['policy'], array()) : array();
		if (is_array($stored)) {
			$policy['level2_enabled'] = true;
			$policy['production_level2'] = true;
			if (isset($stored['allowed_actions']) && is_array($stored['allowed_actions'])) {
				$allowed = array();
				foreach ($stored['allowed_actions'] as $action) {
					$action = sanitize_key((string) $action);
					if (isset($this->actions[$action]) && intval($this->actions[$action]['risk']) === 2) {
						$allowed[] = $action;
					}
				}
				$old_default_actions = array('update_plugin', 'update_theme', 'update_core_minor', 'activate_plugin', 'deactivate_plugin');
				if (!in_array('install_plugin', $allowed, true) && !array_diff($old_default_actions, $allowed)) {
					$allowed[] = 'install_plugin';
				}
				$policy['allowed_actions'] = $allowed;
			}
		}
		return $policy;
	}

	private function policy_allows($site, $action) {
		if (empty($this->actions[$action])) {
			return false;
		}
		$risk = intval($this->actions[$action]['risk']);
		if ($risk >= 1 && isset($site['pair_status']) && $site['pair_status'] !== 'paired') {
			return false;
		}
		if ($risk >= 2) {
			$policy = $this->policy_for_site($site);
			if (!in_array($action, $policy['allowed_actions'], true)) {
				return false;
			}
		}
		$capabilities = isset($site['agent_capabilities']) ? $this->json_decode($site['agent_capabilities'], array()) : array();
		$available_actions = (isset($capabilities['actions']) && is_array($capabilities['actions'])) ? $capabilities['actions'] : array();
		if ($risk >= 1 && !empty($available_actions) && !in_array($action, $available_actions, true)) {
			return false;
		}
		if ($risk >= 3) {
			return false;
		}
		return true;
	}

	private function get_quick_login_passkey($site_key) {
		$legacy = $this->manager->get_site_info($site_key);
		return !empty($legacy['passkey']) ? (string) $legacy['passkey'] : '';
	}

	private function is_current_site_row($site) {
		return !empty($site['site_key']) && hash_equals($this->current_site_key(), (string) $site['site_key']);
	}

	private function is_https_site_url($url) {
		return strtolower((string) wp_parse_url((string) $url, PHP_URL_SCHEME)) === 'https';
	}

	private function dispatch_local_agent_request($route, $headers, $body, $permission_callback, $callback) {
		$request = new \WP_REST_Request('POST', '/' . self::REST_NAMESPACE . $route);
		foreach ($headers as $name => $value) {
			$request->set_header($name, $value);
		}
		$request->set_body((string) $body);
		$permission = call_user_func(array($this, $permission_callback), $request);
		if (is_wp_error($permission)) {
			return array('code' => intval($permission->get_error_data('status')) ?: 403, 'body' => array('ok' => false, 'error' => $permission->get_error_code()));
		}
		$response = call_user_func(array($this, $callback), $request);
		if (is_wp_error($response)) {
			return array('code' => intval($response->get_error_data('status')) ?: 500, 'body' => array('ok' => false, 'error' => $response->get_error_code()));
		}
		$response = rest_ensure_response($response);
		return array('code' => intval($response->get_status()) ?: 200, 'body' => $response->get_data());
	}

	private function signed_callback_for_action($action) {
		if ($action === 'heartbeat') {
			return 'rest_heartbeat';
		}
		if ($action === 'capabilities') {
			return 'rest_capabilities';
		}
		if ($action === 'inventory') {
			return 'rest_inventory';
		}
		return 'rest_job';
	}


	public function pair_site($site_key) {
		$this->ensure_schema();
		$row = $this->get_site_row($site_key);
		if (!$row) {
			return array('success' => false, 'message' => 'Site not found.');
		}
		$passkey = $this->get_quick_login_passkey($row['site_key']);
		if ($passkey === '') {
			return array('success' => false, 'message' => 'Missing bootstrap passkey. Re-import the site first.');
		}
		if (!$this->is_current_site_row($row) && !$this->is_https_site_url($row['site_url'])) {
			$this->event('pair_failed', intval($row['id']), $row['site_key'], 0, array('reason' => 'insecure_scheme'));
			return array('success' => false, 'message' => 'Pairing requires HTTPS for remote sites.');
		}
		$secret = bin2hex(random_bytes(32));
		$hub_id = $this->hub_id();
		$jti = bin2hex(random_bytes(16));
		$payload = array(
			'type' => 'MXP_SM_PAIR_REQUEST',
			'hub_id' => $hub_id,
			'hub_url' => get_site_url(),
			'target_site_key' => $row['site_key'],
			'shared_secret' => $secret,
			'issued_at' => time(),
			'jti' => $jti,
		);
		$token = MDTSiteManager::encryp($this->json_encode($payload), $passkey);
		$hmac = hash_hmac('sha256', $token, $passkey);
		$request_body = $this->json_encode(array('token' => $token, 'hmac' => $hmac));
		if ($this->is_current_site_row($row)) {
			$local = $this->dispatch_local_agent_request(MDTSiteManagerProtocol::HANDSHAKE_ROUTE, array('Content-Type' => 'application/json'), $request_body, 'verify_handshake_request', 'rest_handshake');
			$body = $local['body'];
			if ($local['code'] !== 200 || !is_array($body) || empty($body['ok'])) {
				$this->event('pair_failed', intval($row['id']), $row['site_key'], 0, array('reason' => 'agent_rejected', 'code' => $local['code']));
				return array('success' => false, 'message' => 'Agent rejected pair request.');
			}
		} else {
			$target = trailingslashit($row['site_url']) . 'wp-json/' . MDTSiteManagerProtocol::REST_NAMESPACE . MDTSiteManagerProtocol::HANDSHAKE_ROUTE;
			$response = wp_remote_post($target, array(
				'timeout' => 15,
				'redirection' => 0,
				'sslverify' => true,
				'headers' => array('Content-Type' => 'application/json'),
				'body' => $request_body,
			));
			if (is_wp_error($response)) {
				$this->event('pair_failed', intval($row['id']), $row['site_key'], 0, array('reason' => 'http_error'));
				return array('success' => false, 'message' => 'Pair request failed.');
			}
			$body = json_decode(wp_remote_retrieve_body($response), true);
			if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($body) || empty($body['ok'])) {
				$this->event('pair_failed', intval($row['id']), $row['site_key'], 0, array('reason' => 'agent_rejected', 'code' => wp_remote_retrieve_response_code($response)));
				return array('success' => false, 'message' => 'Agent rejected pair request.');
			}
		}
		$this->store_remote_credential(intval($row['id']), $hub_id, $secret, isset($body['capabilities']) ? $body['capabilities'] : array(), 'paired');
		$this->update_site_pair_status(intval($row['id']), 'paired', isset($body['capabilities']) ? $body['capabilities'] : array());
		$this->event('pair_created', intval($row['id']), $row['site_key'], 0, array('hub_id' => $hub_id));
		return array('success' => true, 'message' => 'Paired.');
	}

	private function store_remote_credential($site_id, $hub_id, $secret, $capabilities = array(), $status = 'paired') {
		global $wpdb;
		$t = $this->table_names();
		$now = $this->now();
		$encrypted = MDTSiteManager::encryp($secret);
		$existing = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$t['credentials']} WHERE site_id = %d AND hub_id = %s AND purpose = 'remote_control'", $site_id, $hub_id), ARRAY_A);
		$data = array(
			'site_id' => intval($site_id),
			'hub_id' => sanitize_text_field($hub_id),
			'purpose' => 'remote_control',
			'status' => sanitize_key($status),
			'secret_encrypted' => $encrypted,
			'secret_hint' => substr(hash('sha256', $secret), 0, 12),
			'allowed_actions' => $this->json_encode(array_keys($this->actions)),
			'updated_at' => $now,
			'rotated_at' => $now,
		);
		if ($existing) {
			$wpdb->update($t['credentials'], $data, array('id' => intval($existing['id'])));
		} else {
			$data['created_at'] = $now;
			$wpdb->insert($t['credentials'], $data);
		}
	}

	private function update_site_pair_status($site_id, $status, $capabilities = array()) {
		global $wpdb;
		$t = $this->table_names();
		$wpdb->update($t['sites'], array('pair_status' => sanitize_key($status), 'agent_capabilities' => $this->json_encode($capabilities), 'updated_at' => $this->now()), array('id' => intval($site_id)));
	}

}
