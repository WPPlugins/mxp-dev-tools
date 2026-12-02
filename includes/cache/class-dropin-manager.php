<?php
/**
 * Owns installation and removal of the page-cache drop-in.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTPageCacheDropinManager {
	const OWNERSHIP_MARKER = 'MXP_PAGE_CACHE_DROPIN_V1';
	const WP_CACHE_MARKER = '// MXP Page Cache';

	private $content_dir;
	private $plugin_root;
	private $config_path;
	private $wp_config_path;

	public function __construct($content_dir = null, $plugin_root = null, $config_path = null, $wp_config_path = null) {
		$this->content_dir = rtrim(null === $content_dir ? WP_CONTENT_DIR : (string) $content_dir, '/\\');
		$this->plugin_root = rtrim(null === $plugin_root ? dirname(__DIR__, 2) : (string) $plugin_root, '/\\');
		$this->config_path = null === $config_path
			? $this->content_dir . '/mxp-page-cache-config.php'
			: (string) $config_path;
		$this->wp_config_path = null === $wp_config_path ? $this->locate_wp_config() : (string) $wp_config_path;
	}

	public function inspect() {
		$dropin = $this->dropin_path();
		if (!is_file($dropin)) {
			return array('state' => 'missing', 'owned' => false, 'path' => $dropin);
		}
		$prefix = $this->read_prefix($dropin, 4096);
		return array(
			'state' => false !== strpos($prefix, self::OWNERSHIP_MARKER) ? 'owned' : 'foreign',
			'owned' => false !== strpos($prefix, self::OWNERSHIP_MARKER),
			'path' => $dropin,
		);
	}

	public function inspect_config() {
		if (!is_file($this->config_path)) {
			return array('state' => 'missing', 'owned' => false, 'path' => $this->config_path);
		}
		$prefix = $this->read_prefix($this->config_path, 4096);
		return array(
			'state' => false !== strpos($prefix, self::OWNERSHIP_MARKER) ? 'owned' : 'foreign',
			'owned' => false !== strpos($prefix, self::OWNERSHIP_MARKER),
			'path' => $this->config_path,
		);
	}

	public function install(array $config) {
		$inspection = $this->inspect();
		if ('foreign' === $inspection['state']) {
			return new \WP_Error('mdt_page_cache_foreign_dropin', __('Another component owns the WordPress page-cache drop-in. MXP left it unchanged.', 'mxp-dev-tools'));
		}
		$wp_cache = $this->ensure_wp_cache_enabled();
		if (is_wp_error($wp_cache)) {
			return $wp_cache;
		}
		$config['owner'] = self::OWNERSHIP_MARKER;
		if (!$this->write_php_config($config)) {
			return new \WP_Error('mdt_page_cache_config_write_failed', __('The page-cache configuration could not be written.', 'mxp-dev-tools'));
		}
		if (!$this->write_atomic($this->dropin_path(), $this->dropin_source())) {
			return new \WP_Error('mdt_page_cache_dropin_write_failed', __('The WordPress page-cache drop-in could not be written.', 'mxp-dev-tools'));
		}
		return true;
	}

	public function remove() {
		$inspection = $this->inspect();
		if ($inspection['owned'] && !@unlink($this->dropin_path())) {
			return new \WP_Error('mdt_page_cache_dropin_remove_failed', __('The MXP page-cache drop-in could not be removed.', 'mxp-dev-tools'));
		}
		if (is_file($this->config_path)) {
			$config_prefix = $this->read_prefix($this->config_path, 4096);
			if (false !== strpos($config_prefix, self::OWNERSHIP_MARKER)) {
				@unlink($this->config_path);
			}
		}
		if (!is_file($this->dropin_path())) {
			$this->remove_owned_wp_cache_line();
		}
		return true;
	}

	public function config_path() {
		return $this->config_path;
	}

	public function dropin_path() {
		return $this->content_dir . '/advanced-cache.php';
	}

	private function ensure_wp_cache_enabled() {
		if (defined('WP_CACHE') && WP_CACHE) {
			return true;
		}
		if ('' === $this->wp_config_path || !is_readable($this->wp_config_path) || !is_writable($this->wp_config_path)) {
			return new \WP_Error('mdt_page_cache_wp_config_unwritable', __('wp-config.php is not writable. Define WP_CACHE as true manually.', 'mxp-dev-tools'));
		}
		$content = file_get_contents($this->wp_config_path);
		if (!is_string($content)) {
			return new \WP_Error('mdt_page_cache_wp_config_unreadable', __('wp-config.php could not be read.', 'mxp-dev-tools'));
		}
		if (preg_match('/^[\t ]*define\s*\(\s*[\'\"]WP_CACHE[\'\"]\s*,\s*(true|false)\s*\)\s*;/mi', $content, $matches)) {
			return 'true' === strtolower($matches[1])
				? true
				: new \WP_Error('mdt_page_cache_wp_cache_false', __('WP_CACHE is explicitly disabled and was left unchanged.', 'mxp-dev-tools'));
		}
		$opening = strpos($content, '<?php');
		if (false === $opening) {
			return new \WP_Error('mdt_page_cache_wp_config_format', __('wp-config.php has an unsupported format.', 'mxp-dev-tools'));
		}
		$newline = false !== strpos($content, "\r\n") ? "\r\n" : "\n";
		$insert_at = $opening + 5;
		$line = $newline . "define('WP_CACHE', true); " . self::WP_CACHE_MARKER . $newline;
		$content = substr($content, 0, $insert_at) . $line . substr($content, $insert_at);
		if (!$this->write_atomic($this->wp_config_path, $content)) {
			return new \WP_Error('mdt_page_cache_wp_config_write_failed', __('WP_CACHE could not be enabled in wp-config.php.', 'mxp-dev-tools'));
		}
		return true;
	}

	private function remove_owned_wp_cache_line() {
		if ('' === $this->wp_config_path || !is_readable($this->wp_config_path) || !is_writable($this->wp_config_path)) {
			return false;
		}
		$content = file_get_contents($this->wp_config_path);
		if (!is_string($content) || false === strpos($content, self::WP_CACHE_MARKER)) {
			return true;
		}
		$updated = preg_replace('/^[\t ]*define\s*\(\s*[\'\"]WP_CACHE[\'\"]\s*,\s*true\s*\)\s*;[\t ]*\/\/ MXP Page Cache\R?/mi', '', $content, 1);
		return is_string($updated) && $updated !== $content && $this->write_atomic($this->wp_config_path, $updated);
	}

	private function write_php_config(array $config) {
		$source = "<?php\n";
		$source .= '// ' . self::OWNERSHIP_MARKER . "\n";
		$source .= "defined('ABSPATH') || exit;\n\n";
		$source .= 'return ' . var_export($config, true) . ";\n";
		return $this->write_atomic($this->config_path, $source);
	}

	private function dropin_source() {
		$bootstrap = $this->plugin_root . '/includes/cache/dropin.php';
		$source = "<?php\n";
		$source .= '// ' . self::OWNERSHIP_MARKER . "\n";
		$source .= "defined('ABSPATH') || exit;\n\n";
		$source .= '$mdt_page_cache_config_path = ' . var_export($this->config_path, true) . ";\n";
		$source .= '$mdt_page_cache_bootstrap_path = ' . var_export($bootstrap, true) . ";\n";
		$source .= "if (is_readable(\$mdt_page_cache_bootstrap_path)) {\n";
		$source .= "\trequire \$mdt_page_cache_bootstrap_path;\n";
		$source .= "}\n";
		return $source;
	}

	private function write_atomic($path, $content) {
		$directory = dirname($path);
		if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
			return false;
		}
		$temporary = tempnam($directory, 'mxp-cache-');
		if (false === $temporary) {
			return false;
		}
		$written = file_put_contents($temporary, $content, LOCK_EX);
		if (false === $written || $written !== strlen($content)) {
			@unlink($temporary);
			return false;
		}
		$mode = is_file($path) ? (fileperms($path) & 0777) : 0644;
		@chmod($temporary, $mode);
		if (!@rename($temporary, $path)) {
			@unlink($temporary);
			return false;
		}
		return true;
	}

	private function read_prefix($path, $length) {
		$handle = @fopen($path, 'rb');
		if (false === $handle) {
			return '';
		}
		$content = fread($handle, (int) $length);
		fclose($handle);
		return is_string($content) ? $content : '';
	}

	private function locate_wp_config() {
		$candidates = array(ABSPATH . 'wp-config.php', dirname(rtrim(ABSPATH, '/\\')) . '/wp-config.php');
		foreach ($candidates as $candidate) {
			if (is_file($candidate)) {
				return $candidate;
			}
		}
		return '';
	}
}
