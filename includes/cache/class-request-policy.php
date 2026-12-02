<?php
/**
 * Anonymous page-cache request eligibility.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTPageCacheRequestPolicy {
	private const DEFAULT_EXCLUDED_PREFIXES = array(
		'/wp-admin',
		'/wp-login.php',
		'/wp-cron.php',
		'/wp-json',
		'/xmlrpc.php',
		'/wp-comments-post.php',
	);

	private const DEFAULT_REJECTED_COOKIE_NAMES = array(
		'woocommerce_items_in_cart',
		'woocommerce_cart_hash',
		'edd_items_in_cart',
		'wordpress_no_cache',
	);

	private const DEFAULT_REJECTED_COOKIE_PREFIXES = array(
		'wordpress_logged_in_',
		'wordpress_sec_',
		'wp-postpass_',
		'comment_author_',
		'wp_woocommerce_session_',
	);

	public function evaluate(array $server, array $cookies, array $config) {
		$method = isset($server['REQUEST_METHOD']) ? strtoupper((string) $server['REQUEST_METHOD']) : '';
		if (!in_array($method, array('GET', 'HEAD'), true)) {
			return $this->rejected('method');
		}
		if ($this->has_authorization($server)) {
			return $this->rejected('authorization');
		}
		if (!empty($server['HTTP_RANGE'])) {
			return $this->rejected('range');
		}
		if ($this->requests_revalidation($server)) {
			return $this->rejected('request-no-cache');
		}

		$host = $this->normalize_host(isset($server['HTTP_HOST']) ? $server['HTTP_HOST'] : '');
		$allowed_hosts = isset($config['allowed_hosts']) && is_array($config['allowed_hosts'])
			? array_filter(array_map(array($this, 'normalize_host'), $config['allowed_hosts']))
			: array();
		if ('' === $host || !in_array($host, $allowed_hosts, true)) {
			return $this->rejected('host');
		}

		$request_uri = isset($server['REQUEST_URI']) ? (string) $server['REQUEST_URI'] : '';
		$request = $this->split_request_uri($request_uri);
		if (false === $request) {
			return $this->rejected('uri');
		}
		list($path, $query) = $request;
		if (isset($server['QUERY_STRING']) && (string) $server['QUERY_STRING'] !== $query) {
			return $this->rejected('query-mismatch');
		}
		if ($this->path_is_unsafe($path)) {
			return $this->rejected('path');
		}
		if ($this->path_is_excluded($path, $config)) {
			return $this->rejected('excluded-path');
		}
		if (!$this->query_is_allowed($query, $config)) {
			return $this->rejected('query');
		}
		if ($this->has_rejected_cookie($cookies, $config)) {
			return $this->rejected('cookie');
		}

		return array(
			'eligible' => true,
			'reason' => '',
			'method' => $method,
			'write_allowed' => 'GET' === $method,
			'host' => $host,
			'path' => $path,
			'query' => $query,
		);
	}

	private function has_authorization(array $server) {
		return !empty($server['HTTP_AUTHORIZATION'])
			|| !empty($server['REDIRECT_HTTP_AUTHORIZATION'])
			|| !empty($server['PHP_AUTH_USER']);
	}

	private function requests_revalidation(array $server) {
		$cache_control = isset($server['HTTP_CACHE_CONTROL']) ? strtolower((string) $server['HTTP_CACHE_CONTROL']) : '';
		$pragma = isset($server['HTTP_PRAGMA']) ? strtolower((string) $server['HTTP_PRAGMA']) : '';
		return false !== strpos($cache_control, 'no-cache')
			|| false !== strpos($cache_control, 'no-store')
			|| false !== strpos($cache_control, 'max-age=0')
			|| false !== strpos($pragma, 'no-cache');
	}

	private function normalize_host($value) {
		$value = strtolower(trim((string) $value));
		if ('' === $value || preg_match('~[\x00-\x20\x7f\\\\/@?#]~', $value)) {
			return '';
		}
		if ('[' === substr($value, 0, 1)) {
			if (1 !== preg_match('/\A\[([0-9a-f:.]+)\](?::([0-9]{1,5}))?\z/i', $value, $matches)
				|| false === filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
				return '';
			}
			$port = isset($matches[2]) ? (int) $matches[2] : 0;
			return $port > 65535 ? '' : '[' . strtolower($matches[1]) . ']' . ($port ? ':' . $port : '');
		}
		if (1 !== preg_match('/\A([^:]+)(?::([0-9]{1,5}))?\z/', $value, $matches)) {
			return '';
		}
		$hostname = rtrim($matches[1], '.');
		if ('' === $hostname || (false === filter_var($hostname, FILTER_VALIDATE_IP) && 1 !== preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/', $hostname))) {
			return '';
		}
		$port = isset($matches[2]) ? (int) $matches[2] : 0;
		return $port > 65535 ? '' : $hostname . ($port ? ':' . $port : '');
	}

	private function split_request_uri($request_uri) {
		if ('' === $request_uri || '/' !== substr($request_uri, 0, 1) || false !== strpos($request_uri, '#')) {
			return false;
		}
		$separator = strpos($request_uri, '?');
		if (false === $separator) {
			return array($request_uri, '');
		}
		return array(substr($request_uri, 0, $separator), substr($request_uri, $separator + 1));
	}

	private function path_is_unsafe($path) {
		if (preg_match('~[\x00-\x20\x7f\\\\]~', $path)
			|| false !== strpos($path, '//')
			|| preg_match('/%(?:00|2f|5c)/i', $path)) {
			return true;
		}
		$decoded = rawurldecode($path);
		foreach (explode('/', $decoded) as $segment) {
			if ('.' === $segment || '..' === $segment) {
				return true;
			}
		}
		return false;
	}

	private function path_is_excluded($path, array $config) {
		$prefixes = self::DEFAULT_EXCLUDED_PREFIXES;
		if (isset($config['excluded_path_prefixes']) && is_array($config['excluded_path_prefixes'])) {
			$prefixes = array_merge($prefixes, $config['excluded_path_prefixes']);
		}
		foreach ($prefixes as $prefix) {
			$prefix = (string) $prefix;
			if ('' !== $prefix && (0 === strpos($path, $prefix))) {
				return true;
			}
		}
		if (preg_match('/\.(?:php|xml|xsl)(?:\/)?\z/i', $path)
			|| preg_match('#(?:^|/)feed(?:/)?\z#i', $path)
			|| preg_match('#(?:^|/)(?:sitemap(?:_index)?\.xml|robots\.txt)(?:/)?\z#i', $path)) {
			return true;
		}
		return false;
	}

	private function query_is_allowed($query, array $config) {
		if ('' === $query) {
			return true;
		}
		$allowed = isset($config['allowed_query_args']) && is_array($config['allowed_query_args'])
			? array_values(array_filter(array_map('strval', $config['allowed_query_args']), 'strlen'))
			: array();
		if (empty($allowed)) {
			return false;
		}
		foreach (preg_split('/[&;]/', $query) as $pair) {
			$parts = explode('=', $pair, 2);
			$name = rawurldecode(str_replace('+', ' ', $parts[0]));
			if ('' === $name || false !== strpos($name, '[') || !in_array($name, $allowed, true)) {
				return false;
			}
		}
		return true;
	}

	private function has_rejected_cookie(array $cookies, array $config) {
		$names = self::DEFAULT_REJECTED_COOKIE_NAMES;
		$prefixes = self::DEFAULT_REJECTED_COOKIE_PREFIXES;
		if (isset($config['rejected_cookie_names']) && is_array($config['rejected_cookie_names'])) {
			$names = array_merge($names, $config['rejected_cookie_names']);
		}
		if (isset($config['rejected_cookie_prefixes']) && is_array($config['rejected_cookie_prefixes'])) {
			$prefixes = array_merge($prefixes, $config['rejected_cookie_prefixes']);
		}
		foreach ($cookies as $name => $value) {
			if ('' === (string) $value) {
				continue;
			}
			$name = (string) $name;
			if (in_array($name, $names, true)) {
				return true;
			}
			foreach ($prefixes as $prefix) {
				if ('' !== (string) $prefix && 0 === strpos($name, (string) $prefix)) {
					return true;
				}
			}
		}
		return false;
	}

	private function rejected($reason) {
		return array('eligible' => false, 'reason' => (string) $reason);
	}
}
