<?php
/**
 * Bounded public-IP enrichment for security notifications.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTIPIntelligence {
	const CACHE_PREFIX = 'mxp_sec_ip_intel_';
	const PROVIDER = 'IPWhois.io';
	const FAILURE_TTL = HOUR_IN_SECONDS;
	const RATE_LIMIT_TTL = 6 * HOUR_IN_SECONDS;

	public static function lookup($ip) {
		$context = MDTRequestIp::context($ip);
		$ip = isset($context['ip']) ? (string) $context['ip'] : '';
		if ($ip === '' || ($context['ip_network_type'] ?? '') !== 'public') {
			return array();
		}
		$mode = self::mode();
		if ($mode === 'disabled') {
			return array();
		}
		if ($mode !== 'remote_only') {
			$local = MDTIPDatabase::lookup($ip);
			if (!empty($local)) {
				if ($mode === 'local_with_remote_enrichment') {
					return self::merge_local_and_remote($local, self::remote_lookup($ip));
				}
				return $local;
			}
			if ($mode === 'local_only') {
				return self::unavailable('local', MDTIPDatabase::SOURCE . __(' (local database)', 'mxp-dev-tools'));
			}
		}
		$remote = self::remote_lookup($ip);
		if ($mode === 'local_with_remote_fallback' || $mode === 'local_with_remote_enrichment') {
			$remote['ip_intel_source'] = 'remote_fallback';
		}
		return $remote;
	}

	public static function mode() {
		if (!defined('MDT_SECURITY_IP_INTELLIGENCE') || !MDT_SECURITY_IP_INTELLIGENCE) {
			return 'disabled';
		}
		$default = defined('MDT_SECURITY_IP_INTELLIGENCE_MODE')
			? (string) MDT_SECURITY_IP_INTELLIGENCE_MODE
			: 'local_with_remote_enrichment';
		$mode = strtolower(trim((string) apply_filters('mxp_security_ip_intelligence_mode', $default)));
		return in_array($mode, array('local_with_remote_enrichment', 'local_with_remote_fallback', 'local_only', 'remote_only', 'disabled'), true)
			? $mode
			: 'local_with_remote_enrichment';
	}

	public static function investigation_urls($ip) {
		$context = MDTRequestIp::context($ip);
		$ip = isset($context['ip']) ? (string) $context['ip'] : '';
		if ($ip === '' || ($context['ip_network_type'] ?? '') !== 'public') {
			return array();
		}
		$encoded = rawurlencode($ip);
		return array(
			'IPWhois' => 'https://ipwho.is/' . $encoded,
			'AbuseIPDB' => 'https://www.abuseipdb.com/check/' . $encoded,
			'VirusTotal' => 'https://www.virustotal.com/gui/ip-address/' . $encoded,
		);
	}

	public static function cache_key($ip) {
		return self::CACHE_PREFIX . substr(hash('sha256', (string) $ip), 0, 40);
	}

	private static function remote_lookup($ip) {
		$cache_key = self::cache_key($ip);
		$cached = get_site_transient($cache_key);
		if (is_array($cached) && isset($cached['ip_intel_status'])) {
			return $cached;
		}
		$result = self::request($ip);
		$cache_ttl = defined('MDT_SECURITY_IP_INTELLIGENCE_CACHE_TTL')
			? (int) MDT_SECURITY_IP_INTELLIGENCE_CACHE_TTL
			: 7 * DAY_IN_SECONDS;
		$ttl = !empty($result['ip_intel_rate_limited'])
			? self::RATE_LIMIT_TTL
			: (!empty($result['ip_intel_status']) && $result['ip_intel_status'] === 'available'
				? max(DAY_IN_SECONDS, $cache_ttl)
				: self::FAILURE_TTL);
		unset($result['ip_intel_rate_limited']);
		set_site_transient($cache_key, $result, $ttl);
		return $result;
	}

	private static function request($ip) {
		$default_url = 'https://ipwho.is/' . rawurlencode($ip);
		$url = esc_url_raw((string) apply_filters('mxp_security_ip_intelligence_url', $default_url, $ip));
		if ($url === '' || strtolower((string) wp_parse_url($url, PHP_URL_SCHEME)) !== 'https') {
			return self::unavailable('remote', self::PROVIDER);
		}
		$timeout = defined('MDT_SECURITY_IP_INTELLIGENCE_TIMEOUT') ? (float) MDT_SECURITY_IP_INTELLIGENCE_TIMEOUT : 1.0;
		$http_get = function_exists('wp_safe_remote_get') ? 'wp_safe_remote_get' : 'wp_remote_get';
		$response = $http_get($url, array(
			'timeout' => min(3.0, max(0.5, $timeout)),
			'redirection' => 1,
			'reject_unsafe_urls' => true,
			'limit_response_size' => 16384,
			'headers' => array('Accept' => 'application/json'),
		));
		if (is_wp_error($response)) {
			return self::unavailable('remote', self::PROVIDER);
		}
		$status = (int) wp_remote_retrieve_response_code($response);
		if ($status !== 200) {
			$result = self::unavailable('remote', self::PROVIDER);
			$result['ip_intel_rate_limited'] = $status === 429;
			return $result;
		}
		$body = (string) wp_remote_retrieve_body($response);
		if ($body === '' || strlen($body) > 16384) {
			return self::unavailable('remote', self::PROVIDER);
		}
		$data = json_decode($body, true);
		if (!is_array($data) || empty($data['success']) || empty($data['ip']) || !self::same_ip($ip, $data['ip'])) {
			return self::unavailable('remote', self::PROVIDER);
		}
		$result = array(
			'ip_intel_status' => 'available',
			'ip_intel_source' => 'remote',
			'ip_intel_provider' => self::PROVIDER,
			'ip_intel_checked_at' => time(),
		);
		$country = self::clean($data['country'] ?? '', 100);
		$country_code = strtoupper(self::clean($data['country_code'] ?? '', 2));
		if ($country !== '') {
			$result['ip_intel_country'] = $country . ($country_code !== '' ? ' (' . $country_code . ')' : '');
		}
		foreach (array('region' => 'ip_intel_region', 'city' => 'ip_intel_city') as $source => $target) {
			$value = self::clean($data[$source] ?? '', 120);
			if ($value !== '') {
				$result[$target] = $value;
			}
		}
		$connection = isset($data['connection']) && is_array($data['connection']) ? $data['connection'] : array();
		$asn = self::clean($connection['asn'] ?? '', 20);
		if ($asn !== '') {
			$result['ip_intel_asn'] = stripos($asn, 'AS') === 0 ? strtoupper($asn) : 'AS' . $asn;
		}
		foreach (array('org' => 'ip_intel_organization', 'isp' => 'ip_intel_isp', 'domain' => 'ip_intel_domain') as $source => $target) {
			$value = self::clean($connection[$source] ?? '', 200);
			if ($value !== '') {
				$result[$target] = $value;
			}
		}
		$timezone = isset($data['timezone']) && is_array($data['timezone']) ? self::clean($data['timezone']['id'] ?? '', 100) : '';
		if ($timezone !== '') {
			$result['ip_intel_timezone'] = $timezone;
		}
		return $result;
	}

	private static function merge_local_and_remote($local, $remote) {
		if (!is_array($remote) || ($remote['ip_intel_status'] ?? '') !== 'available') {
			return $local;
		}
		$merged = array_merge($remote, $local);
		$merged['ip_intel_status'] = 'available';
		$merged['ip_intel_source'] = 'local_with_remote_enrichment';
		$merged['ip_intel_provider'] = MDTIPDatabase::SOURCE . __(' (local database) + ', 'mxp-dev-tools') . self::PROVIDER;
		$merged['ip_intel_checked_at'] = max(
			isset($local['ip_intel_checked_at']) ? (int) $local['ip_intel_checked_at'] : 0,
			isset($remote['ip_intel_checked_at']) ? (int) $remote['ip_intel_checked_at'] : 0
		);
		return $merged;
	}

	private static function unavailable($source, $provider) {
		return array(
			'ip_intel_status' => 'unavailable',
			'ip_intel_source' => (string) $source,
			'ip_intel_provider' => (string) $provider,
			'ip_intel_checked_at' => time(),
		);
	}

	private static function same_ip($expected, $actual) {
		$expected = @inet_pton((string) $expected);
		$actual = @inet_pton(trim((string) $actual));
		return false !== $expected && false !== $actual && hash_equals($expected, $actual);
	}

	private static function clean($value, $length) {
		if (!is_scalar($value)) {
			return '';
		}
		$value = sanitize_text_field((string) $value);
		return function_exists('mb_substr') ? mb_substr($value, 0, (int) $length) : substr($value, 0, (int) $length);
	}
}
