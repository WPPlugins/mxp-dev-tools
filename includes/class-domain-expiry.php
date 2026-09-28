<?php
/**
 * Domain expiry resolver used by Dev Tools: Snippets.
 *
 * The library is intentionally independent from MDTSnippets so the transport,
 * suffix, RDAP, and WHOIS fallback rules can be tested and maintained without
 * editing the main snippets class.
 */

namespace MxpDevTools\DomainExpiry;

if (!defined('ABSPATH') && !defined('MDT_DOMAIN_EXPIRY_STANDALONE_TEST')) {
	exit;
}

class DomainNormalizer {
	public function host_from_input($input) {
		$raw = trim((string) $input);
		if ($raw === '') {
			return array('ok' => false, 'reason' => 'empty_host', 'input' => $input);
		}

		$host = $raw;
		if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw)) {
			$parsed = parse_url($raw);
			if (!is_array($parsed) || empty($parsed['host'])) {
				return array('ok' => false, 'reason' => 'invalid_url', 'input' => $input);
			}
			$host = $parsed['host'];
		} elseif (strpos($raw, '/') !== false) {
			$parsed = parse_url('https://' . ltrim($raw, '/'));
			if (is_array($parsed) && !empty($parsed['host'])) {
				$host = $parsed['host'];
			}
		}

		$host = trim($host);
		if (preg_match('/^\[(.*)\]$/', $host, $matches)) {
			$host = $matches[1];
		} elseif (substr_count($host, ':') === 1) {
			list($maybe_host, $maybe_port) = explode(':', $host, 2);
			if ($maybe_port !== '' && ctype_digit($maybe_port)) {
				$host = $maybe_host;
			}
		}

		$host = strtolower(trim($host, ". \t\n\r\0\x0B"));
		if ($host === '') {
			return array('ok' => false, 'reason' => 'empty_host', 'input' => $input);
		}
		if ($host === 'localhost') {
			return array('ok' => false, 'reason' => 'localhost', 'input' => $input, 'host' => $host);
		}
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return array('ok' => false, 'reason' => 'ip_address', 'input' => $input, 'host' => $host);
		}

		$ascii = $this->to_ascii($host);
		if ($ascii === '') {
			return array('ok' => false, 'reason' => 'idn_unavailable', 'input' => $input, 'host' => $host);
		}
		if (!$this->is_valid_ascii_domain($ascii)) {
			return array('ok' => false, 'reason' => 'invalid_host', 'input' => $input, 'host' => $host, 'ascii_host' => $ascii);
		}
		if (strpos($ascii, '.') === false) {
			return array('ok' => false, 'reason' => 'single_label_host', 'input' => $input, 'host' => $host, 'ascii_host' => $ascii);
		}

		return array(
			'ok' => true,
			'input' => $input,
			'host' => $host,
			'ascii_host' => $ascii,
		);
	}

	public function to_ascii($domain) {
		$domain = function_exists('mb_strtolower') ? mb_strtolower(trim((string) $domain), 'UTF-8') : strtolower(trim((string) $domain));
		if ($domain === '' || $domain[0] === '.') {
			return '';
		}
		$domain = rtrim($domain, '.');
		if ($domain === '') {
			return '';
		}

		$labels = explode('.', $domain);
		$ascii_labels = array();
		foreach ($labels as $label) {
			if ($label === '') {
				return '';
			}
			if (preg_match('/[^\x20-\x7E]/', $label)) {
				$converted = $this->idn_to_ascii_label($label);
				if ($converted === false || $converted === '') {
					return '';
				}
				$label = $converted;
			}
			$ascii_labels[] = strtolower($label);
		}

		return implode('.', $ascii_labels);
	}

	public function is_valid_ascii_domain($domain) {
		$domain = trim((string) $domain, '.');
		if ($domain === '' || strlen($domain) > 253) {
			return false;
		}

		foreach (explode('.', $domain) as $label) {
			$length = strlen($label);
			if ($length < 1 || $length > 63) {
				return false;
			}
			if (!preg_match('/^[a-z0-9-]+$/', $label)) {
				return false;
			}
			if ($label[0] === '-' || $label[$length - 1] === '-') {
				return false;
			}
		}

		return true;
	}

	private function idn_to_ascii_label($label) {
		if (!preg_match('/[^\x20-\x7E]/', $label)) {
			return $label;
		}
		if (function_exists('idn_to_ascii')) {
			if (defined('INTL_IDNA_VARIANT_UTS46')) {
				$converted = idn_to_ascii($label, defined('IDNA_DEFAULT') ? IDNA_DEFAULT : 0, INTL_IDNA_VARIANT_UTS46);
			} else {
				$converted = idn_to_ascii($label);
			}
			if ($converted !== false && $converted !== '') {
				return $converted;
			}
		}
		return $this->punycode_encode_label($label);
	}

	private function punycode_encode_label($label) {
		$codepoints = $this->utf8_codepoints($label);
		if (empty($codepoints)) {
			return false;
		}

		$output = '';
		$basic_count = 0;
		foreach ($codepoints as $codepoint) {
			if ($codepoint < 0x80) {
				$output .= chr($codepoint);
				$basic_count++;
			}
		}
		$handled_count = $basic_count;
		if ($basic_count > 0) {
			$output .= '-';
		}

		$n = 128;
		$delta = 0;
		$bias = 72;
		$input_length = count($codepoints);
		while ($handled_count < $input_length) {
			$m = PHP_INT_MAX;
			foreach ($codepoints as $codepoint) {
				if ($codepoint >= $n && $codepoint < $m) {
					$m = $codepoint;
				}
			}
			if ($m === PHP_INT_MAX) {
				return false;
			}
			$delta += ($m - $n) * ($handled_count + 1);
			$n = $m;
			foreach ($codepoints as $codepoint) {
				if ($codepoint < $n) {
					$delta++;
				}
				if ($codepoint !== $n) {
					continue;
				}
				$q = $delta;
				for ($k = 36; ; $k += 36) {
					$t = $k <= $bias ? 1 : ($k >= $bias + 26 ? 26 : $k - $bias);
					if ($q < $t) {
						break;
					}
					$output .= $this->punycode_digit($t + (($q - $t) % (36 - $t)));
					$q = (int) floor(($q - $t) / (36 - $t));
				}
				$output .= $this->punycode_digit($q);
				$bias = $this->punycode_adapt($delta, $handled_count + 1, $handled_count === $basic_count);
				$delta = 0;
				$handled_count++;
			}
			$delta++;
			$n++;
		}

		return 'xn--' . $output;
	}

	private function utf8_codepoints($input) {
		$bytes = array_values(unpack('C*', (string) $input));
		$codepoints = array();
		for ($i = 0, $length = count($bytes); $i < $length; $i++) {
			$byte = $bytes[$i];
			if ($byte < 0x80) {
				$codepoints[] = $byte;
			} elseif (($byte & 0xE0) === 0xC0 && isset($bytes[$i + 1])) {
				$codepoints[] = (($byte & 0x1F) << 6) | ($bytes[++$i] & 0x3F);
			} elseif (($byte & 0xF0) === 0xE0 && isset($bytes[$i + 2])) {
				$codepoints[] = (($byte & 0x0F) << 12) | (($bytes[++$i] & 0x3F) << 6) | ($bytes[++$i] & 0x3F);
			} elseif (($byte & 0xF8) === 0xF0 && isset($bytes[$i + 3])) {
				$codepoints[] = (($byte & 0x07) << 18) | (($bytes[++$i] & 0x3F) << 12) | (($bytes[++$i] & 0x3F) << 6) | ($bytes[++$i] & 0x3F);
			} else {
				return array();
			}
		}
		return $codepoints;
	}

	private function punycode_adapt($delta, $points, $first_time) {
		$delta = $first_time ? (int) floor($delta / 700) : (int) floor($delta / 2);
		$delta += (int) floor($delta / $points);
		$k = 0;
		while ($delta > 455) {
			$delta = (int) floor($delta / 35);
			$k += 36;
		}
		return $k + (int) floor((36 * $delta) / ($delta + 38));
	}

	private function punycode_digit($digit) {
		return chr($digit + 22 + 75 * ($digit < 26));
	}
}

class PublicSuffixList {
	private $exact = array();
	private $wildcard = array();
	private $exception = array();
	private $source = 'fallback';
	private $normalizer;

	private static $fallback_rules = array(
		'com', 'net', 'org', 'edu', 'gov', 'mil', 'biz', 'info', 'name', 'pro', 'io', 'ai', 'dev', 'app',
		'tw', 'com.tw', 'net.tw', 'org.tw', 'idv.tw', 'game.tw', 'ebiz.tw', 'club.tw', 'xn--kpry57d',
		'uk', 'co.uk', 'org.uk', 'me.uk', 'ac.uk', 'gov.uk',
		'jp', 'co.jp', 'or.jp', 'ne.jp', 'ac.jp', 'go.jp', 'ed.jp', 'ad.jp', '*.kawasaki.jp', '!city.kawasaki.jp',
		'cn', 'com.cn', 'net.cn', 'org.cn', 'gov.cn', 'xn--55qx5d.cn', 'xn--fiqs8s',
		'hk', 'com.hk', 'net.hk', 'org.hk', 'idv.hk',
		'us', 'ca', 'au', 'com.au', 'net.au', 'org.au', 'nz', 'co.nz', 'org.nz',
	);

	public function __construct($rules_text = '', $source = 'fallback') {
		$this->normalizer = new DomainNormalizer();
		$this->load($rules_text, $source);
	}

	public function load($rules_text, $source = 'remote') {
		$this->exact = array();
		$this->wildcard = array();
		$this->exception = array();
		$loaded = 0;

		if (is_string($rules_text) && trim($rules_text) !== '') {
			$lines = preg_split('/\r\n|\r|\n/', $rules_text);
		} else {
			$lines = self::$fallback_rules;
			$source = 'fallback';
		}

		foreach ($lines as $raw_line) {
			$line = trim((string) $raw_line);
			if ($line === '' || strpos($line, '//') === 0) {
				continue;
			}
			if (strpos($line, '//') !== false) {
				$line = trim(substr($line, 0, strpos($line, '//')));
			}
			if ($line === '') {
				continue;
			}
			if ($line[0] === '!') {
				$rule = $this->normalizer->to_ascii(substr($line, 1));
				if ($rule !== '') {
					$this->exception[$rule] = true;
					$loaded++;
				}
			} elseif (strpos($line, '*.') === 0) {
				$rule = $this->normalizer->to_ascii(substr($line, 2));
				if ($rule !== '') {
					$this->wildcard[$rule] = true;
					$loaded++;
				}
			} else {
				$rule = $this->normalizer->to_ascii($line);
				if ($rule !== '') {
					$this->exact[$rule] = true;
					$loaded++;
				}
			}
		}

		if ($loaded === 0) {
			$this->load('', 'fallback');
			return;
		}

		$this->source = $source;
	}

	public function stats() {
		return array(
			'source' => $this->source,
			'exact_rules' => count($this->exact),
			'wildcard_rules' => count($this->wildcard),
			'exception_rules' => count($this->exception),
		);
	}

	public function get_registrable_domain($domain) {
		$domain = $this->normalizer->to_ascii($domain);
		if ($domain === '' || !$this->normalizer->is_valid_ascii_domain($domain)) {
			return array('ok' => false, 'reason' => 'invalid_host', 'domain' => $domain);
		}

		$labels = explode('.', $domain);
		if (count($labels) < 2) {
			return array('ok' => false, 'reason' => 'single_label_host', 'domain' => $domain);
		}

		$public_suffix = $this->public_suffix($domain);
		$public_suffix_labels = explode('.', $public_suffix);
		if (count($labels) <= count($public_suffix_labels)) {
			return array(
				'ok' => false,
				'reason' => 'public_suffix_only',
				'domain' => $domain,
				'public_suffix' => $public_suffix,
				'psl_source' => $this->source,
			);
		}

		return array(
			'ok' => true,
			'domain' => $domain,
			'public_suffix' => $public_suffix,
			'registrable_domain' => implode('.', array_slice($labels, -1 * (count($public_suffix_labels) + 1))),
			'psl_source' => $this->source,
			'psl_stats' => $this->stats(),
		);
	}

	private function public_suffix($domain) {
		$labels = explode('.', $domain);
		$matches = array();

		for ($i = 0, $count = count($labels); $i < $count; $i++) {
			$candidate = implode('.', array_slice($labels, $i));
			if (isset($this->exception[$candidate])) {
				$exception_labels = explode('.', $candidate);
				return implode('.', array_slice($exception_labels, 1));
			}
			if (isset($this->exact[$candidate])) {
				$matches[] = $candidate;
			}
			if ($i > 0) {
				$wildcard_suffix = implode('.', array_slice($labels, $i));
				if (isset($this->wildcard[$wildcard_suffix])) {
					$matches[] = implode('.', array_slice($labels, $i - 1));
				}
			}
		}

		if (!empty($matches)) {
			usort($matches, array($this, 'longest_rule_first'));
			return $matches[0];
		}

		return end($labels);
	}

	private function longest_rule_first($a, $b) {
		$a_count = substr_count($a, '.');
		$b_count = substr_count($b, '.');
		if ($a_count === $b_count) {
			return 0;
		}
		return $a_count > $b_count ? -1 : 1;
	}
}

class DomainExpiryRepository {
	const RDAP_BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';
	const PUBLIC_SUFFIX_LIST_URL = 'https://publicsuffix.org/list/public_suffix_list.dat';
	const WEPPOS_WHOIS_TLD_URL = 'https://raw.githubusercontent.com/weppos/whois/main/data/tld.json';

	private static $memory = array();

	public static function day() {
		return defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400;
	}

	public static function week() {
		return defined('WEEK_IN_SECONDS') ? WEEK_IN_SECONDS : 604800;
	}

	public static function month() {
		return defined('MONTH_IN_SECONDS') ? MONTH_IN_SECONDS : 2592000;
	}

	public static function feature_enabled() {
		if (defined('MDT_DOMAIN_EXPIRY_CHECK') && MDT_DOMAIN_EXPIRY_CHECK === false) {
			return false;
		}
		return (bool) self::get_option('mxp_domain_expiry_enabled', true);
	}

	public static function store_raw_data() {
		if (defined('MDT_DOMAIN_EXPIRY_STORE_RAW_DATA') && MDT_DOMAIN_EXPIRY_STORE_RAW_DATA === false) {
			return false;
		}
		return true;
	}

	public static function observed_host_retention_days() {
		$days = defined('MDT_DOMAIN_EXPIRY_OBSERVED_HOST_RETENTION_DAYS') ? (int) MDT_DOMAIN_EXPIRY_OBSERVED_HOST_RETENTION_DAYS : 180;
		return max(1, $days);
	}


	public static function raw_data_max_bytes() {
		$max = defined('MDT_DOMAIN_EXPIRY_RAW_DATA_MAX_BYTES') ? (int) MDT_DOMAIN_EXPIRY_RAW_DATA_MAX_BYTES : 200000;
		return max(0, $max);
	}

	public static function raw_response_record($body, $content_type) {
		$body = (string) $body;
		$bytes = strlen($body);
		if (!self::store_raw_data()) {
			return array('stored' => false, 'bytes' => $bytes);
		}
		$max = self::raw_data_max_bytes();
		$stored = $max > 0 && $bytes > $max ? substr($body, 0, $max) : $body;
		return array(
			'stored' => true,
			'content_type' => (string) $content_type,
			'bytes' => $bytes,
			'truncated' => $max > 0 && $bytes > $max,
			'body' => $stored,
		);
	}

	public static function activate() {
		if (function_exists('add_option')) {
			add_option('mxp_domain_expiry_enabled', true, '', false);
			add_option('mxp_domain_expiry_results', array(), '', false);
			add_option('mxp_domain_expiry_observed_hosts', array(), '', false);
			add_option('mxp_domain_expiry_notices_sent', array(), '', false);
		}
	}

	public static function get_option($key, $default = null) {
		if (function_exists('get_option')) {
			return get_option($key, $default);
		}
		return array_key_exists($key, self::$memory) ? self::$memory[$key] : $default;
	}

	public static function update_option($key, $value, $autoload = false) {
		if (function_exists('update_option')) {
			return update_option($key, $value, $autoload);
		}
		self::$memory[$key] = $value;
		return true;
	}

	public function get_results() {
		$results = self::get_option('mxp_domain_expiry_results', array());
		return is_array($results) ? $results : array();
	}

	public function save_results($results) {
		self::update_option('mxp_domain_expiry_results', is_array($results) ? $results : array(), false);
	}

	public function get_observed_host_records() {
		$stored = self::get_option('mxp_domain_expiry_observed_hosts', array());
		$records = $this->normalize_observed_host_records($stored);
		if ($stored !== $records) {
			self::update_option('mxp_domain_expiry_observed_hosts', $records, false);
		}
		return $records;
	}

	public function get_observed_hosts() {
		return array_keys($this->get_observed_host_records());
	}

	public function save_observed_hosts($hosts) {
		self::update_option('mxp_domain_expiry_observed_hosts', $this->normalize_observed_host_records($hosts), false);
	}

	public function record_observed_host($host, $timestamp = null) {
		$host = strtolower(trim((string) $host, ". \t\n\r\0\x0B"));
		if ($host === '') {
			return;
		}
		$now = $timestamp ? (int) $timestamp : time();
		$records = $this->get_observed_host_records();
		$records[$host] = array(
			'host' => $host,
			'first_seen' => isset($records[$host]['first_seen']) ? (int) $records[$host]['first_seen'] : $now,
			'last_seen' => $now,
		);
		self::update_option('mxp_domain_expiry_observed_hosts', $this->normalize_observed_host_records($records, $now), false);
	}

	public function delete_observed_hosts($hosts = array()) {
		$records = $this->get_observed_host_records();
		if (empty($hosts)) {
			$records = array();
		} else {
			foreach ((array) $hosts as $host) {
				unset($records[strtolower(trim((string) $host, ". \t\n\r\0\x0B"))]);
			}
		}
		self::update_option('mxp_domain_expiry_observed_hosts', $records, false);
	}

	private function normalize_observed_host_records($hosts, $now = null) {
		$now = $now ? (int) $now : time();
		$cutoff = $now - self::observed_host_retention_days() * self::day();
		$records = array();
		foreach ((array) $hosts as $key => $value) {
			$host = '';
			$first_seen = $now;
			$last_seen = $now;
			if (is_array($value)) {
				$host = !empty($value['host']) && is_scalar($value['host']) ? (string) $value['host'] : (is_scalar($key) ? (string) $key : '');
				$first_seen = !empty($value['first_seen']) ? (int) $value['first_seen'] : $now;
				$last_seen = !empty($value['last_seen']) ? (int) $value['last_seen'] : $first_seen;
			} elseif (is_string($value)) {
				$host = $value;
			} elseif (is_scalar($key) && is_numeric($value)) {
				$host = (string) $key;
				$first_seen = (int) $value;
				$last_seen = (int) $value;
			}
			$host = strtolower(trim($host, ". \t\n\r\0\x0B"));
			if ($host === '' || $last_seen < $cutoff) {
				continue;
			}
			if (isset($records[$host])) {
				$records[$host]['first_seen'] = min((int) $records[$host]['first_seen'], $first_seen);
				$records[$host]['last_seen'] = max((int) $records[$host]['last_seen'], $last_seen);
				continue;
			}
			$records[$host] = array(
				'host' => $host,
				'first_seen' => $first_seen,
				'last_seen' => $last_seen,
			);
		}
		uasort($records, function ($a, $b) {
			$left = isset($a['last_seen']) ? (int) $a['last_seen'] : 0;
			$right = isset($b['last_seen']) ? (int) $b['last_seen'] : 0;
			if ($left === $right) {
				return 0;
			}
			return $left < $right ? -1 : 1;
		});
		return array_slice($records, -100, null, true);
	}

	public function get_notices_sent() {
		$notices = self::get_option('mxp_domain_expiry_notices_sent', array());
		return is_array($notices) ? $notices : array();
	}

	public function save_notices_sent($notices) {
		self::update_option('mxp_domain_expiry_notices_sent', is_array($notices) ? $notices : array(), false);
	}

	public function get_public_suffix_list_text() {
		$result = $this->get_cached_remote_text('mxp_domain_expiry_public_suffix_list', self::PUBLIC_SUFFIX_LIST_URL, self::day());
		return $result['ok'] ? $result['body'] : '';
	}

	public function get_rdap_bootstrap() {
		$result = $this->get_cached_remote_json('mxp_domain_expiry_rdap_bootstrap', self::RDAP_BOOTSTRAP_URL, self::day());
		return $result['ok'] ? $result['data'] : array();
	}

	public function get_weppos_whois_map() {
		$result = $this->get_cached_remote_json('mxp_domain_expiry_weppos_whois_map', self::WEPPOS_WHOIS_TLD_URL, self::week());
		$map = array();
		if (!$result['ok'] || !is_array($result['data'])) {
			return $map;
		}
		foreach ($result['data'] as $tld => $config) {
			if ($tld === '_' || !is_array($config) || empty($config['host'])) {
				continue;
			}
			$map[strtolower($tld)] = strtolower($config['host']);
		}
		return $map;
	}

	public function get_cached_remote_json($cache_key, $url, $ttl) {
		$cached = self::get_option($cache_key, array());
		if (is_array($cached) && isset($cached['expires_at'], $cached['data']) && time() < (int) $cached['expires_at']) {
			return array('ok' => true, 'data' => $cached['data'], 'source' => 'cache');
		}
		$response = $this->http_get($url, array('timeout' => 8, 'accept' => 'application/json'));
		if (!$response['ok']) {
			if (is_array($cached) && isset($cached['data'])) {
				return array('ok' => true, 'data' => $cached['data'], 'source' => 'expired_cache', 'warning' => $response['error']);
			}
			return array('ok' => false, 'error' => $response['error']);
		}
		$data = json_decode($response['body'], true);
		if (!is_array($data)) {
			return array('ok' => false, 'error' => 'invalid_json');
		}
		self::update_option($cache_key, array('expires_at' => time() + max(60, (int) $ttl), 'data' => $data, 'fetched_at' => time()), false);
		return array('ok' => true, 'data' => $data, 'source' => 'remote');
	}

	public function get_cached_remote_text($cache_key, $url, $ttl) {
		$cached = self::get_option($cache_key, array());
		if (is_array($cached) && isset($cached['expires_at'], $cached['body']) && time() < (int) $cached['expires_at']) {
			return array('ok' => true, 'body' => $cached['body'], 'source' => 'cache');
		}
		$response = $this->http_get($url, array('timeout' => 8, 'accept' => 'text/plain, */*'));
		if (!$response['ok']) {
			if (is_array($cached) && isset($cached['body'])) {
				return array('ok' => true, 'body' => $cached['body'], 'source' => 'expired_cache', 'warning' => $response['error']);
			}
			return array('ok' => false, 'error' => $response['error']);
		}
		self::update_option($cache_key, array('expires_at' => time() + max(60, (int) $ttl), 'body' => $response['body'], 'fetched_at' => time()), false);
		return array('ok' => true, 'body' => $response['body'], 'source' => 'remote');
	}

	public function http_get($url, $args = array()) {
		$timeout = isset($args['timeout']) ? (int) $args['timeout'] : 8;
		$accept = isset($args['accept']) ? $args['accept'] : 'application/json, */*';
		$headers = array('Accept' => $accept, 'User-Agent' => 'MxpDevTools-DomainExpiry/1.0');

		if (function_exists('wp_remote_get')) {
			$response = wp_remote_get($url, array('timeout' => $timeout, 'redirection' => 3, 'headers' => $headers));
			if (function_exists('is_wp_error') && is_wp_error($response)) {
				return array('ok' => false, 'status' => 0, 'error' => $response->get_error_message(), 'body' => '');
			}
			$status = function_exists('wp_remote_retrieve_response_code') ? (int) wp_remote_retrieve_response_code($response) : 0;
			$body = function_exists('wp_remote_retrieve_body') ? (string) wp_remote_retrieve_body($response) : '';
			if ($status === 426 && function_exists('curl_init')) {
				$http2 = $this->curl_get($url, $timeout, $accept, true);
				if ($http2['ok']) {
					$http2['http2_retry'] = true;
					return $http2;
				}
			}
			return array('ok' => $status >= 200 && $status < 300, 'status' => $status, 'error' => $status >= 200 && $status < 300 ? '' : 'http_' . $status, 'body' => $body);
		}

		if (function_exists('curl_init')) {
			$response = $this->curl_get($url, $timeout, $accept, false);
			if (!$response['ok'] && isset($response['status']) && (int) $response['status'] === 426) {
				$http2 = $this->curl_get($url, $timeout, $accept, true);
				if ($http2['ok']) {
					$http2['http2_retry'] = true;
					return $http2;
				}
			}
			return $response;
		}

		$context = stream_context_create(array('http' => array('timeout' => $timeout, 'header' => "Accept: {$accept}\r\nUser-Agent: MxpDevTools-DomainExpiry/1.0\r\n")));
		$body = @file_get_contents($url, false, $context);
		$status = 0;
		if (isset($http_response_header) && is_array($http_response_header) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $matches)) {
			$status = (int) $matches[1];
		}
		return array('ok' => $body !== false && $status >= 200 && $status < 300, 'status' => $status, 'error' => $body === false ? 'request_failed' : ($status >= 200 && $status < 300 ? '' : 'http_' . $status), 'body' => $body === false ? '' : $body);
	}

	private function curl_get($url, $timeout, $accept, $force_http2) {
		$curl = curl_init($url);
		curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
		curl_setopt($curl, CURLOPT_MAXREDIRS, 3);
		curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $timeout);
		curl_setopt($curl, CURLOPT_TIMEOUT, $timeout);
		curl_setopt($curl, CURLOPT_USERAGENT, 'MxpDevTools-DomainExpiry/1.0');
		curl_setopt($curl, CURLOPT_HTTPHEADER, array('Accept: ' . $accept));
		curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
		if ($force_http2 && defined('CURL_HTTP_VERSION_2TLS')) {
			curl_setopt($curl, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2TLS);
		}
		$body = curl_exec($curl);
		$error = curl_error($curl);
		$status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
		curl_close($curl);
		return array('ok' => $body !== false && $status >= 200 && $status < 300, 'status' => $status, 'error' => $body === false ? $error : ($status >= 200 && $status < 300 ? '' : 'http_' . $status), 'body' => $body === false ? '' : $body);
	}
}

class RDAPClient {
	private $repository;
	private $normalizer;

	public function __construct(?DomainExpiryRepository $repository = null) {
		$this->repository = $repository ?: new DomainExpiryRepository();
		$this->normalizer = new DomainNormalizer();
	}

	public function lookup($domain, $timeout = 8) {
		$domain = $this->normalizer->to_ascii($domain);
		$bootstrap = $this->repository->get_rdap_bootstrap();
		if (empty($bootstrap['services']) || !is_array($bootstrap['services'])) {
			return array('ok' => false, 'provider' => 'rdap', 'status' => 'bootstrap_unavailable', 'error' => 'rdap_bootstrap_unavailable');
		}

		$service = $this->find_service($domain, $bootstrap['services']);
		if (!$service['ok']) {
			return array('ok' => false, 'provider' => 'rdap', 'status' => 'no_bootstrap', 'error' => 'no_rdap_bootstrap');
		}

		$url = rtrim($service['base_url'], '/') . '/domain/' . rawurlencode($domain);
		$response = $this->repository->http_get($url, array('timeout' => $timeout, 'accept' => 'application/rdap+json, application/json'));
		$result = array(
			'ok' => false,
			'provider' => 'rdap',
			'status' => 'error',
			'domain' => $domain,
			'rdap_endpoint' => $service['base_url'],
			'rdap_url' => $url,
			'http_status' => isset($response['status']) ? (int) $response['status'] : 0,
			'http2_retry' => !empty($response['http2_retry']),
		);
		$result['raw_response'] = DomainExpiryRepository::raw_response_record(isset($response['body']) ? $response['body'] : '', 'application/rdap+json');

		if (!$response['ok']) {
			$result['status'] = $result['http_status'] === 429 ? 'rate_limited' : ($result['http_status'] === 404 ? 'not_found' : 'error');
			$result['error'] = $response['error'];
			return $result;
		}

		$data = json_decode($response['body'], true);
		if (!is_array($data)) {
			$result['status'] = 'invalid_json';
			$result['error'] = 'invalid_rdap_json';
			return $result;
		}

		$events = $this->extract_events($data);
		$registrar_expiration = $this->event_timestamp($events, 'registrar expiration');
		$registry_expiration = $this->event_timestamp($events, 'expiration');
		$selected = $registrar_expiration ?: $registry_expiration;
		$result['domain_details'] = $this->extract_domain_details($data, $events, $domain);
		if (!$selected) {
			$result['status'] = 'no_expiration_found';
			$result['error'] = 'rdap_no_expiration_event';
			$result['raw_events'] = $events;
			return $result;
		}

		$result['ok'] = true;
		$result['status'] = 'ok';
		$result['confidence'] = 'high';
		$result['registry_expiration'] = $registry_expiration;
		$result['registrar_expiration'] = $registrar_expiration;
		$result['selected_expiration'] = $selected;
		$result['selected_source'] = $registrar_expiration ? 'registrar_expiration' : 'registry_expiration';
		$result['registrar'] = $result['domain_details']['registrar'];
		$result['raw_events'] = $events;
		return $result;
	}

	private function find_service($domain, $services) {
		$labels = explode('.', strtolower($domain));
		for ($i = 0, $count = count($labels); $i < $count; $i++) {
			$suffix = implode('.', array_slice($labels, $i));
			foreach ($services as $service) {
				if (!isset($service[0], $service[1]) || !is_array($service[0]) || !is_array($service[1])) {
					continue;
				}
				$service_labels = array_map('strtolower', $service[0]);
				if (!in_array($suffix, $service_labels, true)) {
					continue;
				}
				$urls = $service[1];
				$https_urls = array_values(array_filter($urls, array($this, 'is_https_url')));
				$chosen = !empty($https_urls) ? $https_urls[0] : (isset($urls[0]) ? $urls[0] : '');
				return array('ok' => $chosen !== '', 'matched_suffix' => $suffix, 'base_url' => $chosen);
			}
		}
		return array('ok' => false);
	}

	private function is_https_url($url) {
		return strpos((string) $url, 'https://') === 0;
	}

	private function extract_events($data) {
		$events = array();
		if (empty($data['events']) || !is_array($data['events'])) {
			return $events;
		}
		foreach ($data['events'] as $event) {
			if (!is_array($event) || empty($event['eventAction']) || empty($event['eventDate'])) {
				continue;
			}
			$events[] = array(
				'action' => strtolower((string) $event['eventAction']),
				'date' => (string) $event['eventDate'],
				'timestamp' => DateParser::parse((string) $event['eventDate']),
			);
		}
		return $events;
	}

	private function event_timestamp($events, $action) {
		foreach ($events as $event) {
			if ($event['action'] === $action && !empty($event['timestamp'])) {
				return (int) $event['timestamp'];
			}
		}
		return null;
	}

	private function extract_registrar($data) {
		$entity = $this->registrar_entity($data);
		return $entity ? $this->vcard_field($entity, 'fn') : '';
	}

	private function extract_domain_details($data, $events, $domain) {
		$registrar = $this->registrar_entity($data);
		return array(
			'domain' => !empty($data['ldhName']) && is_scalar($data['ldhName']) ? (string) $data['ldhName'] : $domain,
			'unicode_domain' => !empty($data['unicodeName']) && is_scalar($data['unicodeName']) ? (string) $data['unicodeName'] : '',
			'registrar' => $registrar ? $this->vcard_field($registrar, 'fn') : '',
			'registrar_ids' => $registrar ? $this->extract_public_ids($registrar) : array(),
			'status' => $this->extract_string_list(isset($data['status']) ? $data['status'] : array()),
			'nameservers' => $this->extract_nameservers($data),
			'dnssec' => isset($data['secureDNS']['delegationSigned']) ? (bool) $data['secureDNS']['delegationSigned'] : null,
			'created_at' => $this->event_timestamp($events, 'registration'),
			'updated_at' => $this->event_timestamp($events, 'last changed'),
			'rdap_database_updated_at' => $this->event_timestamp($events, 'last update of rdap database'),
			'whois_server' => !empty($data['port43']) && is_scalar($data['port43']) ? (string) $data['port43'] : '',
		);
	}

	private function registrar_entity($data) {
		if (empty($data['entities']) || !is_array($data['entities'])) {
			return null;
		}
		foreach ($data['entities'] as $entity) {
			if (is_array($entity) && !empty($entity['roles']) && is_array($entity['roles']) && in_array('registrar', $entity['roles'], true)) {
				return $entity;
			}
		}
		return null;
	}

	private function vcard_field($entity, $name) {
		if (empty($entity['vcardArray'][1]) || !is_array($entity['vcardArray'][1])) {
			return '';
		}
		foreach ($entity['vcardArray'][1] as $field) {
			if (is_array($field) && isset($field[0], $field[3]) && $field[0] === $name && is_scalar($field[3])) {
				return (string) $field[3];
			}
		}
		return '';
	}

	private function extract_public_ids($entity) {
		$ids = array();
		if (empty($entity['publicIds']) || !is_array($entity['publicIds'])) {
			return $ids;
		}
		foreach ($entity['publicIds'] as $id) {
			if (!is_array($id) || empty($id['identifier']) || !is_scalar($id['identifier'])) {
				continue;
			}
			$ids[] = array(
				'type' => !empty($id['type']) && is_scalar($id['type']) ? (string) $id['type'] : '',
				'identifier' => (string) $id['identifier'],
			);
		}
		return $ids;
	}

	private function extract_nameservers($data) {
		$nameservers = array();
		if (empty($data['nameservers']) || !is_array($data['nameservers'])) {
			return $nameservers;
		}
		foreach ($data['nameservers'] as $nameserver) {
			if (!is_array($nameserver)) {
				continue;
			}
			$name = !empty($nameserver['ldhName']) && is_scalar($nameserver['ldhName']) ? (string) $nameserver['ldhName'] : (!empty($nameserver['unicodeName']) && is_scalar($nameserver['unicodeName']) ? (string) $nameserver['unicodeName'] : '');
			$name = strtolower(trim($name, ". \t\n\r\0\x0B"));
			if ($name !== '') {
				$nameservers[] = $name;
			}
		}
		return array_values(array_unique($nameservers));
	}

	private function extract_string_list($values) {
		$list = array();
		foreach ((array) $values as $value) {
			if (is_scalar($value) && (string) $value !== '') {
				$list[] = (string) $value;
			}
		}
		return array_values(array_unique($list));
	}
}

class WhoisClient {
	private $repository;
	private $normalizer;
	private $parser;

	private static $curated_servers = array(
		'ac' => 'whois.nic.ac', 'ae' => 'whois.aeda.net.ae', 'ai' => 'whois.nic.ai', 'am' => 'whois.amnic.net',
		'at' => 'whois.nic.at', 'be' => 'whois.dns.be', 'biz' => 'whois.nic.biz', 'ca' => 'whois.cira.ca',
		'cc' => 'ccwhois.verisign-grs.com', 'ch' => 'whois.nic.ch', 'cn' => 'whois.cnnic.cn', 'co' => 'whois.registry.co',
		'com' => 'whois.verisign-grs.com', 'de' => 'whois.denic.de', 'dk' => 'whois.punktum.dk', 'edu' => 'whois.educause.edu',
		'eu' => 'whois.eu', 'hk' => 'whois.hkirc.hk', 'idv.tw' => 'whois.twnic.net.tw', 'im' => 'whois.nic.im',
		'info' => 'whois.afilias.net', 'io' => 'whois.nic.io', 'jp' => 'whois.jprs.jp', 'kr' => 'whois.kr',
		'li' => 'whois.nic.li', 'me' => 'whois.nic.me', 'mobi' => 'whois.nic.mobi', 'mx' => 'whois.mx',
		'name' => 'whois.nic.name', 'net' => 'whois.verisign-grs.com', 'nl' => 'whois.domain-registry.nl',
		'nu' => 'whois.iis.nu', 'nz' => 'whois.irs.net.nz', 'org' => 'whois.publicinterestregistry.org',
		'ru' => 'whois.tcinet.ru', 'se' => 'whois.iis.se', 'tv' => 'tvwhois.verisign-grs.com', 'tw' => 'whois.twnic.net.tw',
		'uk' => 'whois.nic.uk', 'us' => 'whois.nic.us', 'xn--kpry57d' => 'whois.twnic.net.tw',
	);

	public function __construct(?DomainExpiryRepository $repository = null, ?WhoisParser $parser = null) {
		$this->repository = $repository ?: new DomainExpiryRepository();
		$this->normalizer = new DomainNormalizer();
		$this->parser = $parser ?: new WhoisParser();
	}

	public function lookup($domain, $public_suffix = '', $timeout = 8) {
		$domain = $this->normalizer->to_ascii($domain);
		$server_info = $this->find_server($domain, $public_suffix);
		$result = array(
			'ok' => false,
			'provider' => 'whois',
			'status' => 'error',
			'domain' => $domain,
			'whois_server' => isset($server_info['server']) ? $server_info['server'] : '',
			'whois_server_source' => isset($server_info['source']) ? $server_info['source'] : '',
		);

		if (!$server_info['ok']) {
			$result['status'] = 'no_whois_server';
			$result['error'] = $server_info['error'];
			return $result;
		}

		$response = $this->query_server($server_info['server'], $domain, $public_suffix, $timeout);
		if (!$response['ok']) {
			$result['status'] = 'request_failed';
			$result['error'] = $response['error'];
			return $result;
		}

		$parsed = $this->parser->parse($response['body'], $domain, $public_suffix, $server_info['server']);
		$result['raw_bytes'] = strlen($response['body']);
		$result['raw_response'] = DomainExpiryRepository::raw_response_record($response['body'], 'text/plain');
		if (!$parsed['ok']) {
			$result['status'] = $parsed['status'];
			$result['error'] = $parsed['error'];
			return $result;
		}

		$result['ok'] = true;
		$result['status'] = 'ok';
		$result['confidence'] = $parsed['confidence'];
		$result['selected_expiration'] = $parsed['selected_expiration'];
		$result['selected_source'] = $parsed['selected_source'];
		$result['registrar'] = $parsed['registrar'];
		$result['registry_expiration'] = $parsed['registry_expiration'];
		$result['registrar_expiration'] = $parsed['registrar_expiration'];
		$result['raw_matches'] = $parsed['raw_matches'];
		$result['domain_details'] = $parsed['domain_details'];
		return $result;
	}

	private function find_server($domain, $public_suffix) {
		$tld = $this->tld($domain);
		$suffix = strtolower((string) $public_suffix);
		$servers = self::$curated_servers;
		if (function_exists('apply_filters')) {
			$filtered = apply_filters('mxp_domain_expiry_whois_servers', $servers);
			if (is_array($filtered)) {
				$servers = $filtered;
			}
		}
		if ($suffix !== '' && isset($servers[$suffix])) {
			return array('ok' => true, 'server' => $servers[$suffix], 'source' => 'curated_suffix');
		}
		if (isset($servers[$tld])) {
			return array('ok' => true, 'server' => $servers[$tld], 'source' => 'curated_tld');
		}

		$weppos = $this->repository->get_weppos_whois_map();
		if ($suffix !== '' && isset($weppos[$suffix])) {
			return array('ok' => true, 'server' => $weppos[$suffix], 'source' => 'weppos_suffix');
		}
		if (isset($weppos[$tld])) {
			return array('ok' => true, 'server' => $weppos[$tld], 'source' => 'weppos_tld');
		}

		$iana = $this->iana_server($domain);
		if ($iana['ok']) {
			return array('ok' => true, 'server' => $iana['server'], 'source' => 'iana_domain');
		}
		$iana = $this->iana_server($tld);
		if ($iana['ok']) {
			return array('ok' => true, 'server' => $iana['server'], 'source' => 'iana_tld');
		}

		return array('ok' => false, 'error' => 'no_whois_server');
	}

	private function iana_server($query) {
		$response = $this->query_server('whois.iana.org', $this->normalizer->to_ascii($query), '', 5, false);
		if (!$response['ok']) {
			return array('ok' => false, 'error' => $response['error']);
		}
		if (preg_match('/^[ \t]*(?:refer|whois):[ \t]*(\S+)[ \t]*$/mi', $response['body'], $matches) && $this->valid_server($matches[1])) {
			return array('ok' => true, 'server' => strtolower($matches[1]));
		}
		return array('ok' => false, 'error' => 'iana_no_whois_field');
	}

	private function query_server($server, $domain, $public_suffix, $timeout, $decorate_query = true) {
		if (!$this->valid_server($server) || !function_exists('fsockopen')) {
			return array('ok' => false, 'error' => 'whois_unavailable');
		}
		$errno = 0;
		$errstr = '';
		$socket = @fsockopen($server, 43, $errno, $errstr, $timeout);
		if (!$socket) {
			return array('ok' => false, 'error' => trim($errstr) !== '' ? $errstr : 'connect_failed_' . $errno);
		}
		stream_set_timeout($socket, $timeout);
		$query = $decorate_query ? $this->query_for_server($server, $domain, $public_suffix) : $domain;
		fwrite($socket, $query . "\r\n");
		$response = '';
		while (!feof($socket) && strlen($response) < 200000) {
			$chunk = fgets($socket, 4096);
			if ($chunk === false) {
				break;
			}
			$response .= $chunk;
		}
		fclose($socket);
		$response = $this->to_utf8($response);
		return array('ok' => trim($response) !== '', 'body' => $response, 'error' => trim($response) === '' ? 'empty_response' : '');
	}

	private function query_for_server($server, $domain, $public_suffix) {
		if ($server === 'whois.jprs.jp') {
			return $domain . '/e';
		}
		return $domain;
	}

	private function tld($domain) {
		$parts = explode('.', $domain);
		return strtolower(end($parts));
	}

	private function valid_server($server) {
		return is_string($server) && preg_match('/^[a-z0-9.-]+$/i', $server) && strpos($server, '..') === false;
	}

	private function to_utf8($text) {
		if (function_exists('mb_detect_encoding') && function_exists('mb_convert_encoding')) {
			$encoding = mb_detect_encoding($text, array('UTF-8', 'ISO-8859-1', 'ISO-8859-15', 'ASCII', 'CP936', 'EUC-CN', 'BIG-5', 'JIS', 'eucJP-win', 'SJIS-win', 'EUC-JP'), true);
			if ($encoding) {
				return mb_convert_encoding($text, 'UTF-8', $encoding);
			}
		}
		return $text;
	}

}

class WhoisParser {
	private $patterns = array(
		'registrar_expiration' => array(
			array('pattern' => '/Registrar Registration Expiration Date:\s*(.+)$/im', 'confidence' => 'medium'),
		),
		'registry_expiration' => array(
			array('pattern' => '/Registry Expiry Date:\s*(.+)$/im', 'confidence' => 'medium'),
			array('pattern' => '/Registry Expiration Date:\s*(.+)$/im', 'confidence' => 'medium'),
			array('pattern' => '/Record expires on\s*(.+)$/im', 'confidence' => 'medium'),
			array('pattern' => '/Expiry date:\s*(.+)$/im', 'confidence' => 'medium'),
			array('pattern' => '/Expiry Date:\s*(.+)$/im', 'confidence' => 'medium'),
			array('pattern' => '/Expiration Date:\s*(.+)$/im', 'confidence' => 'low'),
			array('pattern' => '/Expires On:\s*(.+)$/im', 'confidence' => 'low'),
			array('pattern' => '/expires\.*:\s*(.+)$/im', 'confidence' => 'low'),
			array('pattern' => '/expire:\s*(.+)$/im', 'confidence' => 'low'),
			array('pattern' => '/paid-till:\s*(.+)$/im', 'confidence' => 'low'),
			array('pattern' => '/\[Expires on\]\s*(.+)$/im', 'confidence' => 'medium'),
			array('pattern' => '/\[有効期限\]\s*(.+)$/um', 'confidence' => 'medium'),
		),
	);

	public function parse($body, $domain, $public_suffix, $server) {
		$registrar = $this->first_match('/Registrar:\s*(.+)$/im', $body);
		$matches = array();
		$registrar_expiration = $this->match_date('registrar_expiration', $body, $matches);
		$registry_expiration = $this->match_date('registry_expiration', $body, $matches);
		$selected = $registrar_expiration ?: $registry_expiration;
		if (!$selected) {
			return array('ok' => false, 'status' => $this->is_unregistered($body) ? 'unregistered' : 'no_expiration_found', 'error' => $this->is_unregistered($body) ? 'domain_unregistered' : 'whois_no_expiration_match');
		}

		$confidence = 'low';
		foreach ($matches as $match) {
			if (!empty($match['timestamp']) && (int) $match['timestamp'] === (int) $selected) {
				$confidence = $match['confidence'];
				break;
			}
		}

		return array(
			'ok' => true,
			'confidence' => $confidence,
			'selected_expiration' => $selected,
			'selected_source' => $registrar_expiration ? 'whois_registrar_expiration' : 'whois_registry_expiration',
			'registrar_expiration' => $registrar_expiration,
			'registry_expiration' => $registry_expiration,
			'registrar' => $registrar,
			'raw_matches' => $matches,
			'domain_details' => $this->domain_details($body, $domain, $server, $registrar),
		);
	}

	private function match_date($bucket, $body, &$matches) {
		if (empty($this->patterns[$bucket])) {
			return null;
		}
		foreach ($this->patterns[$bucket] as $config) {
			if (!preg_match($config['pattern'], $body, $match)) {
				continue;
			}
			$raw = trim($match[1]);
			$timestamp = DateParser::parse($raw);
			$matches[] = array('field' => $bucket, 'raw' => $raw, 'timestamp' => $timestamp, 'confidence' => $config['confidence']);
			if ($this->is_sane_expiration($timestamp)) {
				return $timestamp;
			}
		}
		return null;
	}

	private function first_match($pattern, $body) {
		return preg_match($pattern, $body, $matches) ? trim($matches[1]) : '';
	}

	private function is_sane_expiration($timestamp) {
		if (empty($timestamp)) {
			return false;
		}
		$now = time();
		return $timestamp > ($now - DomainExpiryRepository::day()) && $timestamp < ($now + 30 * 365 * DomainExpiryRepository::day());
	}

	private function is_unregistered($body) {
		return preg_match('/No match|No Data Found|NOT FOUND|not found|No entries found|Domain Not Found|Domain is not registered|No Object Found/i', $body) === 1;
	}

	private function domain_details($body, $domain, $server, $registrar) {
		return array(
			'domain' => $this->first_match('/Domain Name:\s*(.+)$/im', $body) ?: $domain,
			'unicode_domain' => '',
			'registrar' => $registrar,
			'registrar_ids' => $this->registrar_ids($body),
			'status' => $this->all_matches('/Domain Status:\s*(.+)$/im', $body, true, false),
			'nameservers' => $this->all_matches('/Name Server:\s*(\S+)/im', $body, false, true),
			'dnssec' => null,
			'created_at' => $this->first_date(array(
				'/Creation Date:\s*(.+)$/im',
				'/Created Date:\s*(.+)$/im',
				'/Created On:\s*(.+)$/im',
				'/Record created on\s*(.+)$/im',
				'/\[Created on\]\s*(.+)$/im',
				'/\[登録年月日\]\s*(.+)$/um',
			), $body),
			'updated_at' => $this->first_date(array(
				'/Updated Date:\s*(.+)$/im',
				'/Last Updated:\s*(.+)$/im',
				'/Last Modified:\s*(.+)$/im',
				'/Record last updated on\s*(.+)$/im',
				'/\[Last Update\]\s*(.+)$/im',
				'/\[最終更新\]\s*(.+)$/um',
			), $body),
			'rdap_database_updated_at' => null,
			'whois_server' => $server,
		);
	}

	private function registrar_ids($body) {
		$ids = array();
		foreach (array('/Registrar IANA ID:\s*(.+)$/im', '/Registrar ID:\s*(.+)$/im') as $pattern) {
			if (preg_match($pattern, $body, $matches)) {
				$value = trim($matches[1]);
				if ($value !== '') {
					$ids[] = array('type' => strpos($pattern, 'IANA') !== false ? 'IANA Registrar ID' : 'Registrar ID', 'identifier' => $value);
				}
			}
		}
		return $ids;
	}

	private function first_date($patterns, $body) {
		foreach ($patterns as $pattern) {
			if (!preg_match($pattern, $body, $matches)) {
				continue;
			}
			$timestamp = DateParser::parse(trim($matches[1]));
			if ($this->is_sane_expiration($timestamp) || (!empty($timestamp) && $timestamp < time())) {
				return $timestamp;
			}
		}
		return null;
	}

	private function all_matches($pattern, $body, $strip_status_url = false, $lowercase = true) {
		$values = array();
		if (!preg_match_all($pattern, $body, $matches)) {
			return $values;
		}
		foreach ($matches[1] as $value) {
			$value = trim($value);
			if ($strip_status_url) {
				$value = preg_replace('/\s+https?:\/\/\S+$/i', '', $value);
			}
			$value = trim($value, ". \t\n\r\0\x0B");
			if ($lowercase) {
				$value = strtolower($value);
			}
			if ($value !== '') {
				$values[] = $value;
			}
		}
		return array_values(array_unique($values));
	}
}

class DateParser {
	public static function parse($value) {
		$value = trim((string) $value);
		if ($value === '') {
			return null;
		}
		$value = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
		$value = preg_replace('/\s+/', ' ', $value);
		$value = trim($value);

		if (preg_match('/^(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2}:\d{2})\s*\(UTC([+-]\d{1,2})\)$/i', $value, $matches)) {
			$offset = (int) $matches[3];
			$timezone = timezone_name_from_abbr('', $offset * 3600, 0);
			if ($timezone === false) {
				$timezone = sprintf('%+03d:00', $offset);
			}
			$date = new \DateTimeImmutable($matches[1] . ' ' . $matches[2], new \DateTimeZone($timezone));
			return $date->setTimezone(new \DateTimeZone('UTC'))->getTimestamp();
		}

		$value = preg_replace('/\s*\([^)]*\)\s*$/', '', $value);
		$formats = array(
			'Y-m-d\TH:i:s\Z',
			'Y-m-d\TH:i:s.u\Z',
			'Y-m-d H:i:s',
			'Y-m-d',
			'd-M-Y',
			'd/m/Y',
			'd-m-Y',
			'd.m.Y',
			'Y/m/d',
		);
		foreach ($formats as $format) {
			$date = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone('UTC'));
			if ($date instanceof \DateTimeImmutable) {
				return $date->getTimestamp();
			}
		}
		$timestamp = strtotime($value);
		return $timestamp === false ? null : $timestamp;
	}
}

class DomainExpiryChecker {
	private $repository;
	private $normalizer;
	private $psl;
	private $rdap;
	private $whois;

	public function __construct(?DomainExpiryRepository $repository = null) {
		$this->repository = $repository ?: new DomainExpiryRepository();
		$this->normalizer = new DomainNormalizer();
		$this->psl = new PublicSuffixList($this->repository->get_public_suffix_list_text(), 'publicsuffix.org');
		$this->rdap = new RDAPClient($this->repository);
		$this->whois = new WhoisClient($this->repository);
	}

	public function normalize($input) {
		$host = $this->normalizer->host_from_input($input);
		if (!$host['ok']) {
			return $host;
		}
		$registrable = $this->psl->get_registrable_domain($host['ascii_host']);
		if (!$registrable['ok']) {
			return array_merge($host, $registrable, array('ok' => false));
		}
		return array_merge($host, $registrable, array('ok' => true));
	}

	public function check($input, $timeout = 8) {
		$normalized = $this->normalize($input);
		$base = array(
			'input' => $input,
			'checked_at' => time(),
			'status' => 'unknown',
			'provider' => 'none',
			'confidence' => 'unknown',
			'selected_expiration' => null,
			'registry_expiration' => null,
			'registrar_expiration' => null,
			'errors' => array(),
			'rdap' => array(),
			'whois' => array(),
		);
		if (!$normalized['ok']) {
			$base['status'] = 'skipped';
			$base['errors']['normalizer'] = isset($normalized['reason']) ? $normalized['reason'] : 'normalization_failed';
			return array_merge($base, $normalized);
		}

		$domain = $normalized['registrable_domain'];
		$rdap = $this->rdap->lookup($domain, $timeout);
		$base['rdap'] = $rdap;
		if (!empty($rdap['ok'])) {
			return $this->merge_provider_result($base, $normalized, $rdap);
		}
		$base['errors']['rdap'] = isset($rdap['error']) ? $rdap['error'] : $rdap['status'];

		$whois = $this->whois->lookup($domain, $normalized['public_suffix'], $timeout);
		$base['whois'] = $whois;
		if (!empty($whois['ok'])) {
			return $this->merge_provider_result($base, $normalized, $whois);
		}
		$base['errors']['whois'] = isset($whois['error']) ? $whois['error'] : $whois['status'];
		$base['status'] = 'unknown';
		return array_merge($base, $normalized);
	}

	public function result_ttl($result) {
		if (!empty($result['rdap']['status']) && $result['rdap']['status'] === 'rate_limited') {
			return DomainExpiryRepository::day();
		}
		if (empty($result['selected_expiration'])) {
			return DomainExpiryRepository::day();
		}
		$remaining = (int) $result['selected_expiration'] - time();
		if ($remaining <= 90 * DomainExpiryRepository::day()) {
			return DomainExpiryRepository::day();
		}
		return DomainExpiryRepository::week();
	}

	private function merge_provider_result($base, $normalized, $provider_result) {
		$result = array_merge($base, $normalized);
		$result['status'] = 'ok';
		$result['provider'] = $provider_result['provider'];
		$result['confidence'] = isset($provider_result['confidence']) ? $provider_result['confidence'] : 'unknown';
		$result['selected_expiration'] = isset($provider_result['selected_expiration']) ? $provider_result['selected_expiration'] : null;
		$result['selected_source'] = isset($provider_result['selected_source']) ? $provider_result['selected_source'] : '';
		$result['registry_expiration'] = isset($provider_result['registry_expiration']) ? $provider_result['registry_expiration'] : null;
		$result['registrar_expiration'] = isset($provider_result['registrar_expiration']) ? $provider_result['registrar_expiration'] : null;
		$result['registrar'] = isset($provider_result['registrar']) ? $provider_result['registrar'] : '';
		$result['domain_details'] = isset($provider_result['domain_details']) && is_array($provider_result['domain_details']) ? $provider_result['domain_details'] : array();
		$result['expires_at'] = time() + $this->result_ttl($result);
		return $result;
	}
}
