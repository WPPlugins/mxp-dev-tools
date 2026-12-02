<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSiteManagerConsoleAgent {
	public function register_rest_routes() {
		$this->ensure_schema();
		register_rest_route(MDTSiteManagerProtocol::REST_NAMESPACE, MDTSiteManagerProtocol::HANDSHAKE_ROUTE, array(
			'methods' => 'POST',
			'permission_callback' => array($this, 'verify_handshake_request'),
			'callback' => array($this, 'rest_handshake'),
		));
		foreach (array(
			MDTSiteManagerProtocol::HEARTBEAT_ROUTE => 'heartbeat',
			MDTSiteManagerProtocol::CAPABILITIES_ROUTE => 'capabilities',
			MDTSiteManagerProtocol::INVENTORY_ROUTE => 'inventory',
		) as $route => $handler) {
			register_rest_route(MDTSiteManagerProtocol::REST_NAMESPACE, $route, array(
				'methods' => 'POST',
				'permission_callback' => array($this, 'verify_signed_request'),
				'callback' => array($this, 'rest_' . $handler),
			));
		}
		register_rest_route(MDTSiteManagerProtocol::REST_NAMESPACE, MDTSiteManagerProtocol::JOB_ROUTE, array(
			'methods' => 'POST',
			'permission_callback' => array($this, 'verify_signed_request'),
			'callback' => array($this, 'rest_job'),
		));
	}

	public function verify_handshake_request($request) {
		$body = json_decode((string) $request->get_body(), true);
		if (!is_array($body) || empty($body['token']) || empty($body['hmac'])) {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		$server_hmac = hash_hmac('sha256', (string) $body['token'], MDT_SITE_PASSKEY);
		if (!hash_equals($server_hmac, (string) $body['hmac'])) {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		$plain = MDTSiteManager::decryp((string) $body['token'], MDT_SITE_PASSKEY);
		$payload = json_decode((string) $plain, true);
		if (!is_array($payload) || empty($payload['type']) || $payload['type'] !== 'MXP_SM_PAIR_REQUEST' || empty($payload['hub_id']) || empty($payload['shared_secret']) || empty($payload['jti']) || empty($payload['issued_at'])) {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		if (empty($payload['target_site_key']) || !hash_equals($this->current_site_key(), sanitize_text_field($payload['target_site_key'])) || empty($payload['hub_url']) || esc_url_raw($payload['hub_url']) === '') {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		if (abs(time() - intval($payload['issued_at'])) > self::SIGNATURE_TTL) {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		if (!$this->claim_replay('pair_' . sanitize_key($payload['jti']))) {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		$request->set_param('_mxp_sm_pair_payload', $payload);
		return true;
	}

	public function rest_handshake($request) {
		$payload = $request->get_param('_mxp_sm_pair_payload');
		$site_key = $this->current_site_key();
		$info = array('site_url' => get_site_url(), 'site_name' => get_option('blogname'), 'admin_email' => get_option('admin_email'), 'login_protocol' => 2, 'crypto_version' => MDTSiteManager::crypto_version(), 'site_manager_version' => MDTSiteManager::$VERSION, 'snapshot' => $this->collect_inventory_snapshot());
		$this->record_imported_site($site_key, $info, 'agent_handshake');
		$row = $this->get_site_row($site_key);
		$this->store_remote_credential(intval($row['id']), sanitize_text_field($payload['hub_id']), sanitize_text_field($payload['shared_secret']), $this->agent_capabilities(), 'paired');
		$this->update_site_pair_status(intval($row['id']), 'paired', $this->agent_capabilities());
		$this->event('pair_created', intval($row['id']), $site_key, 0, array('hub_id' => sanitize_text_field($payload['hub_id']), 'role' => 'agent'));
		return rest_ensure_response(array('ok' => true, 'site_key' => $site_key, 'capabilities' => $this->agent_capabilities()));
	}

	private function credential_for_hub($hub_id) {
		$current = $this->get_site_row($this->current_site_key());
		if (!$current) {
			return false;
		}
		global $wpdb;
		$t = $this->table_names();
		$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['credentials']} WHERE site_id = %d AND hub_id = %s AND purpose = 'remote_control' AND status = 'paired' ORDER BY id DESC LIMIT 1", intval($current['id']), $hub_id), ARRAY_A);
		if (!$row) {
			return false;
		}
		$secret = MDTSiteManager::decryp($row['secret_encrypted']);
		if (!is_string($secret) || $secret === '') {
			return false;
		}
		$row['secret'] = $secret;
		return $row;
	}

	public function verify_signed_request($request) {
		$hub_id = sanitize_text_field($request->get_header('x_mxp_sm_hub'));
		$site_key = sanitize_text_field($request->get_header('x_mxp_sm_site'));
		$action = sanitize_key($request->get_header('x_mxp_sm_action'));
		$request_id = sanitize_key($request->get_header('x_mxp_sm_request'));
		$timestamp = intval($request->get_header('x_mxp_sm_timestamp'));
		$body_hash = sanitize_text_field($request->get_header('x_mxp_sm_body_sha256'));
		$signature = sanitize_text_field($request->get_header('x_mxp_sm_signature'));
		$body = (string) $request->get_body();
		if ($hub_id === '' || $site_key === '' || $action === '' || $request_id === '' || $timestamp <= 0 || $body_hash === '' || $signature === '') {
			return new \WP_Error('mxp_sm_bad_signature', 'Signed request rejected.', array('status' => 403));
		}
		if ($site_key !== $this->current_site_key() || abs(time() - $timestamp) > self::SIGNATURE_TTL || !hash_equals(hash('sha256', $body), $body_hash)) {
			return new \WP_Error('mxp_sm_bad_signature', 'Signed request rejected.', array('status' => 403));
		}
		if (empty($this->actions[$action])) {
			return new \WP_Error('mxp_sm_bad_signature', 'Signed request rejected.', array('status' => 403));
		}
		$credential = $this->credential_for_hub($hub_id);
		if (!$credential) {
			return new \WP_Error('mxp_sm_bad_signature', 'Signed request rejected.', array('status' => 403));
		}
		$canonical = implode("\n", array($hub_id, $site_key, $action, $request_id, $timestamp, $body_hash));
		$expected = hash_hmac('sha256', $canonical, $credential['secret']);
		if (!hash_equals($expected, $signature) || !$this->claim_replay('sig_' . $hub_id . '_' . $request_id)) {
			return new \WP_Error('mxp_sm_bad_signature', 'Signed request rejected.', array('status' => 403));
		}
		if (!$this->agent_policy_allows($action)) {
			return new \WP_Error('mxp_sm_policy', 'Action not allowed.', array('status' => 403));
		}
		$request->set_param('_mxp_sm_verified', array('hub_id' => $hub_id, 'site_key' => $site_key, 'action' => $action, 'credential' => intval($credential['id'])));
		return true;
	}

	private function claim_replay($key) {
		$key = 'mxp_sm_replay_' . md5($key);
		if (get_site_option($key, '')) {
			return false;
		}
		return add_site_option($key, time() + self::SIGNATURE_TTL);
	}

	private function agent_policy_allows($action) {
		return isset($this->actions[$action]) && intval($this->actions[$action]['risk']) <= 2;
	}

	public function rest_heartbeat($request) {
		$this->event('heartbeat_success', 0, $this->current_site_key(), 0, array('role' => 'agent'));
		return rest_ensure_response(array('ok' => true, 'site_key' => $this->current_site_key(), 'time' => gmdate('c'), 'snapshot' => $this->collect_inventory_snapshot()));
	}

	public function rest_capabilities($request) {
		return rest_ensure_response(array('ok' => true, 'capabilities' => $this->agent_capabilities()));
	}

	public function rest_inventory($request) {
		return rest_ensure_response(array('ok' => true, 'snapshot' => $this->collect_inventory_snapshot()));
	}

	public function rest_job($request) {
		$verified = $request->get_param('_mxp_sm_verified');
		$body = json_decode((string) $request->get_body(), true);
		$action = isset($body['action']) ? sanitize_key($body['action']) : (isset($verified['action']) ? $verified['action'] : '');
		$payload = isset($body['payload']) && is_array($body['payload']) ? $body['payload'] : array();
		$result = $this->execute_agent_action($action, $payload, is_array($verified) ? $verified : array());
		return rest_ensure_response(array('ok' => $result['success'], 'action' => $action, 'result' => $result));
	}

	private function execute_agent_action($action, $payload = array(), $verified = array()) {
		switch ($action) {
		case 'heartbeat':
			return array('success' => true, 'summary' => array('site_key' => $this->current_site_key(), 'time' => gmdate('c')));
		case 'capabilities':
			return array('success' => true, 'summary' => $this->agent_capabilities());
		case 'inventory':
		case 'refresh_snapshot':
			return array('success' => true, 'summary' => $this->collect_inventory_snapshot());
		case 'clear_object_cache':
			if (function_exists('wp_cache_flush')) {
				$flushed = wp_cache_flush();
				return array('success' => true, 'summary' => array('flushed' => (bool) $flushed));
			}
			return array('success' => false, 'summary' => array('unsupported' => true));
		case 'flush_rewrite_rules':
			flush_rewrite_rules(false);
			return array('success' => true, 'summary' => array('flushed' => true));
		case 'trigger_cron':
			if (!function_exists('spawn_cron')) {
				require_once ABSPATH . 'wp-includes/cron.php';
			}
			$spawned = function_exists('spawn_cron') ? spawn_cron(time()) : false;
			return array('success' => true, 'summary' => array('spawned' => (bool) $spawned));
		case 'rotate_pair_credential':
			return $this->execute_pair_rotation($payload, $verified);
		case 'issue_login_ticket':
			$ticket = $this->generate_local_login_ticket();
			return $ticket ? array('success' => true, 'summary' => $ticket) : array('success' => false, 'summary' => array('error' => 'ticket_failed'));
		case 'install_plugin':
		case 'update_plugin':
		case 'update_theme':
		case 'update_core_minor':
		case 'activate_plugin':
		case 'deactivate_plugin':
			return $this->execute_level2_action($action, $payload);
		default:
			return array('success' => false, 'summary' => array('unsupported' => true));
		}
	}

	private function execute_level2_action($action, $payload) {
		$mode = isset($payload['mode']) ? sanitize_key((string) $payload['mode']) : 'dry_run';
		if (!in_array($mode, array('dry_run', 'execute'), true)) {
			return array('success' => false, 'summary' => array('error' => 'invalid_mode'));
		}
		if ($mode === 'execute' && empty($payload['confirmed'])) {
			return array('success' => false, 'summary' => array('error' => 'confirmation_required'));
		}
		if (is_multisite() && $mode === 'execute') {
			return array('success' => false, 'summary' => array('error' => 'multisite_not_supported'));
		}
		$previous_user_id = get_current_user_id();
		$switched_user = false;
		if ($mode === 'execute' && !current_user_can($this->level2_required_capability($action))) {
			$agent_user_id = $this->agent_admin_user_id();
			if ($agent_user_id <= 0) {
				return array('success' => false, 'summary' => array('error' => 'admin_context_unavailable'));
			}
			wp_set_current_user($agent_user_id);
			$switched_user = true;
		}
		try {
			switch ($action) {
			case 'install_plugin':
				return $this->level2_plugin_install($payload, $mode);
			case 'update_plugin':
				return $this->level2_plugin_update($payload, $mode);
			case 'update_theme':
				return $this->level2_theme_update($payload, $mode);
			case 'update_core_minor':
				return $this->level2_core_update($mode);
			case 'activate_plugin':
				return $this->level2_plugin_activation($payload, true, $mode);
			case 'deactivate_plugin':
				return $this->level2_plugin_activation($payload, false, $mode);
			}
			return array('success' => false, 'summary' => array('unsupported' => true));
		} finally {
			if ($switched_user) {
				wp_set_current_user($previous_user_id);
			}
		}
	}

	private function level2_required_capability($action) {
		if ($action === 'update_theme') {
			return 'update_themes';
		}
		if ($action === 'update_core_minor') {
			return 'update_core';
		}
		if ($action === 'activate_plugin' || $action === 'deactivate_plugin') {
			return 'activate_plugins';
		}
		if ($action === 'install_plugin') {
			return 'install_plugins';
		}
		return 'update_plugins';
	}

	private function agent_admin_user_id() {
		if (user_can(1, 'manage_options')) {
			return 1;
		}
		$users = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
		return empty($users) ? 0 : intval($users[0]);
	}

	private function level2_target($payload, $key = 'target') {
		return isset($payload[$key]) ? sanitize_text_field((string) $payload[$key]) : '';
	}

	private function protected_plugin_files() {
		return array('mxp-dev-tools/mxp-site-manager.php', plugin_basename(dirname(__DIR__) . '/mxp-site-manager.php'));
	}

	private function level2_plugin_update($payload, $mode) {
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$target = $this->level2_target($payload);
		$plugins = get_plugins();
		if ($target === '' || empty($plugins[$target])) {
			return array('success' => false, 'summary' => array('error' => 'plugin_not_found', 'target' => $target));
		}
		$updates = get_site_transient('update_plugins');
		$update = is_object($updates) && isset($updates->response[$target]) ? $updates->response[$target] : null;
		$plan = array('target' => $target, 'name' => isset($plugins[$target]['Name']) ? $plugins[$target]['Name'] : $target, 'current_version' => isset($plugins[$target]['Version']) ? $plugins[$target]['Version'] : '', 'new_version' => is_object($update) && isset($update->new_version) ? $update->new_version : '', 'update_available' => is_object($update));
		if ($mode === 'dry_run') {
			return array('success' => true, 'summary' => array('dry_run' => true, 'plan' => $plan));
		}
		if (!$update) {
			return array('success' => false, 'summary' => array('error' => 'no_update_available', 'plan' => $plan));
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		$upgrader = new \Plugin_Upgrader(new \Automatic_Upgrader_Skin());
		$result = $upgrader->upgrade($target);
		wp_clean_plugins_cache(true);
		$after_plugins = get_plugins();
		return is_wp_error($result) ? array('success' => false, 'summary' => array('error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'before' => $plan)) : array('success' => (bool) $result, 'summary' => array('updated' => (bool) $result, 'before' => $plan, 'after_version' => isset($after_plugins[$target]['Version']) ? $after_plugins[$target]['Version'] : ''));
	}

	private function level2_theme_update($payload, $mode) {
		if (!function_exists('wp_get_themes')) {
			require_once ABSPATH . 'wp-admin/includes/theme.php';
		}
		$target = $this->level2_target($payload);
		$themes = wp_get_themes();
		if ($target === '' || empty($themes[$target])) {
			return array('success' => false, 'summary' => array('error' => 'theme_not_found', 'target' => $target));
		}
		$updates = get_site_transient('update_themes');
		$update = is_object($updates) && isset($updates->response[$target]) ? $updates->response[$target] : array();
		$plan = array('target' => $target, 'name' => $themes[$target]->get('Name'), 'current_version' => $themes[$target]->get('Version'), 'new_version' => is_array($update) && isset($update['new_version']) ? $update['new_version'] : '', 'update_available' => !empty($update));
		if ($mode === 'dry_run') {
			return array('success' => true, 'summary' => array('dry_run' => true, 'plan' => $plan));
		}
		if (empty($update)) {
			return array('success' => false, 'summary' => array('error' => 'no_update_available', 'plan' => $plan));
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$upgrader = new \Theme_Upgrader(new \Automatic_Upgrader_Skin());
		$result = $upgrader->upgrade($target);
		wp_clean_themes_cache(true);
		$after = wp_get_theme($target);
		return is_wp_error($result) ? array('success' => false, 'summary' => array('error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'before' => $plan)) : array('success' => (bool) $result, 'summary' => array('updated' => (bool) $result, 'before' => $plan, 'after_version' => $after->exists() ? $after->get('Version') : ''));
	}

	private function level2_core_update($mode) {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		$updates = function_exists('get_core_updates') ? get_core_updates() : array();
		$current = get_bloginfo('version');
		$current_branch = implode('.', array_slice(preg_split('/[.-]/', $current), 0, 2));
		$candidate = false;
		$candidate_version = '';
		foreach ((array) $updates as $update) {
			if (!is_object($update) || !isset($update->response) || $update->response !== 'upgrade') {
				continue;
			}
			$update_version = isset($update->version) ? (string) $update->version : (isset($update->current) ? (string) $update->current : '');
			if ($update_version === '') {
				continue;
			}
			$target_branch = implode('.', array_slice(preg_split('/[.-]/', $update_version), 0, 2));
			if ($target_branch === $current_branch) {
				$candidate = $update;
				$candidate_version = $update_version;
				break;
			}
		}
		$target = $candidate_version;
		$plan = array('current_version' => $current, 'new_version' => $target, 'update_available' => (bool) $candidate);
		if ($mode === 'dry_run') {
			return array('success' => true, 'summary' => array('dry_run' => true, 'plan' => $plan));
		}
		if (!$candidate) {
			return array('success' => false, 'summary' => array('error' => 'no_update_available', 'plan' => $plan));
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$upgrader = new \Core_Upgrader(new \Automatic_Upgrader_Skin());
		$result = $upgrader->upgrade($candidate);
		return is_wp_error($result) ? array('success' => false, 'summary' => array('error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'before' => $plan)) : array('success' => (bool) $result, 'summary' => array('updated' => (bool) $result, 'before' => $plan, 'after_version' => get_bloginfo('version')));
	}

	private function level2_plugin_activation($payload, $activate, $mode) {
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$target = $this->level2_target($payload);
		$plugins = get_plugins();
		if ($target === '' || empty($plugins[$target])) {
			return array('success' => false, 'summary' => array('error' => 'plugin_not_found', 'target' => $target));
		}
		if (in_array($target, $this->protected_plugin_files(), true)) {
			return array('success' => false, 'summary' => array('error' => 'protected_plugin', 'target' => $target));
		}
		$before = is_plugin_active($target);
		$plan = array('target' => $target, 'name' => isset($plugins[$target]['Name']) ? $plugins[$target]['Name'] : $target, 'current_active' => $before, 'requested_active' => (bool) $activate);
		if ($mode === 'dry_run') {
			return array('success' => true, 'summary' => array('dry_run' => true, 'plan' => $plan));
		}
		if ($activate) {
			$result = activate_plugin($target, '', false, true);
			if (is_wp_error($result)) {
				return array('success' => false, 'summary' => array('error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'before' => $plan));
			}
		} else {
			deactivate_plugins($target, true, false);
		}
		return array('success' => true, 'summary' => array('changed' => true, 'before' => $plan, 'after_active' => is_plugin_active($target)));
	}

	private function plugin_file_for_slug($slug, $plugins = null) {
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = is_array($plugins) ? $plugins : get_plugins();
		foreach ($plugins as $plugin_file => $plugin) {
			$dirname = dirname($plugin_file);
			$basename = basename($plugin_file, '.php');
			$text_domain = isset($plugin['TextDomain']) ? sanitize_key((string) $plugin['TextDomain']) : '';
			if ($plugin_file === $slug . '/' . $slug . '.php' || $dirname === $slug || $basename === $slug || $text_domain === $slug) {
				return $plugin_file;
			}
		}
		return '';
	}

	private function level2_plugin_zip_url($payload) {
		$raw_url = isset($payload['download_url']) ? trim((string) $payload['download_url']) : '';
		$url = esc_url_raw($raw_url, array('http', 'https'));
		$scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
		$host = (string) wp_parse_url($url, PHP_URL_HOST);
		$path = (string) wp_parse_url($url, PHP_URL_PATH);
		if ($raw_url === '' || $url === '' || !in_array($scheme, array('http', 'https'), true) || $host === '' || $path === '' || strtolower(substr($path, -4)) !== '.zip') {
			return array('success' => false, 'summary' => array('error' => 'invalid_download_url'));
		}
		if (function_exists('wp_http_validate_url') && !wp_http_validate_url($url)) {
			return array('success' => false, 'summary' => array('error' => 'unsafe_download_url', 'download_host' => sanitize_text_field($host)));
		}
		if (wp_parse_url($url, PHP_URL_USER) || wp_parse_url($url, PHP_URL_PASS)) {
			return array('success' => false, 'summary' => array('error' => 'download_url_credentials_not_allowed', 'download_host' => sanitize_text_field($host)));
		}
		return array('success' => true, 'url' => $url, 'host' => sanitize_text_field($host));
	}

	private function plugin_file_from_install_result($expected_slug, $before_plugins, $after_plugins) {
		if ($expected_slug !== '') {
			$plugin_file = $this->plugin_file_for_slug($expected_slug, $after_plugins);
			if ($plugin_file !== '') {
				return array('plugin_file' => $plugin_file, 'detected_files' => array());
			}
		}
		$new_plugins = array_diff_key($after_plugins, $before_plugins);
		$detected_files = array_keys($new_plugins);
		sort($detected_files);
		if (count($detected_files) === 1) {
			return array('plugin_file' => $detected_files[0], 'detected_files' => $detected_files);
		}
		return array('plugin_file' => '', 'detected_files' => $detected_files);
	}

	private function remove_directory($path) {
		$path = wp_normalize_path((string) $path);
		if ($path === '' || !is_dir($path)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($iterator as $item) {
			if ($item->isDir()) {
				@rmdir($item->getPathname());
			} else {
				@unlink($item->getPathname());
			}
		}
		@rmdir($path);
	}

	private function plugin_files_from_directory($directory) {
		$directory = wp_normalize_path((string) $directory);
		if ($directory === '' || !is_dir($directory)) {
			return array();
		}
		$base = trailingslashit($directory);
		$plugins = array();
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if (!$file->isFile() || strtolower(substr($file->getFilename(), -4)) !== '.php') {
				continue;
			}
			$path = wp_normalize_path($file->getPathname());
			$data = get_plugin_data($path, false, false);
			if (empty($data['Name'])) {
				continue;
			}
			$relative = ltrim(str_replace($base, '', $path), '/');
			$plugins[$relative] = $data;
		}
		ksort($plugins);
		return $plugins;
	}

	private function level2_external_plugin_package($download_url, $expected_slug) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if (!function_exists('download_url')) {
			return array('success' => false, 'summary' => array('error' => 'download_unavailable'));
		}
		$package = download_url($download_url, 300);
		if (is_wp_error($package)) {
			return array('success' => false, 'summary' => array('error' => $package->get_error_code(), 'message' => $package->get_error_message()));
		}
		$extract_dir = trailingslashit(get_temp_dir()) . 'mxp-sm-plugin-' . wp_generate_uuid4();
		if (!wp_mkdir_p($extract_dir)) {
			@unlink($package);
			return array('success' => false, 'summary' => array('error' => 'temp_dir_unavailable'));
		}
		global $wp_filesystem;
		if (empty($wp_filesystem)) {
			WP_Filesystem();
		}
		$unzip = unzip_file($package, $extract_dir);
		if (is_wp_error($unzip)) {
			$this->remove_directory($extract_dir);
			@unlink($package);
			return array('success' => false, 'summary' => array('error' => $unzip->get_error_code(), 'message' => $unzip->get_error_message()));
		}
		$plugin_files = $this->plugin_files_from_directory($extract_dir);
		$detected_files = array_keys($plugin_files);
		if (count($detected_files) !== 1) {
			$this->remove_directory($extract_dir);
			@unlink($package);
			return array('success' => false, 'summary' => array('error' => 'plugin_zip_must_contain_one_plugin', 'detected_files' => $detected_files));
		}
		$plugin_file = $detected_files[0];
		if ($expected_slug !== '' && $this->plugin_file_for_slug($expected_slug, $plugin_files) !== $plugin_file) {
			$this->remove_directory($extract_dir);
			@unlink($package);
			return array('success' => false, 'summary' => array('error' => 'expected_plugin_slug_not_found', 'plugin_slug' => $expected_slug, 'detected_file' => $plugin_file));
		}
		if (in_array($plugin_file, $this->protected_plugin_files(), true) || $this->plugin_file_for_slug('mxp-dev-tools', $plugin_files) !== '') {
			$this->remove_directory($extract_dir);
			@unlink($package);
			return array('success' => false, 'summary' => array('error' => 'protected_plugin', 'plugin_file' => $plugin_file));
		}
		$this->remove_directory($extract_dir);
		return array('success' => true, 'package' => $package, 'detected_file' => $plugin_file);
	}

	private function level2_plugin_install($payload, $mode) {
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$source_type = isset($payload['source_type']) ? sanitize_key((string) $payload['source_type']) : 'wordpress_org';
		if (!in_array($source_type, array('wordpress_org', 'zip_url'), true)) {
			return array('success' => false, 'summary' => array('error' => 'invalid_source_type', 'source_type' => $source_type));
		}
		$slug = isset($payload['plugin_slug']) ? sanitize_key((string) $payload['plugin_slug']) : '';
		$activate_after = !empty($payload['activate']);
		if ($source_type === 'wordpress_org' && $slug === '') {
			return array('success' => false, 'summary' => array('error' => 'invalid_plugin_slug', 'plugin_slug' => $slug));
		}
		if ($slug !== '' && !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug)) {
			return array('success' => false, 'summary' => array('error' => 'invalid_plugin_slug', 'plugin_slug' => $slug));
		}
		if ($slug === 'mxp-dev-tools') {
			return array('success' => false, 'summary' => array('error' => 'protected_plugin', 'plugin_slug' => $slug));
		}

		$plugins = get_plugins();
		$installed_file = $slug !== '' ? $this->plugin_file_for_slug($slug, $plugins) : '';
		$download_url = '';
		$plan = array(
			'source_type' => $source_type,
			'plugin_slug' => $slug,
			'already_installed' => $installed_file !== '',
			'installed_file' => $installed_file,
			'activate_after_install' => $activate_after,
			'file_mod_allowed' => wp_is_file_mod_allowed('mxp_site_manager_install_plugin'),
		);

		if ($source_type === 'wordpress_org') {
			if (!function_exists('plugins_api')) {
				require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
			}
			$api = plugins_api('plugin_information', array(
				'slug' => $slug,
				'fields' => array(
					'sections' => false,
					'description' => false,
					'short_description' => true,
					'requires' => true,
					'requires_php' => true,
					'rating' => false,
					'ratings' => false,
					'downloaded' => false,
					'last_updated' => true,
					'homepage' => false,
					'versions' => false,
				),
			));
			if (is_wp_error($api)) {
				return array('success' => false, 'summary' => array('error' => $api->get_error_code(), 'message' => $api->get_error_message(), 'plugin_slug' => $slug));
			}
			if (!is_object($api) || empty($api->download_link)) {
				return array('success' => false, 'summary' => array('error' => 'plugin_not_found', 'plugin_slug' => $slug));
			}
			$download_url = (string) $api->download_link;
			$plan['name'] = isset($api->name) ? sanitize_text_field((string) $api->name) : $slug;
			$plan['version'] = isset($api->version) ? sanitize_text_field((string) $api->version) : '';
			$plan['download_source'] = 'WordPress.org';
		} else {
			$url_result = $this->level2_plugin_zip_url($payload);
			if (empty($url_result['success'])) {
				return $url_result;
			}
			$download_url = $url_result['url'];
			$plan['download_source'] = 'External ZIP';
			$plan['download_host'] = $url_result['host'];
			$plan['expected_slug'] = $slug;
			if ($slug === '') {
				unset($plan['plugin_slug']);
			}
		}

		if ($mode === 'dry_run') {
			return array('success' => true, 'summary' => array('dry_run' => true, 'plan' => $plan));
		}
		if (!wp_is_file_mod_allowed('mxp_site_manager_install_plugin')) {
			return array('success' => false, 'summary' => array('error' => 'file_mod_disallowed', 'before' => $plan));
		}
		if ($installed_file !== '') {
			if (in_array($installed_file, $this->protected_plugin_files(), true)) {
				return array('success' => false, 'summary' => array('error' => 'protected_plugin', 'plugin_file' => $installed_file, 'before' => $plan));
			}
			if ($activate_after && !is_plugin_active($installed_file)) {
				$activate_result = activate_plugin($installed_file, '', false, true);
				if (is_wp_error($activate_result)) {
					return array('success' => false, 'summary' => array('error' => $activate_result->get_error_code(), 'message' => $activate_result->get_error_message(), 'before' => $plan));
				}
			}
			return array('success' => true, 'summary' => array('installed' => false, 'already_installed' => true, 'plugin_file' => $installed_file, 'activated' => is_plugin_active($installed_file), 'before' => $plan));
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$package = $download_url;
		$package_file = '';
		if ($source_type === 'zip_url') {
			$package_result = $this->level2_external_plugin_package($download_url, $slug);
			if (empty($package_result['success'])) {
				return $package_result;
			}
			$package = $package_result['package'];
			$package_file = $package;
			$plan['detected_file'] = $package_result['detected_file'];
		}
		$skin = new \Automatic_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader($skin);
		$result = $upgrader->install($package);
		if (is_wp_error($result)) {
			if ($package_file !== '') {
				@unlink($package_file);
			}
			return array('success' => false, 'summary' => array('error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'before' => $plan));
		}
		if (is_wp_error($skin->result)) {
			if ($package_file !== '') {
				@unlink($package_file);
			}
			return array('success' => false, 'summary' => array('error' => $skin->result->get_error_code(), 'message' => $skin->result->get_error_message(), 'before' => $plan));
		}
		if (!$result) {
			if ($package_file !== '') {
				@unlink($package_file);
			}
			return array('success' => false, 'summary' => array('error' => 'install_failed', 'before' => $plan));
		}
		if ($package_file !== '') {
			@unlink($package_file);
		}
		wp_clean_plugins_cache(true);
		$installed_plugins = get_plugins();
		$detected = $this->plugin_file_from_install_result($slug, $plugins, $installed_plugins);
		$plugin_file = $detected['plugin_file'];
		if ($plugin_file === '') {
			return array('success' => false, 'summary' => array('error' => empty($detected['detected_files']) ? 'installed_plugin_file_not_found' : 'installed_plugin_file_ambiguous', 'detected_files' => $detected['detected_files'], 'before' => $plan));
		}
		if (in_array($plugin_file, $this->protected_plugin_files(), true)) {
			return array('success' => false, 'summary' => array('error' => 'protected_plugin', 'plugin_file' => $plugin_file, 'before' => $plan));
		}
		if ($activate_after) {
			$activate_result = activate_plugin($plugin_file, '', false, true);
			if (is_wp_error($activate_result)) {
				return array('success' => false, 'summary' => array('error' => $activate_result->get_error_code(), 'message' => $activate_result->get_error_message(), 'plugin_file' => $plugin_file, 'before' => $plan));
			}
		}
		return array('success' => true, 'summary' => array('installed' => true, 'source_type' => $source_type, 'plugin_file' => $plugin_file, 'name' => isset($installed_plugins[$plugin_file]['Name']) ? $installed_plugins[$plugin_file]['Name'] : (isset($plan['name']) ? $plan['name'] : $plugin_file), 'version' => isset($installed_plugins[$plugin_file]['Version']) ? $installed_plugins[$plugin_file]['Version'] : (isset($plan['version']) ? $plan['version'] : ''), 'activated' => is_plugin_active($plugin_file), 'before' => $plan));
	}

	private function execute_pair_rotation($payload, $verified) {
		$new_secret = isset($payload['new_secret']) ? sanitize_text_field((string) $payload['new_secret']) : '';
		$rotation_id = isset($payload['rotation_id']) ? sanitize_key((string) $payload['rotation_id']) : '';
		$hub_id = isset($verified['hub_id']) ? sanitize_text_field((string) $verified['hub_id']) : '';
		if ($hub_id === '' || $rotation_id === '' || !preg_match('/^[a-f0-9]{64}$/', $new_secret)) {
			return array('success' => false, 'summary' => array('error' => 'invalid_rotation'));
		}
		$this->record_imported_site($this->current_site_key(), array('site_url' => get_site_url(), 'site_name' => get_option('blogname'), 'admin_email' => get_option('admin_email'), 'login_protocol' => 2, 'crypto_version' => MDTSiteManager::crypto_version(), 'site_manager_version' => MDTSiteManager::$VERSION, 'snapshot' => $this->collect_inventory_snapshot()), 'agent_rotation');
		$row = $this->get_site_row($this->current_site_key());
		if (!$row) {
			return array('success' => false, 'summary' => array('error' => 'site_missing'));
		}
		$this->store_remote_credential(intval($row['id']), $hub_id, $new_secret, $this->agent_capabilities(), 'paired');
		$this->update_site_pair_status(intval($row['id']), 'paired', $this->agent_capabilities());
		$this->event('pair_rotated', intval($row['id']), $row['site_key'], 0, array('rotation_id' => $rotation_id, 'role' => 'agent'));
		return array('success' => true, 'summary' => array('rotated' => true, 'rotation_id' => $rotation_id));
	}

	private function generate_local_login_ticket() {
		if (!$this->is_https_site_url(get_site_url())) {
			return false;
		}
		$current_timestamp = intval(MDTSiteManager::get_current_time());
		$payload = array('type' => 'MDT_SITE_LOGIN_REQUEST', 'iat' => $current_timestamp, 'jti' => bin2hex(random_bytes(16)), 'aud' => untrailingslashit(get_site_url()), 'iss' => untrailingslashit(get_site_url()), 'protocol' => 2);
		$token = MDTSiteManager::encryp(wp_json_encode($payload), MDT_SITE_PASSKEY);
		if ($token === false) {
			return false;
		}
		return array('target_url' => get_site_url(), 'mdt_access_token' => $token, 'hmac' => hash_hmac('sha256', $token, MDT_SITE_PASSKEY));
	}

	private function credential_for_site($site_id) {
		global $wpdb;
		$t = $this->table_names();
		$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['credentials']} WHERE site_id = %d AND purpose = 'remote_control' AND status = 'paired' ORDER BY id DESC LIMIT 1", intval($site_id)), ARRAY_A);
		if (!$row) {
			return false;
		}
		$secret = MDTSiteManager::decryp($row['secret_encrypted']);
		if (!is_string($secret) || $secret === '') {
			return false;
		}
		$row['secret'] = $secret;
		return $row;
	}

}
