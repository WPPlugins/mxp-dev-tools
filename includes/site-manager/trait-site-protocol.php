<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSiteManagerSiteProtocol {
	public function ajax_action() {
		$method = isset($_POST['method']) ? sanitize_key(wp_unslash($_POST['method'])) : '';
		$allowed_methods = array('import', 'export', 'delete', 'reset', 'login', 'dashboard', 'metadata', 'pair', 'unpair', 'remote_action', 'job');
		if ($method === '' || !in_array($method, $allowed_methods, true) || !isset($_POST['data'])) {
			wp_send_json(array('code' => 401, 'msg' => __('Invalid request parameters.', 'mxp-dev-tools')));
		}
		if (!$this->current_user_can_manage()) {
			wp_send_json(array('code' => 403, 'msg' => __('Insufficient permissions. Only administrators can perform this action.', 'mxp-dev-tools')));
		}
		$nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
		if ($nonce === '' || (!wp_verify_nonce($nonce, $this->nonce_action($method)) && !wp_verify_nonce($nonce, 'mxp-ajax-nonce-for-site-manager-dashboard'))) {
			wp_send_json(array('code' => 401, 'msg' => __('Invalid request verification.', 'mxp-dev-tools')));
		}
		$raw_data = is_scalar($_POST['data']) ? trim((string) wp_unslash($_POST['data'])) : '';
		if ($raw_data === '' && !in_array($method, array('dashboard'), true)) {
			wp_send_json(array('code' => 401, 'msg' => __('Invalid request parameters.', 'mxp-dev-tools')));
		}
		$data = in_array($method, array('import', 'metadata', 'remote_action'), true) ? $raw_data : sanitize_text_field($raw_data);
		switch ($method) {
		case 'dashboard':
		case 'metadata':
		case 'pair':
		case 'unpair':
		case 'remote_action':
		case 'job':
			$this->console->ajax_action($method, $data);
			break;
		case 'import':
			$site_key = $this->update_site_info($data);
			if ($site_key) {
				$pair_result = $this->console->pair_site((string) $site_key);
				$msg = !empty($pair_result['success']) ? __('Imported and paired successfully.', 'mxp-dev-tools') : __('Import succeeded; pairing incomplete.', 'mxp-dev-tools');
				wp_send_json(array('code' => 200, 'msg' => $msg, 'data' => $this->console->dashboard_payload(), 'pairing' => $pair_result, 'site_key' => (string) $site_key));
			} else {
				wp_send_json(array('code' => 500, 'msg' => __('Failed to import settings for the specified site. Verify the data format and source.', 'mxp-dev-tools'), 'data' => '', 'pairing' => array('success' => false, 'message' => 'Import data rejected.')));
			}
			break;
		case 'export':
			$site = $this->get_current_site_info();
			if ($site === false) {
				wp_send_json(array('code' => 500, 'msg' => __('Failed to export settings for this site.', 'mxp-dev-tools'), 'data' => ''));
			}
			wp_send_json(array('code' => 200, 'msg' => 'Done', 'data' => $site));
			break;
		case 'delete':
			$res = $this->delete_site_info($data);
			if ($res) {
				$this->console->record_deleted_site($data);
				wp_send_json(array('code' => 200, 'msg' => 'Done', 'data' => $this->console->dashboard_payload()));
			} else {
				wp_send_json(array('code' => 500, 'msg' => __('Failed to delete settings for the specified site.', 'mxp-dev-tools'), 'data' => ''));
			}
			break;
		case 'reset':
			$res = $this->reset_site_passkey();
			if ($res) {
				$this->console->record_passkey_reset();
				wp_send_json(array('code' => 200, 'msg' => 'Done', 'data' => $this->console->dashboard_payload()));
			} else {
				wp_send_json(array('code' => 500, 'msg' => __('Failed to reset settings for the current site.', 'mxp-dev-tools'), 'data' => ''));
			}
			break;
		case 'login':
			$site = $this->generate_login_request_data($data);
			if ($site !== false) {
				wp_send_json(array('code' => 200, 'msg' => '', 'data' => $site));
			} else {
				wp_send_json(array('code' => 404, 'msg' => __('No site settings available for login', 'mxp-dev-tools'), 'data' => ''));
			}
			break;
		}
		wp_send_json(array('code' => 500, 'msg' => __('The requested method does not exist.', 'mxp-dev-tools')));
	}

	public function generate_login_request_data($site_key = '') {
		if ($site_key == '') {
			return false;
		}
		$site_info = $this->get_site_info($site_key);
		if (empty($site_info) || empty($site_info['site_url']) || empty($site_info['passkey'])) {
			return false;
		}
		$target_url = esc_url_raw($site_info['site_url'], array('http', 'https'));
		if (!$this->is_valid_site_url($target_url)) {
			return false;
		}
		$passkey = (string) $site_info['passkey'];
		$current_timestamp = intval(self::get_current_time());
		if ($this->site_supports_hardened_login($site_info)) {
			$payload = array(
				'type' => 'MDT_SITE_LOGIN_REQUEST',
				'iat' => $current_timestamp,
				'jti' => bin2hex(random_bytes(16)),
				'aud' => untrailingslashit($target_url),
				'iss' => untrailingslashit(get_site_url()),
				'protocol' => 2,
			);
			$mdt_access_token = self::encryp_for_crypto_version(wp_json_encode($payload), $passkey, isset($site_info['crypto_version']) ? intval($site_info['crypto_version']) : 1);
			$hmac = $this->hmac_token($mdt_access_token, $passkey, 'sha256');
		} else {
			$mdt_access_token = self::encryp_legacy('MDT_SITE_LOGIN_REQUEST|' . $current_timestamp, $passkey);
			$hmac = $this->hmac_token($mdt_access_token, $passkey, 'sha1');
		}
		if ($mdt_access_token === false || $hmac === false) {
			return false;
		}
		return array(
			'target_url' => $target_url,
			'hmac' => $hmac,
			'mdt_access_token' => $mdt_access_token,
		);
	}

	// 驗證請求並給予登入
	public function verify_login_request() {
		if (!isset($_POST['mdt_access_token']) || $_POST['mdt_access_token'] == '' || !isset($_POST['hmac']) || $_POST['hmac'] == '') {
			return;
		}
		$mdt_access_token = sanitize_text_field(wp_unslash($_POST['mdt_access_token']));
		$client_hmac = sanitize_text_field(wp_unslash($_POST['hmac']));
		$algorithm = $this->token_uses_authenticated_crypto($mdt_access_token) ? 'sha256' : 'sha1';
		$server_hmac = $this->hmac_token($mdt_access_token, MDT_SITE_PASSKEY, $algorithm);
		if ($server_hmac === false || !hash_equals($server_hmac, $client_hmac)) {
			return;
		}
		$decryp_msg = self::decryp($mdt_access_token);
		if (!is_string($decryp_msg) || $decryp_msg === '') {
			return;
		}
		$login_request = $this->parse_login_request($decryp_msg, $mdt_access_token);
		if ($login_request === false) {
			return;
		}
		$current_timestamp = intval(self::get_current_time());
		if (abs($current_timestamp - $login_request['iat']) >= 15) {
			return;
		}
		if (!$this->login_audience_matches($login_request['aud'])) {
			return;
		}
		if (!$this->login_issuer_is_valid($login_request['iss'])) {
			return;
		}
		$user_id = $this->get_site_manager_login_user_id();
		if ($user_id <= 0) {
			return;
		}
		if (!$this->consume_login_request_once($login_request['jti'])) {
			return;
		}
		if (is_user_logged_in()) {
			wp_clear_auth_cookie();
		}
		wp_set_auth_cookie($user_id, false, is_ssl());
		wp_set_current_user($user_id);
		wp_safe_redirect(admin_url());
		exit;
	}

	// 匯出網站資訊
	public function get_current_site_info() {
		$site_url = get_site_url();
		$info = array(
			'site_url' => $site_url,
			'site_name' => sanitize_text_field(get_option('blogname')),
			'admin_email' => sanitize_email(get_option('admin_email')),
			'ipv4' => self::get_server_ipv4(),
			'ipv6' => self::get_server_ipv6(),
			'dns_record' => array(),
			'whois' => $this->get_whois($site_url),
			'site_manager_version' => self::$VERSION,
			'crypto_version' => self::crypto_version(),
			'login_protocol' => 2,
			'exported_at' => gmdate('c'),
			'home_url' => home_url(),
			'admin_url' => admin_url(),
			'snapshot' => $this->console->current_export_snapshot(),
			'agent_capabilities' => $this->console->agent_capabilities(),
		);
		$dns_record = array();
		if ($info['whois'] !== false && isset($info['whois']['data']['domain']) && $info['whois']['data']['domain'] != '' && isset($info['whois']['data']['registrar']) && $info['whois']['data']['registrar'] != 'localhost' && function_exists('dns_get_record')) {
			$whois_domain = sanitize_text_field($info['whois']['data']['domain']);
			$domain = strtolower((string) wp_parse_url($site_url, PHP_URL_HOST));
			$dns_record['DNS_NS'] = $whois_domain !== '' ? (dns_get_record($whois_domain, DNS_NS) ?: array()) : array();
			$dns_record['DNS_A'] = $domain !== '' ? (dns_get_record($domain, DNS_A) ?: array()) : array();
			$info['dns_record'] = $dns_record;
		}

		$payload = wp_json_encode($info);
		if (!is_string($payload)) {
			return false;
		}
		$encrypted = self::encryp_for_crypto_version($payload, MDT_SITE_PASSKEY, 1);
		return $encrypted === false ? false : MDT_SITE_PASSKEY . '$@$' . $encrypted;
	}

	// 不輸入 key 值就回傳全部資訊
	public function get_site_info($site_key = '') {
		$all_site_info = get_site_option(MDT_SITES_INFO_KEY, array());
		if (!is_array($all_site_info)) {
			$all_site_info = array();
		}
		if ($site_key == '') {
			return $all_site_info;
		}
		if (!isset($all_site_info[$site_key]) || !is_array($all_site_info[$site_key])) {
			return array();
		}
		return $all_site_info[$site_key];
	}

	public function get_public_site_info() {
		$all_site_info = $this->get_site_info();
		foreach ($all_site_info as $site_key => $site_info) {
			if (!is_array($site_info)) {
				unset($all_site_info[$site_key]);
				continue;
			}
			unset($all_site_info[$site_key]['passkey']);
			$all_site_info[$site_key]['credential_status'] = !empty($site_info['passkey']) ? 'stored' : 'missing';
		}
		return $all_site_info;
	}

	// 匯入網站資訊
	public function update_site_info($site = '') {
		if (!is_string($site) || strlen($site) > 262144) {
			return false;
		}
		$site_info = explode('$@$', trim($site), 2);
		if (count($site_info) != 2) {
			return false;
		}
		$passkey = trim($site_info[0]);
		if (!$this->is_valid_passkey($passkey)) {
			return false;
		}
		$decrypted = self::decryp(trim($site_info[1]), $passkey);
		if (!is_string($decrypted) || $decrypted === '') {
			return false;
		}
		$info = json_decode($decrypted, true);
		if (json_last_error() !== JSON_ERROR_NONE || !is_array($info)) {
			return false;
		}
		$info = $this->sanitize_imported_site_info($info);
		if ($info === false) {
			return false;
		}
		$info_key = $this->site_key_from_url($info['site_url']);
		if ($info_key === '') {
			return false;
		}
		$info['passkey'] = $passkey;
		$all_site_info = $this->get_site_info();
		$all_site_info[$info_key] = $info;
		$updated = update_site_option(MDT_SITES_INFO_KEY, $all_site_info);
		$current = $this->get_site_info($info_key);
		if (!$updated && $current !== $info) {
			return false;
		}
		$this->console->record_imported_site($info_key, $info, 'import');
		return $info_key;
	}

	public function delete_site_info($site_key = '') {
		$all_site_info = $this->get_site_info();
		if ($site_key == '' || empty($all_site_info[$site_key])) {
			return false;
		}
		unset($all_site_info[$site_key]);
		return update_site_option(MDT_SITES_INFO_KEY, $all_site_info);
	}

	private function is_valid_site_url($url) {
		$parts = wp_parse_url((string) $url);
		return is_array($parts) && !empty($parts['scheme']) && in_array(strtolower($parts['scheme']), array('http', 'https'), true) && !empty($parts['host']);
	}

	private function is_valid_passkey($passkey) {
		return is_string($passkey) && strlen($passkey) >= 32 && strlen($passkey) <= 256 && strpos($passkey, '$@$') === false && preg_match('/^[A-Za-z0-9_\-:.+=\/]+$/', $passkey);
	}

	private function site_key_from_url($url) {
		if (!$this->is_valid_site_url($url)) {
			return '';
		}
		$parts = wp_parse_url($url);
		$host = strtolower($parts['host']);
		$port = isset($parts['port']) ? ':' . intval($parts['port']) : '';
		$path = isset($parts['path']) ? '/' . trim($parts['path'], '/') : '';
		$path = $path === '/' ? '' : $path;
		return $host . $port . $path;
	}

	private function sanitize_imported_site_info($info) {
		$site_url = isset($info['site_url']) ? esc_url_raw((string) $info['site_url'], array('http', 'https')) : '';
		if (!$this->is_valid_site_url($site_url)) {
			return false;
		}
		$sanitized = array(
			'site_url' => $site_url,
			'site_name' => isset($info['site_name']) ? sanitize_text_field((string) $info['site_name']) : '',
			'admin_email' => isset($info['admin_email']) ? sanitize_email((string) $info['admin_email']) : '',
			'ipv4' => isset($info['ipv4']) ? sanitize_text_field((string) $info['ipv4']) : 'NONE',
			'ipv6' => isset($info['ipv6']) ? sanitize_text_field((string) $info['ipv6']) : 'NONE',
			'dns_record' => isset($info['dns_record']) && is_array($info['dns_record']) ? $this->sanitize_recursive_scalar_array($info['dns_record'], 3) : array(),
			'whois' => isset($info['whois']) && is_array($info['whois']) ? $this->sanitize_recursive_scalar_array($info['whois'], 4) : false,
			'site_manager_version' => isset($info['site_manager_version']) ? sanitize_text_field((string) $info['site_manager_version']) : '',
			'crypto_version' => isset($info['crypto_version']) ? intval($info['crypto_version']) : 0,
			'login_protocol' => isset($info['login_protocol']) ? intval($info['login_protocol']) : 1,
			'exported_at' => isset($info['exported_at']) ? sanitize_text_field((string) $info['exported_at']) : '',
			'home_url' => isset($info['home_url']) ? esc_url_raw((string) $info['home_url'], array('http', 'https')) : $site_url,
			'admin_url' => isset($info['admin_url']) ? esc_url_raw((string) $info['admin_url'], array('http', 'https')) : trailingslashit($site_url) . 'wp-admin/',
			'snapshot' => isset($info['snapshot']) && is_array($info['snapshot']) ? $this->sanitize_recursive_scalar_array($info['snapshot'], 4) : array(),
			'agent_capabilities' => isset($info['agent_capabilities']) && is_array($info['agent_capabilities']) ? $this->sanitize_recursive_scalar_array($info['agent_capabilities'], 3) : array(),
		);
		return $sanitized;
	}

	private function sanitize_recursive_scalar_array($value, $depth = 3) {
		if ($depth < 0) {
			return array();
		}
		if (!is_array($value)) {
			return is_scalar($value) ? sanitize_text_field((string) $value) : '';
		}
		$sanitized = array();
		$count = 0;
		foreach ($value as $key => $item) {
			if ($count >= 100) {
				break;
			}
			$clean_key = is_int($key) ? $key : preg_replace('/[^A-Za-z0-9_\\-]/', '', (string) $key);
			if ($clean_key === '' || $clean_key === null) {
				$clean_key = $count;
			}
			$sanitized[$clean_key] = is_array($item) ? $this->sanitize_recursive_scalar_array($item, $depth - 1) : (is_scalar($item) ? sanitize_text_field((string) $item) : '');
			$count++;
		}
		return $sanitized;
	}

	private function site_supports_hardened_login($site_info) {
		return !empty($site_info['login_protocol']) && intval($site_info['login_protocol']) >= 2;
	}

	private function token_uses_authenticated_crypto($token) {
		return is_string($token) && (strpos($token, 'v2:') === 0 || strpos($token, 'v1:') === 0);
	}

	private function hmac_token($token, $passkey, $algorithm = 'sha256') {
		if (!is_string($token) || $token === '' || !in_array($algorithm, array('sha1', 'sha256'), true)) {
			return false;
		}
		return bin2hex(hash_hmac($algorithm, $token, (string) $passkey, true));
	}

	private function parse_login_request($message, $token) {
		$payload = json_decode($message, true);
		if (json_last_error() === JSON_ERROR_NONE && is_array($payload)) {
			if (empty($payload['type']) || $payload['type'] !== 'MDT_SITE_LOGIN_REQUEST' || empty($payload['iat']) || !is_numeric($payload['iat']) || empty($payload['jti'])) {
				return false;
			}
			return array(
				'iat' => intval($payload['iat']),
				'jti' => sanitize_key((string) $payload['jti']),
				'aud' => isset($payload['aud']) ? esc_url_raw((string) $payload['aud'], array('http', 'https')) : '',
				'iss' => isset($payload['iss']) ? esc_url_raw((string) $payload['iss'], array('http', 'https')) : '',
			);
		}
		$msg_parts = explode('|', $message);
		if (count($msg_parts) != 2 || $msg_parts[0] != 'MDT_SITE_LOGIN_REQUEST' || !is_numeric($msg_parts[1])) {
			return false;
		}
		return array(
			'iat' => intval($msg_parts[1]),
			'jti' => hash('sha256', $token),
			'aud' => '',
			'iss' => '',
		);
	}

	private function consume_login_request_once($jti) {
		$jti = sanitize_key((string) $jti);
		if ($jti === '') {
			return false;
		}
		$key = 'mdt_site_login_replay_' . md5($jti);
		$now = time();
		$expires = $now + (2 * MINUTE_IN_SECONDS);
		$existing = intval(get_site_option($key, 0));
		if ($existing > $now) {
			return false;
		}
		if ($existing > 0) {
			delete_site_option($key);
		}
		return add_site_option($key, $expires);
	}

	private function normalize_login_audience($url) {
		if (!$this->is_valid_site_url($url)) {
			return '';
		}
		$parts = wp_parse_url($url);
		$scheme = strtolower($parts['scheme']);
		$host = strtolower($parts['host']);
		$port = isset($parts['port']) ? ':' . intval($parts['port']) : '';
		$path = isset($parts['path']) ? '/' . trim($parts['path'], '/') : '';
		$path = $path === '/' ? '' : $path;
		return $scheme . '://' . $host . $port . $path;
	}

	private function login_audience_matches($audience) {
		if ($audience === '') {
			return true;
		}
		$normalized_audience = $this->normalize_login_audience($audience);
		if ($normalized_audience === '') {
			return false;
		}
		$current_audiences = array_filter(array(
			$this->normalize_login_audience(get_site_url()),
			$this->normalize_login_audience(home_url()),
		));
		return in_array($normalized_audience, $current_audiences, true);
	}

	private function login_issuer_is_valid($issuer) {
		return $issuer === '' || $this->is_valid_site_url($issuer);
	}

	private function get_site_manager_login_user_id() {
		if (defined('MDT_DISALLOW_FILE_MODS_ADMINS') && is_array(MDT_DISALLOW_FILE_MODS_ADMINS) && count(MDT_DISALLOW_FILE_MODS_ADMINS) > 0) {
			foreach (MDT_DISALLOW_FILE_MODS_ADMINS as $admin_id) {
				$admin_id = intval($admin_id);
				if ($admin_id > 0 && get_user_by('id', $admin_id) && (is_super_admin($admin_id) || user_can($admin_id, 'manage_options'))) {
					return $admin_id;
				}
			}
		}
		$user_ids = get_users(array('login__in' => get_super_admins(), 'fields' => 'ID', 'number' => 1));
		if (!empty($user_ids)) {
			return intval($user_ids[0]);
		}
		$user_ids = get_users(array('role__in' => array('administrator'), 'fields' => 'ID', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1));
		return empty($user_ids) ? 0 : intval($user_ids[0]);
	}

	public static function get_server_ipv4() {
		set_error_handler(function ($errno, $errstr, $errfile, $errline) {
			// error was suppressed with the @-operator
			if (0 === error_reporting()) {
				return false;
			}
			throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
		});

		$ipv4 = 'NONE';
		if (function_exists('socket_create') && function_exists('socket_connect') && function_exists('socket_getsockname') && function_exists('socket_close')) {
			$sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
			try {
				socket_connect($sock, "8.8.8.8", 53);
				socket_getsockname($sock, $qname);
				socket_close($sock);
				$ipv4 = $qname;
			} catch (\Exception $ex) {
				$ipv4 = 'NONE';
			}
		}
		if (function_exists('fsockopen') && 'NONE' === $ipv4 && function_exists('stream_socket_get_name')) {
			try {
				$fp = fsockopen('tcp://8.8.8.8', 53, $errno, $errstr, 5);
				if (!$fp) {
					$ipv4 = "NONE";
				} else {
					$local_endpoint = stream_socket_get_name($fp, false); // 拿到本機請求的 socket 資源
					$ip_parts = explode(':', $local_endpoint);
					$ipv4 = current($ip_parts);
					fclose($fp);
				}
			} catch (\Exception $ex) {
				$ipv4 = 'NONE';
			}
		}
		restore_error_handler();
		return $ipv4;
	}

}
