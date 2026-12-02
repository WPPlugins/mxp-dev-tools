<?php
/**
 * Local, atomically updated IP country and ASN databases.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

require_once __DIR__ . '/dependencies/class-ip-database-reader.php';

final class MDTIPDatabase {
	const STATE_OPTION = 'mxp_security_ip_database_state';
	const LOCK_OPTION = 'mxp_security_ip_database_lock';
	const LOCK_CLEANUP_OPTION = 'mxp_security_ip_database_lock_cleanup';
	const INITIAL_UPDATE_HOOK = 'mxp_security_ip_database_initial_update';
	const SOURCE = 'sapics/ip-location-db';
	const FORMAT_VERSION = 1;
	const MARKER_FILE = '.mdt-ip-database';
	const MARKER_CONTENT = 'MXP Dev Tools IP database storage';
	const LOCK_TTL = 30 * MINUTE_IN_SECONDS;
	const MIN_DATABASE_BYTES = 1024;
	const DEFAULT_MAX_DATABASE_BYTES = 32 * 1024 * 1024;

	public static function schedule_initial_update() {
		if (!self::local_mode_enabled() || self::has_readable_generation()) {
			wp_clear_scheduled_hook(self::INITIAL_UPDATE_HOOK);
			return;
		}
		if (!wp_next_scheduled(self::INITIAL_UPDATE_HOOK)) {
			$spread = abs(crc32((string) home_url('/'))) % (10 * MINUTE_IN_SECONDS);
			$run_at = time() + 5 * MINUTE_IN_SECONDS + $spread;
			$state = self::state();
			if (!empty($state['failure_count']) && !empty($state['last_attempt_at'])) {
				$retry_delay = min(DAY_IN_SECONDS, 6 * HOUR_IN_SECONDS * min(4, max(1, (int) $state['failure_count'])));
				$run_at = max($run_at, (int) $state['last_attempt_at'] + $retry_delay);
			}
			wp_schedule_single_event($run_at, self::INITIAL_UPDATE_HOOK);
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook(self::INITIAL_UPDATE_HOOK);
	}

	public static function maybe_update($force = false) {
		if (!self::local_mode_enabled()) {
			return array('status' => 'disabled');
		}
		$state = self::state();
		if (!$force && !self::update_due($state)) {
			return array('status' => 'fresh', 'state' => $state);
		}
		$token = self::acquire_lock();
		if ($token === '') {
			return array('status' => 'locked');
		}
		try {
			$state = self::state();
			if (!$force && !self::update_due($state)) {
				return array('status' => 'fresh', 'state' => $state);
			}
			return self::install_generation($state);
		} catch (\Throwable $error) {
			self::record_failure($state, $error->getMessage());
			return array('status' => 'failed', 'error' => self::clean($error->getMessage(), 300));
		} finally {
			self::release_lock($token);
		}
	}

	public static function lookup($ip) {
		$ip = trim((string) $ip);
		if (!filter_var($ip, FILTER_VALIDATE_IP)) {
			return array();
		}
		foreach (self::generation_names() as $generation) {
			$result = self::lookup_generation($generation, $ip);
			if (!empty($result)) {
				return $result;
			}
		}
		return array();
	}

	public static function state() {
		$state = is_multisite()
			? get_site_option(self::STATE_OPTION, array())
			: get_option(self::STATE_OPTION, array());
		return is_array($state) ? $state : array();
	}

	public static function storage_directory() {
		$switched = false;
		if (is_multisite() && function_exists('get_main_site_id') && function_exists('get_current_blog_id')) {
			$main_site_id = (int) get_main_site_id();
			if ($main_site_id > 0 && $main_site_id !== (int) get_current_blog_id()) {
				switch_to_blog($main_site_id);
				$switched = true;
			}
		}
		try {
			$uploads = wp_upload_dir(null, false);
		} finally {
			if ($switched) {
				restore_current_blog();
			}
		}
		$base = !empty($uploads['basedir']) ? (string) $uploads['basedir'] : WP_CONTENT_DIR . '/uploads';
		$directory = apply_filters('mxp_security_ip_database_directory', trailingslashit($base) . 'mxp-dev-tools/ip-intelligence');
		return rtrim(wp_normalize_path((string) $directory), '/');
	}

	public static function uninstall() {
		self::unschedule();
		self::delete_option(self::STATE_OPTION);
		self::delete_option(self::LOCK_OPTION);
		self::delete_option(self::LOCK_CLEANUP_OPTION);
		$root = self::storage_directory();
		$marker = $root . '/' . self::MARKER_FILE;
		if (is_readable($marker) && hash_equals(self::MARKER_CONTENT, trim((string) file_get_contents($marker)))) {
			self::remove_tree($root);
		}
	}

	private static function install_generation($previous_state) {
		$root = self::storage_directory();
		if (!self::ensure_directory($root) || !self::ensure_storage_marker($root) || !self::ensure_directory($root . '/generations')) {
			throw new \RuntimeException('IP database directory is not writable.');
		}
		self::cleanup_staging($root);
		$previous_generation = self::last_known_good_generation($previous_state);
		$token = str_replace('-', '', wp_generate_uuid4());
		$staging = $root . '/.staging-' . substr($token, 0, 16);
		if (!self::ensure_directory($staging)) {
			throw new \RuntimeException('Unable to create IP database staging directory.');
		}
		try {
			$assets = self::assets();
			$installed = array();
			foreach (array('country', 'asn') as $key) {
				if (empty($assets[$key]) || !is_array($assets[$key])) {
					throw new \RuntimeException('Required IP database asset is missing: ' . $key);
				}
				$installed[$key] = self::download_asset($key, $assets[$key], $staging);
			}
			$build_epoch = max((int) $installed['country']['build_epoch'], (int) $installed['asn']['build_epoch']);
			$generation = gmdate('YmdHis', max(1, $build_epoch)) . '-' . substr($token, 0, 8);
			$manifest = array(
				'format_version' => self::FORMAT_VERSION,
				'generation' => $generation,
				'source' => self::SOURCE,
				'activated_at' => time(),
				'build_epoch' => $build_epoch,
				'assets' => $installed,
			);
			$manifest_json = wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
			if (!is_string($manifest_json) || false === file_put_contents($staging . '/manifest.json', $manifest_json . "\n", LOCK_EX)) {
				throw new \RuntimeException('Unable to write IP database manifest.');
			}
			$destination = $root . '/generations/' . $generation;
			if (file_exists($destination) || !@rename($staging, $destination)) {
				throw new \RuntimeException('Unable to activate IP database generation.');
			}
			$new_state = array(
				'format_version' => self::FORMAT_VERSION,
				'active_generation' => $generation,
				'previous_generation' => $previous_generation,
				'updated_at' => time(),
				'last_attempt_at' => time(),
				'failure_count' => 0,
				'last_error' => '',
				'source' => self::SOURCE,
				'build_epoch' => $build_epoch,
			);
			if (!self::update_option(self::STATE_OPTION, $new_state)) {
				self::remove_tree($destination);
				throw new \RuntimeException('Unable to save IP database state.');
			}
			self::cleanup_generations($root, array_filter(array($generation, $previous_generation)));
			return array('status' => 'updated', 'state' => $new_state);
		} catch (\Throwable $error) {
			self::remove_tree($staging);
			throw $error;
		}
	}

	private static function download_asset($key, $asset, $staging) {
		$url = isset($asset['url']) ? esc_url_raw((string) $asset['url']) : '';
		$checksum_url = isset($asset['checksum_url']) ? esc_url_raw((string) $asset['checksum_url']) : '';
		$filename = isset($asset['filename']) ? sanitize_file_name((string) $asset['filename']) : '';
		$max_bytes = isset($asset['max_bytes']) ? (int) $asset['max_bytes'] : self::DEFAULT_MAX_DATABASE_BYTES;
		$max_bytes = min(64 * 1024 * 1024, max(1024 * 1024, $max_bytes));
		if (!self::valid_https_url($url) || !self::valid_https_url($checksum_url) || !preg_match('/\A[a-z0-9-]+\.mmdb\z/', $filename)) {
			throw new \RuntimeException('Invalid IP database asset configuration: ' . $key);
		}
		$checksum_path = $staging . '/' . $filename . '.sha256';
		$database_path = $staging . '/' . $filename;
		self::download_file($checksum_url, $checksum_path, 4096);
		$checksum = trim((string) file_get_contents($checksum_path));
		if (!preg_match('/\A([a-f0-9]{64})(?:\s+\*?[^\r\n]+)?\z/i', $checksum, $matches)) {
			throw new \RuntimeException('Invalid IP database checksum response: ' . $key);
		}
		$expected_hash = strtolower($matches[1]);
		self::download_file($url, $database_path, $max_bytes);
		$size = @filesize($database_path);
		if (!is_int($size) || $size < self::MIN_DATABASE_BYTES || $size > $max_bytes) {
			throw new \RuntimeException('Invalid IP database file size: ' . $key);
		}
		$actual_hash = hash_file('sha256', $database_path);
		if (!is_string($actual_hash) || !hash_equals($expected_hash, strtolower($actual_hash))) {
			throw new \RuntimeException('IP database checksum mismatch: ' . $key);
		}
		$metadata = self::validate_database($database_path, $key);
		@unlink($checksum_path);
		return array(
			'filename' => $filename,
			'sha256' => $actual_hash,
			'bytes' => $size,
			'build_epoch' => (int) $metadata['build_epoch'],
			'database_type' => (string) $metadata['database_type'],
		);
	}

	private static function download_file($url, $path, $max_bytes) {
		$timeout = defined('MDT_SECURITY_IP_DATABASE_TIMEOUT') ? (float) MDT_SECURITY_IP_DATABASE_TIMEOUT : 30.0;
		$timeout = min(60.0, max(5.0, $timeout));
		$http_get = function_exists('wp_safe_remote_get') ? 'wp_safe_remote_get' : 'wp_remote_get';
		$response = $http_get($url, array(
			'timeout' => $timeout,
			'redirection' => 3,
			'reject_unsafe_urls' => true,
			'stream' => true,
			'filename' => $path,
			'limit_response_size' => $max_bytes + 1,
			'headers' => array('Accept' => 'application/octet-stream, text/plain;q=0.9'),
		));
		if (is_wp_error($response)) {
			@unlink($path);
			throw new \RuntimeException('IP database download failed: ' . $response->get_error_code());
		}
		if (200 !== (int) wp_remote_retrieve_response_code($response)) {
			@unlink($path);
			throw new \RuntimeException('IP database download returned HTTP ' . (int) wp_remote_retrieve_response_code($response) . '.');
		}
		$size = @filesize($path);
		if (!is_int($size) || $size <= 0 || $size > $max_bytes) {
			@unlink($path);
			throw new \RuntimeException('IP database download exceeded its size limit.');
		}
	}

	private static function validate_database($path, $key) {
		self::load_reader();
		$reader = null;
		try {
			$reader = MDTIPDatabaseReaderFactory::open($path);
			$metadata = $reader->metadata();
			$database_type = isset($metadata->databaseType) ? (string) $metadata->databaseType : '';
			$expected_type = $key === 'country' ? 'Country' : 'ASN';
			if (stripos($database_type, $expected_type) === false || (int) $metadata->ipVersion !== 6 || (int) $metadata->nodeCount <= 0 || (int) $metadata->buildEpoch <= 0) {
				throw new \RuntimeException('Unexpected IP database metadata: ' . $key);
			}
			return array('database_type' => $database_type, 'build_epoch' => (int) $metadata->buildEpoch);
		} catch (\Throwable $error) {
			throw new \RuntimeException('Invalid IP database: ' . $key . ' (' . self::clean($error->getMessage(), 160) . ')');
		} finally {
			if (is_object($reader)) {
				$reader->close();
			}
		}
	}

	private static function lookup_generation($generation, $ip) {
		if (!self::valid_generation_name($generation)) {
			return array();
		}
		$directory = self::storage_directory() . '/generations/' . $generation;
		$manifest_path = $directory . '/manifest.json';
		if (!is_readable($manifest_path)) {
			return array();
		}
		$manifest = json_decode((string) file_get_contents($manifest_path), true);
		if (!is_array($manifest) || (int) ($manifest['format_version'] ?? 0) !== self::FORMAT_VERSION || ($manifest['generation'] ?? '') !== $generation) {
			return array();
		}
		$country_path = self::manifest_asset_path($directory, $manifest, 'country');
		$asn_path = self::manifest_asset_path($directory, $manifest, 'asn');
		if ($country_path === '' || $asn_path === '') {
			return array();
		}
		$country_reader = null;
		$asn_reader = null;
		try {
			self::load_reader();
			$country_reader = MDTIPDatabaseReaderFactory::open($country_path);
			$asn_reader = MDTIPDatabaseReaderFactory::open($asn_path);
			$country = $country_reader->get($ip);
			$asn = $asn_reader->get($ip);
		} catch (\Throwable $error) {
			return array();
		} finally {
			if (is_object($country_reader)) {
				$country_reader->close();
			}
			if (is_object($asn_reader)) {
				$asn_reader->close();
			}
		}
		$result = array();
		$country_code = '';
		if (is_array($country)) {
			$country_code = isset($country['country']['iso_code'])
				? self::clean($country['country']['iso_code'], 2)
				: self::clean($country['country_code'] ?? '', 2);
		}
		$country_code = strtoupper($country_code);
		if (preg_match('/\A[A-Z]{2}\z/', $country_code)) {
			$result['ip_intel_country'] = $country_code;
		}
		if (is_array($asn)) {
			$number = isset($asn['autonomous_system_number']) ? (int) $asn['autonomous_system_number'] : 0;
			$organization = self::clean($asn['autonomous_system_organization'] ?? '', 200);
			if ($number > 0) {
				$result['ip_intel_asn'] = 'AS' . $number;
			}
			if ($organization !== '') {
				$result['ip_intel_organization'] = $organization;
			}
		}
		if (empty($result)) {
			return array();
		}
		return array_merge(array(
			'ip_intel_status' => 'available',
			'ip_intel_source' => 'local',
			'ip_intel_provider' => self::SOURCE . __(' (local database)', 'mxp-dev-tools'),
			'ip_intel_checked_at' => time(),
			'ip_intel_database_version' => gmdate('Y-m-d', max(1, (int) ($manifest['build_epoch'] ?? 0))),
		), $result);
	}

	private static function manifest_asset_path($directory, $manifest, $key) {
		if (empty($manifest['assets'][$key]['filename'])) {
			return '';
		}
		$filename = sanitize_file_name((string) $manifest['assets'][$key]['filename']);
		if (!preg_match('/\A[a-z0-9-]+\.mmdb\z/', $filename)) {
			return '';
		}
		$path = $directory . '/' . $filename;
		return is_readable($path) ? $path : '';
	}

	private static function generation_names() {
		$state = self::state();
		$generations = array();
		foreach (array('active_generation', 'previous_generation') as $key) {
			if (!empty($state[$key]) && self::valid_generation_name($state[$key])) {
				$generations[] = (string) $state[$key];
			}
		}
		return array_values(array_unique($generations));
	}

	private static function has_readable_generation() {
		foreach (self::generation_names() as $generation) {
			if (self::generation_is_usable($generation, false)) {
				return true;
			}
		}
		return false;
	}

	private static function last_known_good_generation($state) {
		if (!is_array($state)) {
			return '';
		}
		foreach (array('active_generation', 'previous_generation') as $key) {
			$generation = isset($state[$key]) ? (string) $state[$key] : '';
			if (self::generation_is_usable($generation, true)) {
				return $generation;
			}
		}
		return '';
	}

	private static function generation_is_usable($generation, $verify_hashes) {
		if (!self::valid_generation_name($generation)) {
			return false;
		}
		$directory = self::storage_directory() . '/generations/' . $generation;
		$manifest_path = $directory . '/manifest.json';
		if (!is_readable($manifest_path)) {
			return false;
		}
		$manifest = json_decode((string) file_get_contents($manifest_path), true);
		if (!is_array($manifest)
			|| (int) ($manifest['format_version'] ?? 0) !== self::FORMAT_VERSION
			|| ($manifest['generation'] ?? '') !== $generation) {
			return false;
		}
		foreach (array('country', 'asn') as $key) {
			$path = self::manifest_asset_path($directory, $manifest, $key);
			if ($path === '') {
				return false;
			}
			if ($verify_hashes) {
				$expected = strtolower((string) ($manifest['assets'][$key]['sha256'] ?? ''));
				$actual = @hash_file('sha256', $path);
				if (!preg_match('/\A[a-f0-9]{64}\z/', $expected)
					|| !is_string($actual)
					|| !hash_equals($expected, strtolower($actual))) {
					return false;
				}
			}
		}
		return true;
	}

	private static function update_due($state) {
		$active_generation = is_array($state) && isset($state['active_generation'])
			? (string) $state['active_generation']
			: '';
		if (!self::generation_is_usable($active_generation, false)) {
			return true;
		}
		$interval = defined('MDT_SECURITY_IP_DATABASE_UPDATE_INTERVAL') ? (int) MDT_SECURITY_IP_DATABASE_UPDATE_INTERVAL : 7 * DAY_IN_SECONDS;
		$interval = min(30 * DAY_IN_SECONDS, max(DAY_IN_SECONDS, $interval));
		return empty($state['updated_at']) || (int) $state['updated_at'] < time() - $interval;
	}

	private static function assets() {
		$base = 'https://github.com/sapics/ip-location-db/releases/download/';
		$assets = array(
			'country' => array(
				'filename' => 'server-country.mmdb',
				'url' => $base . 'latest/server-country.mmdb',
				'checksum_url' => $base . 'checksum/server-country.mmdb.sha256',
				'max_bytes' => self::DEFAULT_MAX_DATABASE_BYTES,
			),
			'asn' => array(
				'filename' => 'origin-asn.mmdb',
				'url' => $base . 'latest/origin-asn.mmdb',
				'checksum_url' => $base . 'checksum/origin-asn.mmdb.sha256',
				'max_bytes' => self::DEFAULT_MAX_DATABASE_BYTES,
			),
		);
		$filtered = apply_filters('mxp_security_ip_database_assets', $assets);
		return is_array($filtered) ? $filtered : $assets;
	}

	private static function local_mode_enabled() {
		if (!defined('MDT_SECURITY_IP_INTELLIGENCE') || !MDT_SECURITY_IP_INTELLIGENCE) {
			return false;
		}
		$mode = defined('MDT_SECURITY_IP_INTELLIGENCE_MODE') ? (string) MDT_SECURITY_IP_INTELLIGENCE_MODE : 'local_with_remote_enrichment';
		$mode = strtolower(trim((string) apply_filters('mxp_security_ip_intelligence_mode', $mode)));
		if (!in_array($mode, array('local_with_remote_enrichment', 'local_with_remote_fallback', 'local_only', 'remote_only', 'disabled'), true)) {
			$mode = 'local_with_remote_enrichment';
		}
		return in_array($mode, array('local_with_remote_enrichment', 'local_with_remote_fallback', 'local_only'), true);
	}

	private static function load_reader() {
		if (class_exists('\\MaxMind\\Db\\Reader')) {
			return;
		}
		$autoload = dirname(__DIR__) . '/vendor/autoload.php';
		if (!is_readable($autoload)) {
			throw new \RuntimeException('Bundled MMDB reader is unavailable.');
		}
		require_once $autoload;
		if (!class_exists('\\MaxMind\\Db\\Reader')) {
			throw new \RuntimeException('Bundled MMDB reader did not load.');
		}
	}

	private static function acquire_lock() {
		$token = str_replace('-', '', wp_generate_uuid4());
		$claim = array('token' => $token, 'expires' => time() + self::LOCK_TTL);
		if (self::add_option(self::LOCK_OPTION, $claim)) {
			return $token;
		}
		$existing = self::get_option(self::LOCK_OPTION, array());
		if (!is_array($existing) || empty($existing['expires']) || (int) $existing['expires'] >= time()) {
			return '';
		}
		$cleanup_claim = array('token' => $token, 'expires' => time() + MINUTE_IN_SECONDS);
		if (!self::add_option(self::LOCK_CLEANUP_OPTION, $cleanup_claim)) {
			$cleanup_lock = self::get_option(self::LOCK_CLEANUP_OPTION, array());
			if (!is_array($cleanup_lock) || empty($cleanup_lock['expires']) || (int) $cleanup_lock['expires'] >= time()) {
				return '';
			}
			self::delete_option(self::LOCK_CLEANUP_OPTION);
			if (!self::add_option(self::LOCK_CLEANUP_OPTION, $cleanup_claim)) {
				return '';
			}
		}
		$existing = self::get_option(self::LOCK_OPTION, array());
		if (is_array($existing) && !empty($existing['expires']) && (int) $existing['expires'] < time()) {
			self::delete_option(self::LOCK_OPTION);
		}
		$acquired = self::add_option(self::LOCK_OPTION, $claim);
		self::delete_option(self::LOCK_CLEANUP_OPTION);
		return $acquired ? $token : '';
	}

	private static function release_lock($token) {
		$existing = self::get_option(self::LOCK_OPTION, array());
		if (is_array($existing) && !empty($existing['token']) && hash_equals((string) $existing['token'], (string) $token)) {
			self::delete_option(self::LOCK_OPTION);
		}
	}

	private static function record_failure($state, $message) {
		$state = is_array($state) ? $state : array();
		$state['format_version'] = self::FORMAT_VERSION;
		$state['last_attempt_at'] = time();
		$state['failure_count'] = isset($state['failure_count']) ? (int) $state['failure_count'] + 1 : 1;
		$state['last_error'] = self::clean($message, 300);
		self::update_option(self::STATE_OPTION, $state);
	}

	private static function cleanup_generations($root, $keep) {
		$keep = array_values(array_filter(array_map('strval', $keep), array(__CLASS__, 'valid_generation_name')));
		$directory = $root . '/generations';
		$entries = @scandir($directory);
		if (!is_array($entries)) {
			return;
		}
		foreach ($entries as $entry) {
			if (!self::valid_generation_name($entry) || in_array($entry, $keep, true)) {
				continue;
			}
			self::remove_tree($directory . '/' . $entry);
		}
	}

	private static function cleanup_staging($root) {
		$entries = @scandir($root);
		if (!is_array($entries)) {
			return;
		}
		foreach ($entries as $entry) {
			if (strpos($entry, '.staging-') === 0 && preg_match('/\A\.staging-[a-f0-9]{16}\z/', $entry)) {
				self::remove_tree($root . '/' . $entry);
			}
		}
	}

	private static function remove_tree($path) {
		$path = rtrim((string) $path, '/');
		if ($path === '' || !file_exists($path)) {
			return;
		}
		if (is_link($path) || is_file($path)) {
			@unlink($path);
			return;
		}
		$entries = @scandir($path);
		if (is_array($entries)) {
			foreach ($entries as $entry) {
				if ($entry !== '.' && $entry !== '..') {
					self::remove_tree($path . '/' . $entry);
				}
			}
		}
		@rmdir($path);
	}

	private static function ensure_directory($path) {
		return is_dir($path) ? is_writable($path) : wp_mkdir_p($path);
	}

	private static function ensure_storage_marker($root) {
		$marker = rtrim((string) $root, '/') . '/' . self::MARKER_FILE;
		if (file_exists($marker)) {
			return is_readable($marker)
				&& hash_equals(self::MARKER_CONTENT, trim((string) file_get_contents($marker)));
		}
		return false !== file_put_contents($marker, self::MARKER_CONTENT . "\n", LOCK_EX);
	}

	private static function valid_generation_name($generation) {
		return is_scalar($generation) && (bool) preg_match('/\A[0-9]{14}-[a-f0-9]{8}\z/', (string) $generation);
	}

	private static function valid_https_url($url) {
		return $url !== ''
			&& strtolower((string) wp_parse_url($url, PHP_URL_SCHEME)) === 'https'
			&& (function_exists('wp_http_validate_url') ? (bool) wp_http_validate_url($url) : (bool) filter_var($url, FILTER_VALIDATE_URL));
	}

	private static function clean($value, $length) {
		if (!is_scalar($value)) {
			return '';
		}
		$value = sanitize_text_field((string) $value);
		return function_exists('mb_substr') ? mb_substr($value, 0, (int) $length) : substr($value, 0, (int) $length);
	}

	private static function get_option($key, $default) {
		return is_multisite() ? get_site_option($key, $default) : get_option($key, $default);
	}

	private static function add_option($key, $value) {
		return is_multisite() ? add_site_option($key, $value) : add_option($key, $value, '', false);
	}

	private static function update_option($key, $value) {
		return is_multisite() ? update_site_option($key, $value) : update_option($key, $value, false);
	}

	private static function delete_option($key) {
		return is_multisite() ? delete_site_option($key) : delete_option($key);
	}
}
