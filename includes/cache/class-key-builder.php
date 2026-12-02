<?php
/**
 * Stable page-cache key generation.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTPageCacheKeyBuilder {
	public function build($generation, $scheme, $host, $path, $query = '') {
		$generation = (string) $generation;
		$scheme = strtolower((string) $scheme);
		$host = strtolower((string) $host);
		$path = (string) $path;
		$query = (string) $query;
		if (1 !== preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $generation)
			|| !in_array($scheme, array('http', 'https'), true)
			|| '' === $host
			|| '' === $path
			|| '/' !== substr($path, 0, 1)) {
			return false;
		}
		return hash('sha256', $generation . "\n" . $scheme . "\n" . $host . "\n" . $path . "\n" . $query);
	}
}
