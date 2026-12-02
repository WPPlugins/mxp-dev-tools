<?php
/**
 * Incremental WordPress Core checksum verification.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTCoreIntegrityMonitor {
	const DAILY_HOOK = 'mxp_security_core_checksum_cron';
	const CONTINUE_HOOK = 'mxp_security_core_checksum_continue';
	const STATE_OPTION = 'mxp_security_core_checksum_state';
	const LAST_RESULT_OPTION = 'mxp_security_core_checksum_last_result';
	const FAILURE_OPTION = 'mxp_security_core_checksum_api_failures';
	const LOCK_KEY = 'mxp_security_core_checksum_lock';
	const FILES_PER_BATCH = 200;
	const BYTES_PER_BATCH = 8388608;
	const STATE_VERSION = 2;

	private $monitor;

	public function __construct($monitor) {
		$this->monitor = $monitor;
	}

	public function register_hooks() {
		add_action(self::DAILY_HOOK, array($this, 'run'));
		add_action(self::CONTINUE_HOOK, array($this, 'run'));
		add_action('upgrader_process_complete', array($this, 'after_upgrade'), 20, 2);
		add_action('_core_updated_successfully', array($this, 'after_core_update'), 20, 1);
	}

	public static function schedule() {
		if (!MDT_SECURITY_CORE_CHECKSUM || (is_multisite() && !is_main_site())) {
			wp_clear_scheduled_hook(self::DAILY_HOOK);
			wp_clear_scheduled_hook(self::CONTINUE_HOOK);
			return;
		}
		if (!wp_next_scheduled(self::DAILY_HOOK)) {
			$spread = abs(crc32((string) network_home_url('/'))) % (6 * HOUR_IN_SECONDS);
			wp_schedule_event(time() + HOUR_IN_SECONDS + $spread, 'daily', self::DAILY_HOOK);
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook(self::DAILY_HOOK);
		wp_clear_scheduled_hook(self::CONTINUE_HOOK);
	}

	public function after_upgrade($upgrader, $options) {
		if (is_array($options) && isset($options['type']) && $options['type'] === 'core') {
			$this->queue_after_update();
		}
	}

	public function after_core_update($version) {
		$this->queue_after_update();
	}

	public function run() {
		if (!MDT_SECURITY_CORE_CHECKSUM || (is_multisite() && !is_main_site())) {
			return;
		}
		if (!$this->acquire_lock()) {
			return;
		}
		try {
			$state = $this->get_state();
			global $wp_version;
			if (!is_array($state) || empty($state['version']) || $state['version'] !== $wp_version || empty($state['checksums']) || empty($state['state_version']) || (int) $state['state_version'] !== self::STATE_VERSION) {
				$state = $this->new_state($wp_version);
				if (empty($state)) {
					return;
				}
			}
			$this->process_batch($state);
		} finally {
			$this->release_lock();
		}
	}

	private function new_state($version) {
		if (!function_exists('get_core_checksums')) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		global $wp_local_package;
		$locale = !empty($wp_local_package) ? (string) $wp_local_package : 'en_US';
		$checksums = get_core_checksums($version, $locale);
		if (!is_array($checksums) || empty($checksums)) {
			$this->record_api_failure($version);
			return array();
		}
		delete_site_option(self::FAILURE_OPTION);
		$clean = array();
		foreach ($checksums as $file => $checksum) {
			$file = ltrim(str_replace('\\', '/', (string) $file), '/');
			if ($file === '' || strpos($file, '../') !== false || strpos($file, 'wp-content/') === 0) {
				continue;
			}
			if (is_string($checksum) && preg_match('/\A[a-f0-9]{32}\z/i', $checksum)) {
				$clean[$file] = strtolower($checksum);
			}
		}
		ksort($clean, SORT_STRING);
		$state = array(
			'state_version' => self::STATE_VERSION,
			'version' => (string) $version,
			'checksums' => $clean,
			'files' => array_keys($clean),
			'offset' => 0,
			'findings' => array(),
			'started_at' => time(),
		);
		$this->set_state($state);
		return $state;
	}

	private function process_batch($state) {
		$files = isset($state['files']) && is_array($state['files']) ? $state['files'] : array();
		$checksums = isset($state['checksums']) && is_array($state['checksums']) ? $state['checksums'] : array();
		$offset = isset($state['offset']) ? max(0, (int) $state['offset']) : 0;
		$findings = isset($state['findings']) && is_array($state['findings']) ? $state['findings'] : array();
		$expected_missing = $this->expected_missing_files();
		$count = 0;
		$bytes = 0;
		$total = count($files);
		while ($offset < $total && $count < self::FILES_PER_BATCH && $bytes < self::BYTES_PER_BATCH) {
			$relative = $files[$offset];
			$path = ABSPATH . str_replace('/', DIRECTORY_SEPARATOR, $relative);
			if (!is_file($path)) {
				if (!isset($expected_missing[$relative])) {
					$findings['missing:' . $relative] = array('type' => 'missing', 'file' => $relative);
				}
			} else {
				$size = MDTFilesystemReadBoundary::size($path);
				$bytes += false === $size ? 0 : (int) $size;
				$actual = MDTFilesystemReadBoundary::md5($path);
				if (!is_string($actual) || !hash_equals($checksums[$relative], strtolower($actual))) {
					$findings['modified:' . $relative] = array('type' => 'modified', 'file' => $relative);
				}
			}
			$offset++;
			$count++;
		}
		$state['offset'] = $offset;
		$state['findings'] = $findings;
		if ($offset < $total) {
			$this->set_state($state);
			$this->schedule_continuation(60);
			return;
		}
		$extra_scan_complete = $this->scan_unexpected_php($checksums, $findings);
		$this->complete($state['version'], $findings, $extra_scan_complete);
	}

	private function scan_unexpected_php($checksums, &$findings) {
		$deadline = microtime(true) + 2.0;
		$seen = 0;
		foreach (array('wp-admin', 'wp-includes') as $directory) {
			$root = ABSPATH . $directory;
			if (!is_dir($root)) {
				continue;
			}
			try {
				$iterator = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
					\RecursiveIteratorIterator::LEAVES_ONLY
				);
				foreach ($iterator as $file) {
					if (++$seen > 10000 || microtime(true) > $deadline) {
						return false;
					}
					if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
						continue;
					}
					$relative = ltrim(str_replace(array(ABSPATH, DIRECTORY_SEPARATOR), array('', '/'), $file->getPathname()), '/');
					if (!isset($checksums[$relative])) {
						$findings['unexpected:' . $relative] = array('type' => 'unexpected_php', 'file' => $relative);
					}
				}
			} catch (\UnexpectedValueException $exception) {
				return false;
			}
		}
		return true;
	}

	private function complete($version, $findings, $extra_scan_complete) {
		// An incomplete extra-file walk cannot prove recovery from a previous
		// unexpected-PHP incident. Preserve the last conclusive result.
		if (!$extra_scan_complete && empty($findings)) {
			$this->delete_state();
			return;
		}
		ksort($findings, SORT_STRING);
		$fingerprint = hash('sha256', wp_json_encode(array_values($findings)));
		$previous = get_site_option(self::LAST_RESULT_OPTION, array());
		$previous_fingerprint = is_array($previous) && isset($previous['fingerprint']) ? (string) $previous['fingerprint'] : '';
		$previous_has_findings = is_array($previous) && !empty($previous['has_findings']);
		$has_findings = !empty($findings);
		update_site_option(self::LAST_RESULT_OPTION, array(
			'version' => (string) $version,
			'fingerprint' => $fingerprint,
			'has_findings' => $has_findings,
			'checked_at' => time(),
			'count' => count($findings),
			'extra_scan_complete' => (bool) $extra_scan_complete,
		));
		$this->delete_state();
		if ($has_findings && $fingerprint !== $previous_fingerprint) {
			$sample = array_slice(array_values($findings), 0, 20);
			$this->monitor->event(
				'core_checksum_anomaly',
				'high',
				'core-checksum|' . $version . '|' . $fingerprint,
				0,
				0,
				array('version' => $version, 'verification_method' => 'mdt_internal', 'finding_count' => count($findings), 'extra_scan_complete' => (bool) $extra_scan_complete, 'findings' => $sample),
				true
			);
		} elseif (!$has_findings && $previous_has_findings) {
			$this->monitor->event(
				'core_checksum_recovered',
				'info',
				'core-checksum-recovered|' . $version . '|' . time(),
				0,
				0,
				array('version' => $version, 'verification_method' => 'mdt_internal'),
				true
			);
		}
	}

	private function record_api_failure($version) {
		$count = (int) get_site_option(self::FAILURE_OPTION, 0) + 1;
		update_site_option(self::FAILURE_OPTION, $count);
		if ($count === 3) {
			$this->monitor->event(
				'core_checksum_unavailable',
				'warning',
				'core-checksum-api|' . $version . '|' . floor(time() / WEEK_IN_SECONDS),
				0,
				0,
				array('version' => $version, 'verification_method' => 'mdt_internal', 'consecutive_failures' => $count),
				true
			);
		}
	}

	private function expected_missing_files() {
		$files = array();
		if (defined('MDT_DELETE_XMLRPC_PHP') && MDT_DELETE_XMLRPC_PHP) {
			$files['xmlrpc.php'] = true;
		}
		if (defined('MDT_DELETE_INSTALL_PHP') && MDT_DELETE_INSTALL_PHP) {
			$files['wp-admin/install.php'] = true;
		}
		return $files;
	}

	private function queue_after_update() {
		if (!MDT_SECURITY_CORE_CHECKSUM) {
			return;
		}
		$this->delete_state();
		if (!wp_next_scheduled(self::CONTINUE_HOOK)) {
			wp_schedule_single_event(time() + 10 * MINUTE_IN_SECONDS, self::CONTINUE_HOOK);
		}
	}

	private function schedule_continuation($delay) {
		if (!wp_next_scheduled(self::CONTINUE_HOOK)) {
			wp_schedule_single_event(time() + max(30, (int) $delay), self::CONTINUE_HOOK);
		}
	}

	private function acquire_lock() {
		$locked_at = (int) (is_multisite() ? get_site_option(self::LOCK_KEY, 0) : get_option(self::LOCK_KEY, 0));
		if ($locked_at >= time() - 5 * MINUTE_IN_SECONDS) {
			return false;
		}
		if ($locked_at) {
			$this->release_lock();
		}
		return is_multisite()
			? add_site_option(self::LOCK_KEY, time())
			: add_option(self::LOCK_KEY, time(), '', false);
	}

	private function release_lock() {
		if (is_multisite()) {
			delete_site_option(self::LOCK_KEY);
		} else {
			delete_option(self::LOCK_KEY);
		}
	}

	private function get_state() {
		return is_multisite() ? get_site_option(self::STATE_OPTION, array()) : get_option(self::STATE_OPTION, array());
	}

	private function set_state($state) {
		if (is_multisite()) {
			update_site_option(self::STATE_OPTION, $state);
		} else {
			update_option(self::STATE_OPTION, $state, false);
		}
	}

	private function delete_state() {
		if (is_multisite()) {
			delete_site_option(self::STATE_OPTION);
		} else {
			delete_option(self::STATE_OPTION);
		}
	}
}
