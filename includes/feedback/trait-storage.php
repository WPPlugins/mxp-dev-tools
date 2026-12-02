<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTFeedbackStorage {
	private function current_log_report_dir() {
		$base = $this->ensure_log_base_dir();
		if (is_wp_error($base)) {
			return $base;
		}
		$storage_id = $this->generate_storage_id();
		$relative = gmdate('Y/m') . '/' . $storage_id;
		$absolute = trailingslashit($base['absolute']) . $relative;
		if (!wp_mkdir_p($absolute)) {
			return new \WP_Error('log_dir_failed', __('Could not create the report log directory.', 'mxp-dev-tools'));
		}
		@chmod($absolute, 0750);
		return array('absolute' => $absolute, 'relative' => $relative, 'storage_id' => $storage_id);
	}

	private function ensure_log_base_dir() {
		$dir = $this->log_base_dir();
		if (!wp_mkdir_p($dir)) {
			return new \WP_Error('log_dir_failed', __('Could not create the report log directory.', 'mxp-dev-tools'));
		}
		$index = trailingslashit($dir) . 'index.html';
		if (!file_exists($index)) {
			@file_put_contents($index, '');
		}
		$htaccess = trailingslashit($dir) . '.htaccess';
		$rules = "Options -Indexes\n<FilesMatch \"\\.json$\">\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n</FilesMatch>\n<FilesMatch \"\\.(png|jpe?g|webp|webm|mp4|mov)$\">\n<IfModule mod_authz_core.c>\nRequire all granted\n</IfModule>\n<IfModule !mod_authz_core.c>\nAllow from all\n</IfModule>\n</FilesMatch>\n";
		if (!file_exists($htaccess) || @file_get_contents($htaccess) !== $rules) {
			if (@file_put_contents($htaccess, $rules) === false) {
				$this->protection_warning = '.htaccess write failed; configure web server access rules for feedback logs.';
			}
		}
		return array('absolute' => $dir);
	}

	private function log_base_dir() {
		$custom = trim((string) MDT_FEEDBACK_REPORTER_LOG_DIR);
		if ($custom !== '') {
			return untrailingslashit($custom);
		}
		$uploads = wp_upload_dir(null, false);
		return trailingslashit($uploads['basedir']) . 'mxp-dev-tools/feedback-reporter';
	}

	private function write_json_log($log_absolute, $log) {
		$dir = dirname($log_absolute);
		if (!is_dir($dir) && !wp_mkdir_p($dir)) {
			return false;
		}
		$result = @file_put_contents($log_absolute, wp_json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		if ($result !== false) {
			@chmod($log_absolute, 0640);
		}
		return $result !== false;
	}

	public function cleanup_logs() {
		$base = $this->ensure_log_base_dir();
		if (is_wp_error($base)) {
			return false;
		}
		$files = $this->list_log_files($base['absolute']);
		$now = time();
		$retention = max(0, (int) MDT_FEEDBACK_REPORTER_LOG_RETENTION_DAYS) * DAY_IN_SECONDS;
		foreach ($files as $file) {
			if ($retention > 0 && filemtime($file) < ($now - $retention)) {
				@unlink($file);
			}
		}
		$files = $this->list_log_files($base['absolute']);
		$max = max(0, (int) MDT_FEEDBACK_REPORTER_MAX_LOG_FILES);
		if ($max > 0 && count($files) > $max) {
			usort($files, function($a, $b) {
				return filemtime($a) <=> filemtime($b);
			});
			$delete = array_slice($files, 0, count($files) - $max);
			foreach ($delete as $file) {
				@unlink($file);
			}
		}
		$this->remove_empty_dirs($base['absolute']);
		return true;
	}

	private function list_log_files($base) {
		$files = array();
		if (!is_dir($base)) {
			return $files;
		}
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if (!$file->isFile()) {
				continue;
			}
			$ext = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
			if (in_array($ext, array('json', 'png', 'jpg', 'jpeg', 'webp', 'webm', 'mp4', 'mov'), true)) {
				$files[] = $file->getPathname();
			}
		}
		return $files;
	}

	private function remove_empty_dirs($base) {
		if (!is_dir($base)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($iterator as $file) {
			if ($file->isDir()) {
				@rmdir($file->getPathname());
			}
		}
	}

	private function list_report_logs($base) {
		$items = array();
		foreach ($this->list_log_files($base) as $file) {
			if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'json') {
				continue;
			}
			$data = $this->read_json_file($file);
			if (!is_array($data)) {
				continue;
			}
			$items[] = array(
				'absolute' => $file,
				'relative' => $this->relative_log_path($base, $file),
				'data' => $data,
				'mtime' => filemtime($file),
				'size' => filesize($file),
			);
		}
		usort($items, function($a, $b) {
			return $b['mtime'] <=> $a['mtime'];
		});
		return $items;
	}

	private function read_json_file($file) {
		if (!is_file($file) || !is_readable($file)) {
			return null;
		}
		$contents = file_get_contents($file);
		if ($contents === false) {
			return null;
		}
		$data = json_decode($contents, true);
		return is_array($data) ? $data : null;
	}

	private function relative_log_path($base, $file) {
		$base = trailingslashit(wp_normalize_path($base));
		$file = wp_normalize_path($file);
		return ltrim(str_replace($base, '', $file), '/');
	}

	private function sanitize_relative_path($relative) {
		$relative = wp_normalize_path(sanitize_text_field((string) $relative));
		$relative = ltrim($relative, '/');
		if ($relative === '' || strpos($relative, '..') !== false || !preg_match('/\.json$/i', $relative)) {
			return '';
		}
		return $relative;
	}

	private function absolute_log_path($relative) {
		$relative = $this->sanitize_relative_path($relative);
		if ($relative === '') {
			return '';
		}
		$base = $this->ensure_log_base_dir();
		if (is_wp_error($base)) {
			return '';
		}
		$base_real = realpath($base['absolute']);
		$target = trailingslashit($base['absolute']) . $relative;
		$target_real = realpath($target);
		if (!$base_real || !$target_real || strpos(wp_normalize_path($target_real), trailingslashit(wp_normalize_path($base_real))) !== 0 || !is_file($target_real)) {
			return '';
		}
		return $target_real;
	}

	private function sanitize_report_relative_file($relative, $allowed_extensions) {
		$relative = wp_normalize_path(sanitize_text_field((string) $relative));
		$relative = ltrim($relative, '/');
		$extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
		if ($relative === '' || strpos($relative, '..') !== false || !in_array($extension, $allowed_extensions, true)) {
			return '';
		}
		return $relative;
	}

	private function absolute_report_file_path($relative, $allowed_extensions) {
		$relative = $this->sanitize_report_relative_file($relative, $allowed_extensions);
		if ($relative === '') {
			return '';
		}
		$base = $this->ensure_log_base_dir();
		if (is_wp_error($base)) {
			return '';
		}
		$base_real = realpath($base['absolute']);
		$target = trailingslashit($base['absolute']) . $relative;
		$target_real = realpath($target);
		if (!$base_real || !$target_real || strpos(wp_normalize_path($target_real), trailingslashit(wp_normalize_path($base_real))) !== 0 || !is_file($target_real)) {
			return '';
		}
		return $target_real;
	}

	private function resend_report_for_log($relative) {
		$log_absolute = $this->absolute_log_path($relative);
		if ($log_absolute === '') {
			return new \WP_Error('missing_log', __('The specified log file was not found.', 'mxp-dev-tools'));
		}
		$log = $this->read_json_file($log_absolute);
		if (!is_array($log)) {
			return new \WP_Error('bad_log', __('The specified log is not valid JSON.', 'mxp-dev-tools'));
		}
		$screenshot_relative = isset($log['files']['screenshot']) ? (string) $log['files']['screenshot'] : '';
		$screenshot_absolute = $this->absolute_report_file_path($screenshot_relative, array('png', 'jpg', 'jpeg', 'webp'));
		if ($screenshot_absolute === '') {
			return new \WP_Error('missing_screenshot', __('The screenshot for this report could not be found.', 'mxp-dev-tools'));
		}
		$webhook_url = $this->configured_webhook_url();
		if ($webhook_url === '') {
			return new \WP_Error('missing_webhook_url', __('MDT_FEEDBACK_REPORTER_WEBHOOK_URL is not configured.', 'mxp-dev-tools'));
		}
		$webhook_validation = $this->validate_webhook_url($webhook_url);
		if (is_wp_error($webhook_validation)) {
			return $webhook_validation;
		}
		$trace_id = isset($log['trace_id']) ? (string) $log['trace_id'] : $this->generate_trace_id();
		$message = isset($log['message']) ? (string) $log['message'] : '';
		$result = $this->send_webhook($trace_id, $message, $screenshot_absolute, null, $log);
		$log['webhook'] = $result;
		$resends = isset($log['webhook_resends']) && is_array($log['webhook_resends']) ? $log['webhook_resends'] : array();
		$resends[] = array(
			'resent_at' => gmdate('c'),
			'user_id' => get_current_user_id(),
			'result' => $result,
		);
		$log['webhook_resends'] = array_slice($resends, -20);
		$this->write_json_log($log_absolute, $log);
		return $result;
	}

	private function delete_report_for_log($relative) {
		$absolute = $this->absolute_log_path($relative);
		if ($absolute === '') {
			return false;
		}
		$dir = dirname($absolute);
		$base = $this->ensure_log_base_dir();
		if (is_wp_error($base)) {
			return false;
		}
		$base_real = realpath($base['absolute']);
		$dir_real = realpath($dir);
		if (!$base_real || !$dir_real || $dir_real === $base_real || strpos(wp_normalize_path($dir_real), trailingslashit(wp_normalize_path($base_real))) !== 0) {
			return false;
		}
		$this->delete_dir($dir_real);
		return !file_exists($absolute);
	}


	private function webhook_pending_result($webhook_url) {
		$webhook_url = trim((string) $webhook_url);
		return array(
			'url_host' => $webhook_url === '' ? '' : wp_parse_url($webhook_url, PHP_URL_HOST),
			'format' => $webhook_url === '' ? 'none' : $this->webhook_format($webhook_url),
			'status_code' => null,
			'success' => false,
			'error' => null,
			'duration_ms' => null,
			'skipped' => false,
		);
	}

	private function webhook_skipped_result($message) {
		$result = $this->webhook_pending_result('');
		$result['skipped'] = true;
		$result['error'] = (string) $message;
		return $result;
	}

	private function log_webhook_format($webhook) {
		if (!is_array($webhook) || empty($webhook['format'])) {
			$host = is_array($webhook) && !empty($webhook['url_host']) ? strtolower((string) $webhook['url_host']) : '';
			if ($host !== '') {
				if (in_array($host, array('discord.com', 'www.discord.com', 'discordapp.com', 'www.discordapp.com'), true)) {
					return 'discord';
				}
				if (in_array($host, array('hooks.slack.com', 'hooks.slack-gov.com'), true)) {
					return 'slack';
				}
				return 'generic';
			}
			return $this->configured_webhook_url() === '' ? 'none' : $this->webhook_format();
		}
		return (string) $webhook['format'];
	}

	private function webhook_format_label($format) {
		$labels = array(
			'discord' => 'Discord',
			'slack' => 'Slack',
			'generic' => 'Generic',
			'none' => __('Not configured', 'mxp-dev-tools'),
		);
		return isset($labels[$format]) ? $labels[$format] : 'Generic';
	}
	private function webhook_status_badge($webhook) {
		if (!is_array($webhook) || empty($webhook)) {
			return __('<span class="mxp-feedback-webhook-badge is-pending">Not sent</span>', 'mxp-dev-tools');
		}
		if (!empty($webhook['skipped'])) {
			return __('<span class="mxp-feedback-webhook-badge is-skipped">Not configured</span>', 'mxp-dev-tools');
		}
		if (!empty($webhook['success'])) {
			return __('<span class="mxp-feedback-webhook-badge is-success">Successful</span>', 'mxp-dev-tools');
		}
		return __('<span class="mxp-feedback-webhook-badge is-failed">Failed</span>', 'mxp-dev-tools');
	}

	private function webhook_status_text($webhook) {
		if (!is_array($webhook) || empty($webhook)) {
			return __('Not sent', 'mxp-dev-tools');
		}
		$text = !empty($webhook['skipped']) ? __('Webhook not configured', 'mxp-dev-tools') : (!empty($webhook['success']) ? __('Successful', 'mxp-dev-tools') : __('Failed', 'mxp-dev-tools'));
		if (isset($webhook['status_code']) && $webhook['status_code'] !== null) {
			$text .= ' / HTTP ' . (int) $webhook['status_code'];
		}
		if (!empty($webhook['error'])) {
			$text .= ' / ' . $this->short_text($webhook['error'], 80);
		}
		if (!empty($webhook['duration_ms'])) {
			$text .= ' / ' . (int) $webhook['duration_ms'] . 'ms';
		}
		return $text;
	}

	private function render_admin_notice() {
		$notice = isset($_GET['mxp_feedback_notice']) ? sanitize_key(wp_unslash($_GET['mxp_feedback_notice'])) : '';
		if ($notice === 'deleted') {
			echo __('<div class="notice notice-success is-dismissible"><p>Report log and attachments deleted.</p></div>', 'mxp-dev-tools');
		} elseif ($notice === 'delete_failed') {
			echo __('<div class="notice notice-error is-dismissible"><p>Deletion failed. The file could not be found or you do not have permission.</p></div>', 'mxp-dev-tools');
		} elseif ($notice === 'resent') {
			echo __('<div class="notice notice-success is-dismissible"><p>Webhook resent successfully. The log has been updated with the latest delivery status.</p></div>', 'mxp-dev-tools');
		} elseif ($notice === 'resend_failed') {
			echo __('<div class="notice notice-error is-dismissible"><p>Could not resend the webhook. Check the webhook settings, screenshot file, and log contents.</p></div>', 'mxp-dev-tools');
		}
	}

	private function short_text($value, $limit) {
		$value = trim((string) $value);
		if (function_exists('mb_strlen') && function_exists('mb_substr')) {
			return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1) . '…' : $value;
		}
		return strlen($value) > $limit ? substr($value, 0, $limit - 1) . '…' : $value;
	}

	private function format_bytes($bytes) {
		$bytes = max(0, (int) $bytes);
		if ($bytes >= 1048576) {
			return round($bytes / 1048576, 2) . ' MB';
		}
		if ($bytes >= 1024) {
			return round($bytes / 1024, 1) . ' KB';
		}
		return $bytes . ' B';
	}

}
