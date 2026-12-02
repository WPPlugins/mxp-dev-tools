<?php
/**
 * Trusted-proxy-aware request IP resolution.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTRequestIp {
	const CLOUDFLARE_OPTION = 'mxp_security_cloudflare_cidrs';
	const NON_PUBLIC_CIDRS = array(
		'0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
		'172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16',
		'198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
		'::/128', '::1/128', 'fc00::/7', 'fe80::/10', '2001:db8::/32', 'ff00::/8',
	);

	public static function resolve() {
		$remote = self::normalize_ip(self::server_value('REMOTE_ADDR'));
		if ($remote === '' || !MDT_SECURITY_TRUST_PROXY_HEADERS) {
			return $remote;
		}
		$trusted = self::trusted_proxy_cidrs();
		if (!self::ip_in_cidrs($remote, $trusted)) {
			return $remote;
		}

		if (self::ip_in_cidrs($remote, self::cloudflare_proxy_cidrs())) {
			$cloudflare = self::normalize_forwarded_value(self::server_value('HTTP_CF_CONNECTING_IP'));
			if ($cloudflare !== '') {
				if (self::ip_in_cidrs($cloudflare, array('240.0.0.0/4'))) {
					$ipv6 = self::normalize_forwarded_value(self::server_value('HTTP_CF_CONNECTING_IPV6'));
					return $ipv6 !== '' ? $ipv6 : $cloudflare;
				}
				return $cloudflare;
			}
		}

		foreach (array('HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP') as $header) {
			$ip = self::normalize_forwarded_value(self::server_value($header));
			if ($ip !== '') {
				return $ip;
			}
		}
		$ips = self::forwarded_for_ips(self::server_value('HTTP_FORWARDED'));
		if (empty($ips)) {
			$ips = self::ip_list(self::server_value('HTTP_X_FORWARDED_FOR'));
		}
		for ($index = count($ips) - 1; $index >= 0; $index--) {
			if (!self::ip_in_cidrs($ips[$index], $trusted)) {
				return $ips[$index];
			}
		}
		return !empty($ips) ? $ips[0] : $remote;
	}

	public static function context($resolved_ip = '') {
		$ip = self::normalize_ip($resolved_ip !== '' ? $resolved_ip : self::resolve());
		$remote = self::normalize_ip(self::server_value('REMOTE_ADDR'));
		$route = $remote === '' ? 'unknown' : 'direct';
		if (MDT_SECURITY_TRUST_PROXY_HEADERS && $remote !== '') {
			if (self::ip_in_cidrs($remote, self::cloudflare_proxy_cidrs())) {
				$route = 'cloudflare';
			} elseif (self::ip_in_cidrs($remote, self::trusted_proxy_cidrs())) {
				$route = 'trusted_proxy';
			}
		}
		$context = array(
			'ip' => $ip,
			'ip_network_type' => $ip === ''
				? 'unknown'
				: (self::is_public_ip($ip) ? 'public' : 'private_or_reserved'),
			'ip_route' => $route,
		);
		if ($route === 'cloudflare') {
			$country = strtoupper(self::server_value('HTTP_CF_IPCOUNTRY'));
			if (($country === 'T1') || (preg_match('/\A[A-Z]{2}\z/', $country) && $country !== 'XX')) {
				$context['ip_country'] = $country;
			}
		}
		return $context;
	}

	public static function refresh_cloudflare_ranges() {
		if (!MDT_SECURITY_CLOUDFLARE_IPS_AUTO_UPDATE) {
			return false;
		}
		$cidrs = array();
		$http_get = function_exists('wp_safe_remote_get') ? 'wp_safe_remote_get' : 'wp_remote_get';
		foreach (array('https://www.cloudflare.com/ips-v4', 'https://www.cloudflare.com/ips-v6') as $url) {
			$response = $http_get($url, array(
				'timeout' => 3,
				'redirection' => 2,
				'reject_unsafe_urls' => true,
				'limit_response_size' => 8192,
			));
			if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
				return false;
			}
			$body = (string) wp_remote_retrieve_body($response);
			if (strlen($body) > 8192) {
				return false;
			}
			$lines = preg_split('/\r\n|\r|\n/', $body);
			if (!is_array($lines) || count($lines) > 100) {
				return false;
			}
			$cidrs = array_merge($cidrs, $lines);
		}
		$cidrs = self::normalize_cidr_list($cidrs);
		if (empty($cidrs)) {
			return false;
		}
		update_site_option(self::CLOUDFLARE_OPTION, array('updated_at' => time(), 'cidrs' => $cidrs));
		return true;
	}

	public static function cloudflare_ranges_are_stale() {
		$stored = get_site_option(self::CLOUDFLARE_OPTION, array());
		return !is_array($stored)
			|| empty($stored['updated_at'])
			|| (int) $stored['updated_at'] < time() - max(DAY_IN_SECONDS, (int) MDT_SECURITY_CLOUDFLARE_IPS_CACHE_TTL);
	}

	private static function trusted_proxy_cidrs() {
		$cloudflare = self::cloudflare_proxy_cidrs();
		$additional = self::constant_array(MDT_SECURITY_ADDITIONAL_TRUSTED_PROXY_CIDRS);
		$cidrs = array_merge($cloudflare, self::normalize_cidr_list($additional));
		$filtered = apply_filters('mxp_security_trusted_proxy_cidrs', $cidrs);
		return self::normalize_cidr_list(is_array($filtered) ? $filtered : $cidrs);
	}

	private static function cloudflare_proxy_cidrs() {
		$stored = get_site_option(self::CLOUDFLARE_OPTION, array());
		return is_array($stored) && !empty($stored['cidrs']) && is_array($stored['cidrs'])
			? self::normalize_cidr_list($stored['cidrs'])
			: self::default_cloudflare_cidrs();
	}

	private static function default_cloudflare_cidrs() {
		return array(
			'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
			'141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
			'197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
			'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32',
			'2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
			'2a06:98c0::/29', '2c0f:f248::/32',
		);
	}

	private static function forwarded_for_ips($header) {
		$ips = array();
		foreach (explode(',', (string) $header) as $part) {
			foreach (explode(';', $part) as $parameter) {
				$pieces = explode('=', $parameter, 2);
				if (count($pieces) === 2 && strtolower(trim($pieces[0])) === 'for') {
					$ip = self::normalize_forwarded_value($pieces[1]);
					if ($ip !== '') {
						$ips[] = $ip;
					}
					break;
				}
			}
		}
		return $ips;
	}

	private static function ip_list($header) {
		$ips = array();
		foreach (explode(',', (string) $header) as $part) {
			$ip = self::normalize_forwarded_value($part);
			if ($ip !== '') {
				$ips[] = $ip;
			}
		}
		return $ips;
	}

	private static function normalize_forwarded_value($value) {
		$value = trim((string) $value);
		if ($value === '') {
			return '';
		}
		if ($value[0] === '"' && substr($value, -1) === '"') {
			$value = str_replace(array('\\\\', '\\"'), array('\\', '"'), substr($value, 1, -1));
		}
		if (strpos($value, '[') === 0) {
			$end = strpos($value, ']');
			$value = false === $end ? $value : substr($value, 1, $end - 1);
		} elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $value, $matches)) {
			$value = $matches[1];
		}
		return self::normalize_ip($value);
	}

	private static function normalize_ip($ip) {
		$ip = trim((string) $ip);
		if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
			return '';
		}
		$packed = @inet_pton($ip);
		if (is_string($packed) && strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
			$packed = substr($packed, 12);
		}
		$normalized = false === $packed ? false : @inet_ntop($packed);
		return false === $normalized ? $ip : $normalized;
	}

	private static function is_public_ip($ip) {
		return false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
			&& !self::ip_in_cidrs($ip, self::NON_PUBLIC_CIDRS);
	}

	private static function normalize_cidr_list($cidrs) {
		$clean = array();
		foreach (is_array($cidrs) ? $cidrs : array() as $cidr) {
			$cidr = trim((string) $cidr);
			if ($cidr === '') {
				continue;
			}
			if (strpos($cidr, '/') === false) {
				$ip = self::normalize_ip($cidr);
				if ($ip !== '') {
					$clean[] = $ip;
				}
				continue;
			}
			$parts = explode('/', $cidr, 2);
			$network = self::normalize_ip($parts[0]);
			if ($network === '') {
				continue;
			}
			$packed = $network === '' ? false : @inet_pton($network);
			$bits = false === $packed ? 0 : strlen($packed) * 8;
			$prefix = filter_var($parts[1], FILTER_VALIDATE_INT, array('options' => array('min_range' => 0, 'max_range' => $bits)));
			if (false !== $prefix) {
				$clean[] = $network . '/' . (int) $prefix;
			}
		}
		return array_values(array_unique($clean));
	}

	private static function ip_in_cidrs($ip, $cidrs) {
		$ip = self::normalize_ip($ip);
		foreach (is_array($cidrs) ? $cidrs : array() as $cidr) {
			if (strpos($cidr, '/') === false) {
				if ($ip === self::normalize_ip($cidr)) {
					return true;
				}
				continue;
			}
			$parts = explode('/', $cidr, 2);
			$network = self::normalize_ip($parts[0]);
			$ip_bin = @inet_pton($ip);
			$network_bin = @inet_pton($network);
			if (false === $ip_bin || false === $network_bin || strlen($ip_bin) !== strlen($network_bin)) {
				continue;
			}
			$bits = strlen($ip_bin) * 8;
			$prefix = filter_var($parts[1], FILTER_VALIDATE_INT, array('options' => array('min_range' => 0, 'max_range' => $bits)));
			if (false === $prefix) {
				continue;
			}
			$full = intdiv((int) $prefix, 8);
			$remaining = (int) $prefix % 8;
			if ($full > 0 && substr($ip_bin, 0, $full) !== substr($network_bin, 0, $full)) {
				continue;
			}
			if ($remaining === 0) {
				return true;
			}
			$mask = (0xff << (8 - $remaining)) & 0xff;
			if ((ord($ip_bin[$full]) & $mask) === (ord($network_bin[$full]) & $mask)) {
				return true;
			}
		}
		return false;
	}

	private static function constant_array($value) {
		if (is_array($value)) {
			return $value;
		}
		return is_string($value) && $value !== '' ? array_map('trim', explode(',', $value)) : array();
	}

	private static function server_value($key) {
		if (!isset($_SERVER[$key])) {
			return '';
		}
		$value = wp_unslash($_SERVER[$key]);
		return is_scalar($value) ? trim((string) $value) : '';
	}
}
