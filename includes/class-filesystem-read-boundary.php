<?php
/**
 * Filesystem reads whose failures are represented by false.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTFilesystemReadBoundary {
	/**
	 * Read a file size without emitting a warning for a transient read failure.
	 *
	 * @param string $path File path.
	 * @return int|false
	 */
	public static function size($path) {
		return @filesize($path);
	}

	/**
	 * Read an MD5 digest without emitting a warning for a transient read failure.
	 *
	 * @param string $path File path.
	 * @return string|false
	 */
	public static function md5($path) {
		return @md5_file($path);
	}
}
