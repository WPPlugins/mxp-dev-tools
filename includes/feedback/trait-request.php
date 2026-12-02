<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTFeedbackRequest {
	private function decode_client_context($json) {
		$data = json_decode($json, true);
		if (!is_array($data)) {
			return array();
		}
		return $this->sanitize_deep($data);
	}

	private function sanitize_deep($value) {
		if (is_array($value)) {
			$clean = array();
			foreach ($value as $key => $item) {
				$clean[sanitize_key((string) $key)] = $this->sanitize_deep($item);
			}
			return $clean;
		}
		return is_scalar($value) ? sanitize_text_field((string) $value) : '';
	}

	private function rest_error($code, $message, $status, $extra = array()) {
		return new \WP_Error($code, $message, array_merge(array('status' => $status), $extra));
	}

	private function generate_trace_id() {
		return 'mxp_fb_' . gmdate('Ymd_His') . '_' . wp_generate_password(8, false, false);
	}

	private function generate_storage_id() {
		return 'rpt_' . gmdate('Ymd_His') . '_' . strtolower(wp_generate_password(32, false, false));
	}

	private function get_request_ip() {
		$remote_addr = $this->normalize_ip($this->server_value('REMOTE_ADDR'));
		if ($remote_addr === '') {
			return '';
		}
		if (!defined('MDT_FEEDBACK_REPORTER_TRUST_PROXY_HEADERS') || !MDT_FEEDBACK_REPORTER_TRUST_PROXY_HEADERS) {
			return $remote_addr;
		}
		if (!$this->ip_in_cidrs($remote_addr, $this->trusted_proxy_cidrs())) {
			return $remote_addr;
		}
		$client_ip = $this->trusted_proxy_client_ip();
		return $client_ip !== '' ? $client_ip : $remote_addr;
	}

	private function trusted_proxy_client_ip() {
		$cloudflare_ip = $this->normalize_forwarded_ip_value($this->server_value('HTTP_CF_CONNECTING_IP'));
		if ($cloudflare_ip !== '') {
			if ($this->ip_in_cidrs($cloudflare_ip, array('240.0.0.0/4'))) {
				$cloudflare_ipv6 = $this->normalize_forwarded_ip_value($this->server_value('HTTP_CF_CONNECTING_IPV6'));
				if ($cloudflare_ipv6 !== '') {
					return $cloudflare_ipv6;
				}
			}
			return $cloudflare_ip;
		}

		foreach (array('HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP') as $header) {
			$ip = $this->normalize_forwarded_ip_value($this->server_value($header));
			if ($ip !== '') {
				return $ip;
			}
		}

		$ip = $this->select_forwarded_client_ip($this->forwarded_for_ips($this->server_value('HTTP_FORWARDED')));
		if ($ip !== '') {
			return $ip;
		}

		return $this->select_forwarded_client_ip($this->ip_list_header($this->server_value('HTTP_X_FORWARDED_FOR')));
	}

	private function trusted_proxy_cidrs() {
		$fallback_cidrs = $this->normalize_cidr_list($this->constant_array('MDT_FEEDBACK_REPORTER_TRUSTED_PROXY_CIDRS'));
		$additional_cidrs = array_merge(
			$this->normalize_cidr_list($this->constant_array('MDT_FEEDBACK_REPORTER_ADDITIONAL_TRUSTED_PROXY_CIDRS')),
			array_values(array_diff($fallback_cidrs, $this->default_cloudflare_proxy_cidrs()))
		);
		$cidrs = array_merge($this->cloudflare_trusted_proxy_cidrs($fallback_cidrs), $additional_cidrs);
		if (function_exists('apply_filters')) {
			$cidrs = apply_filters('mxp_feedback_reporter_trusted_proxy_cidrs', $cidrs, $fallback_cidrs, $additional_cidrs);
		}
		return $this->normalize_cidr_list(is_array($cidrs) ? $cidrs : array_merge($fallback_cidrs, $additional_cidrs));
	}

	private function default_cloudflare_proxy_cidrs() {
		return $this->normalize_cidr_list(array(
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

	private function cloudflare_trusted_proxy_cidrs($fallback_cidrs) {
		if (!defined('MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_AUTO_UPDATE') || !MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_AUTO_UPDATE) {
			return $fallback_cidrs;
		}
		$cached = get_transient('mxp_feedback_cloudflare_proxy_cidrs');
		if (is_array($cached)) {
			$cached = $this->normalize_cidr_list($cached);
			if (!empty($cached)) {
				return $cached;
			}
		}
		$fetched = $this->fetch_cloudflare_proxy_cidrs();
		if (!empty($fetched)) {
			set_transient('mxp_feedback_cloudflare_proxy_cidrs', $fetched, max(300, (int) MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_CACHE_TTL));
			return $fetched;
		}
		if (!empty($fallback_cidrs)) {
			set_transient('mxp_feedback_cloudflare_proxy_cidrs', $fallback_cidrs, min(3600, max(300, (int) MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_CACHE_TTL)));
		}
		return $fallback_cidrs;
	}

	private function fetch_cloudflare_proxy_cidrs() {
		$cidrs = array();
		$http_get = function_exists('wp_safe_remote_get') ? 'wp_safe_remote_get' : 'wp_remote_get';
		foreach (array((string) MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_V4_URL, (string) MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_V6_URL) as $url) {
			$response = $http_get($url, array(
				'timeout' => 3,
				'redirection' => 2,
				'reject_unsafe_urls' => true,
				'limit_response_size' => 8192,
			));
			if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
				return array();
			}
			$body = (string) wp_remote_retrieve_body($response);
			if (strlen($body) > 8192) {
				return array();
			}
			$lines = preg_split('/\r\n|\r|\n/', $body);
			if (count($lines) > 100) {
				return array();
			}
			foreach ($lines as $line) {
				$line = trim($line);
				if ($line !== '') {
					$cidrs[] = $line;
				}
			}
		}
		return $this->normalize_cidr_list($cidrs);
	}

	private function normalize_cidr_list($cidrs) {
		$clean = array();
		foreach (is_array($cidrs) ? $cidrs : array() as $cidr) {
			$cidr = trim((string) $cidr);
			if ($cidr === '') {
				continue;
			}
			if (strpos($cidr, '/') === false) {
				if ($this->normalize_ip($cidr) !== '') {
					$clean[] = $this->normalize_ip($cidr);
				}
				continue;
			}
			$parts = explode('/', $cidr, 2);
			$network = $this->normalize_ip($parts[0]);
			if ($network === '') {
				continue;
			}
			$packed = @inet_pton($network);
			$bits = $packed === false ? 0 : strlen($packed) * 8;
			$prefix = filter_var($parts[1], FILTER_VALIDATE_INT, array('options' => array('min_range' => 0, 'max_range' => $bits)));
			if ($prefix !== false) {
				$clean[] = $network . '/' . (int) $prefix;
			}
		}
		return array_values(array_unique($clean));
	}

	private function select_forwarded_client_ip($ips) {
		$ips = is_array($ips) ? array_values(array_filter($ips)) : array();
		if (empty($ips)) {
			return '';
		}
		$trusted_cidrs = $this->trusted_proxy_cidrs();
		for ($i = count($ips) - 1; $i >= 0; $i--) {
			if (!$this->ip_in_cidrs($ips[$i], $trusted_cidrs)) {
				return $ips[$i];
			}
		}
		return $ips[0];
	}

	private function forwarded_for_ips($header) {
		$ips = array();
		foreach (explode(',', (string) $header) as $part) {
			foreach (explode(';', $part) as $param) {
				$pieces = explode('=', $param, 2);
				if (count($pieces) !== 2 || strtolower(trim($pieces[0])) !== 'for') {
					continue;
				}
				$ip = $this->normalize_forwarded_ip_value($pieces[1]);
				if ($ip !== '') {
					$ips[] = $ip;
				}
				break;
			}
		}
		return $ips;
	}

	private function ip_list_header($header) {
		$ips = array();
		foreach (explode(',', (string) $header) as $part) {
			$ip = $this->normalize_forwarded_ip_value($part);
			if ($ip !== '') {
				$ips[] = $ip;
			}
		}
		return $ips;
	}

	private function normalize_forwarded_ip_value($value) {
		$value = trim((string) $value);
		if ($value === '') {
			return '';
		}
		if ($value[0] === '"' && substr($value, -1) === '"') {
			$value = str_replace(array('\\\\', '\\"'), array('\\', '"'), substr($value, 1, -1));
		}
		if (strpos($value, '[') === 0) {
			$end = strpos($value, ']');
			$value = $end === false ? $value : substr($value, 1, $end - 1);
		} elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $value, $matches)) {
			$value = $matches[1];
		}
		return $this->normalize_ip($value);
	}

	private function normalize_ip($ip) {
		$ip = trim((string) $ip);
		if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
			return '';
		}
		$packed = @inet_pton($ip);
		if ($packed === false) {
			return $ip;
		}
		$normalized = @inet_ntop($packed);
		return $normalized === false ? $ip : $normalized;
	}

	private function ip_in_cidrs($ip, $cidrs) {
		$ip = $this->normalize_ip($ip);
		if ($ip === '' || !is_array($cidrs)) {
			return false;
		}
		foreach ($cidrs as $cidr) {
			$cidr = trim((string) $cidr);
			if ($cidr === '') {
				continue;
			}
			if (strpos($cidr, '/') === false) {
				if ($ip === $this->normalize_ip($cidr)) {
					return true;
				}
				continue;
			}
			if ($this->ip_matches_cidr($ip, $cidr)) {
				return true;
			}
		}
		return false;
	}

	private function ip_matches_cidr($ip, $cidr) {
		$parts = explode('/', $cidr, 2);
		if (count($parts) !== 2) {
			return false;
		}
		$network = $this->normalize_ip($parts[0]);
		if ($network === '') {
			return false;
		}
		$ip_bin = @inet_pton($ip);
		$network_bin = @inet_pton($network);
		if ($ip_bin === false || $network_bin === false || strlen($ip_bin) !== strlen($network_bin)) {
			return false;
		}
		$bits = strlen($ip_bin) * 8;
		$prefix = filter_var($parts[1], FILTER_VALIDATE_INT, array('options' => array('min_range' => 0, 'max_range' => $bits)));
		if ($prefix === false) {
			return false;
		}
		$full_bytes = intdiv((int) $prefix, 8);
		$remaining_bits = (int) $prefix % 8;
		if ($full_bytes > 0 && substr($ip_bin, 0, $full_bytes) !== substr($network_bin, 0, $full_bytes)) {
			return false;
		}
		if ($remaining_bits === 0) {
			return true;
		}
		$mask = (0xff << (8 - $remaining_bits)) & 0xff;
		return (ord($ip_bin[$full_bytes]) & $mask) === (ord($network_bin[$full_bytes]) & $mask);
	}

	private function server_value($key) {
		if (!isset($_SERVER[$key])) {
			return '';
		}
		$value = wp_unslash($_SERVER[$key]);
		return is_scalar($value) ? trim((string) $value) : '';
	}

	private function button_position() {
		$position = (string) MDT_FEEDBACK_REPORTER_BUTTON_POSITION;
		return in_array($position, array('bottom-right', 'bottom-left'), true) ? $position : 'bottom-right';
	}

	private function admin_button_mode() {
		$mode = (string) MDT_FEEDBACK_REPORTER_ADMIN_BUTTON_MODE;
		return in_array($mode, array('subtle-tab', 'compact-pill'), true) ? $mode : 'subtle-tab';
	}

	private function constant_array($constant) {
		$value = defined($constant) ? constant($constant) : array();
		if (is_array($value)) {
			return $value;
		}
		if (is_string($value) && $value !== '') {
			return array_map('trim', explode(',', $value));
		}
		return array();
	}
}
