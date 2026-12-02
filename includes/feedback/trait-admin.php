<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTFeedbackAdmin {
	public function render_logs_admin_page() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'default'));
		}

		$base = $this->ensure_log_base_dir();
		$logs = is_wp_error($base) ? array() : $this->list_report_logs($base['absolute']);
		$selected_relative = isset($_GET['log']) ? $this->sanitize_relative_path(wp_unslash($_GET['log'])) : '';
		$selected_log = null;
		$selected_error = '';
		if ($selected_relative !== '') {
			$selected_absolute = $this->absolute_log_path($selected_relative);
			if ($selected_absolute === '') {
				$selected_error = __('The specified log file was not found.', 'mxp-dev-tools');
			} else {
				$selected_log = $this->read_json_file($selected_absolute);
				if (!is_array($selected_log)) {
					$selected_error = __('The specified log is not valid JSON.', 'mxp-dev-tools');
				}
			}
		}

		echo MDTAdminView::open_page('Feedback Reporter Logs');
		$this->render_admin_notice();
		if (is_wp_error($base)) {
			echo MDTAdminView::notice('error', $base->get_error_message());
			echo MDTAdminView::close_page();
			return;
		}
		$this->render_webhook_config_notice();
		echo __('<p>Reading the log directly from <code>', 'mxp-dev-tools') . esc_html($base['absolute']) . __('</code> without using the database.</p>', 'mxp-dev-tools');

		if ($selected_error !== '') {
			echo MDTAdminView::notice('error', $selected_error, array('inline' => true));
		} elseif (is_array($selected_log)) {
			$this->render_log_detail($selected_log, $selected_relative);
		}

		echo __('<h2>Report List</h2>', 'mxp-dev-tools');
		echo '<div class="mxp-feedback-log-table-wrap">';
		echo '<table class="widefat striped mxp-feedback-log-table">';
		echo __('<thead><tr><th>Time</th><th>Trace ID</th><th>Page</th><th>Reporter</th><th>Webhook</th><th>File</th><th>Actions</th></tr></thead><tbody>', 'mxp-dev-tools');
		if (empty($logs)) {
			echo __('<tr><td colspan="7">No report logs found.</td></tr>', 'mxp-dev-tools');
		}
		foreach ($logs as $item) {
			$log = $item['data'];
			$relative = $item['relative'];
			$trace_id = isset($log['trace_id']) ? (string) $log['trace_id'] : '';
			$page_title = isset($log['page_title']) ? (string) $log['page_title'] : '';
			$page_url = isset($log['page_url']) ? (string) $log['page_url'] : '';
			$user_login = isset($log['user']['login']) ? (string) $log['user']['login'] : '';
			$webhook = isset($log['webhook']) && is_array($log['webhook']) ? $log['webhook'] : array();
			$view_url = add_query_arg(array('page' => 'mxp-feedback-reporter-logs', 'log' => $relative), admin_url('tools.php'));
			$resend_url = wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_resend_log&log=' . rawurlencode($relative)), 'mxp_feedback_resend_log_' . $relative);
			$delete_url = wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_delete_log&log=' . rawurlencode($relative)), 'mxp_feedback_delete_log_' . $relative);
			$screenshot_relative = isset($log['files']['screenshot']) ? (string) $log['files']['screenshot'] : '';
			$screenshot_url = $this->screenshot_view_url($screenshot_relative);
			$video_relative = isset($log['files']['video']) ? (string) $log['files']['video'] : '';
			$video_url = $this->video_view_url($video_relative);
			$is_selected = $selected_relative !== '' && $selected_relative === $relative;
			echo '<tr' . ($is_selected ? ' class="is-selected"' : '') . '>';
			echo '<td>' . esc_html(isset($log['created_at']) ? (string) $log['created_at'] : '') . '</td>';
			echo '<td><code>' . esc_html($trace_id) . '</code></td>';
			echo '<td>' . esc_html($this->short_text($page_title !== '' ? $page_title : $page_url, 80)) . '</td>';
			echo '<td>' . esc_html($user_login) . '</td>';
			echo '<td>' . $this->webhook_status_badge($webhook) . '<br><small>' . esc_html($this->webhook_format_label($this->log_webhook_format($webhook)) . ' · ' . $this->webhook_status_text($webhook)) . '</small></td>';
			echo '<td>' . $this->render_log_file_cell($relative, (int) $item['size'], $screenshot_relative, $screenshot_url, $video_relative, $video_url) . '</td>';
			echo '<td><div class="mxp-feedback-log-actions"><a class="button" href="' . esc_url($view_url) . __('#mxp-feedback-log-detail">View</a>', 'mxp-dev-tools') . $this->resend_action_link($resend_url) . '<a class="button button-link-delete" href="' . esc_url($delete_url) . __('" onclick="return confirm(\'Delete this report log and its attachments?\');">Delete</a></div></td>', 'mxp-dev-tools');
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '</div>';
		echo MDTAdminView::close_page();
	}


	private function render_log_detail($log, $relative) {
		$webhook = isset($log['webhook']) && is_array($log['webhook']) ? $log['webhook'] : array();
		$user = isset($log['user']) && is_array($log['user']) ? $log['user'] : array();
		$request = isset($log['request']) && is_array($log['request']) ? $log['request'] : array();
		$client = isset($log['client']) && is_array($log['client']) ? $log['client'] : array();
		$context = isset($client['context']) && is_array($client['context']) ? $client['context'] : array();
		$seo = isset($context['seo']) && is_array($context['seo']) ? $context['seo'] : array();
		$files = isset($log['files']) && is_array($log['files']) ? $log['files'] : array();
		$resends = isset($log['webhook_resends']) && is_array($log['webhook_resends']) ? $log['webhook_resends'] : array();
		$resend_url = wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_resend_log&log=' . rawurlencode($relative)), 'mxp_feedback_resend_log_' . $relative);
		$delete_url = wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_delete_log&log=' . rawurlencode($relative)), 'mxp_feedback_delete_log_' . $relative);

		echo '<section id="mxp-feedback-log-detail" class="mxp-feedback-log-detail">';
		echo __('<div class="mxp-feedback-log-detail__head"><div><h2>Log Details</h2><p><code>', 'mxp-dev-tools') . esc_html($relative) . '</code></p></div>';
		echo '<div class="mxp-feedback-log-actions">' . $this->resend_action_link($resend_url, 'button button-primary') . '<a class="button button-link-delete" href="' . esc_url($delete_url) . __('" onclick="return confirm(\'Delete this report log and its attachments?\');">Delete</a></div></div>', 'mxp-dev-tools');
		echo '<div class="mxp-feedback-log-grid">';
		$this->render_log_card(__('Summary', 'mxp-dev-tools'), array(
			'Trace ID' => isset($log['trace_id']) ? $log['trace_id'] : '',
			__('Created', 'mxp-dev-tools') => isset($log['created_at']) ? $log['created_at'] : '',
			__('Site', 'mxp-dev-tools') => isset($log['site_url']) ? $log['site_url'] : '',
			__('Page Title', 'mxp-dev-tools') => isset($log['page_title']) ? $log['page_title'] : '',
			__('Page URL', 'mxp-dev-tools') => isset($log['page_url']) ? $log['page_url'] : '',
		));
		$this->render_log_card('Webhook', array(
			__('Status', 'mxp-dev-tools') => $this->webhook_status_text($webhook),
			__('Type', 'mxp-dev-tools') => $this->webhook_format_label($this->log_webhook_format($webhook)),
			'Host' => isset($webhook['url_host']) ? $webhook['url_host'] : '',
			'HTTP' => isset($webhook['status_code']) && $webhook['status_code'] !== null ? $webhook['status_code'] : '-',
			__('Error', 'mxp-dev-tools') => isset($webhook['error']) ? $webhook['error'] : '',
			__('Duration', 'mxp-dev-tools') => isset($webhook['duration_ms']) && $webhook['duration_ms'] !== null ? $webhook['duration_ms'] . 'ms' : '-',
			__('Resend Count', 'mxp-dev-tools') => count($resends),
			__('Last Resent', 'mxp-dev-tools') => !empty($resends) && isset($resends[count($resends) - 1]['resent_at']) ? $resends[count($resends) - 1]['resent_at'] : '-',
		), $this->webhook_status_badge($webhook));
		$this->render_log_card(__('Reporter', 'mxp-dev-tools'), array(
			'User ID' => isset($user['id']) ? $user['id'] : '',
			__('Username', 'mxp-dev-tools') => isset($user['login']) ? $user['login'] : '',
			'Email' => isset($user['email']) ? $user['email'] : '',
			__('Roles', 'mxp-dev-tools') => isset($user['roles']) && is_array($user['roles']) ? implode(', ', $user['roles']) : '',
		));
		$this->render_log_card(__('Request / Device', 'mxp-dev-tools'), array(
			'IP' => isset($request['ip']) ? $request['ip'] : '',
			'Referer' => isset($request['referer']) ? $request['referer'] : '',
			'User Agent' => isset($request['user_agent']) ? $request['user_agent'] : '',
			'Viewport' => isset($client['viewport']) ? $client['viewport'] : '',
			'Screen' => isset($client['screen']) ? $client['screen'] : '',
			'DPR' => isset($client['device_pixel_ratio']) ? $client['device_pixel_ratio'] : '',
			'Language' => isset($context['language']) ? $context['language'] : '',
			'Timezone' => isset($context['timezone']) ? $context['timezone'] : '',
		));
		$this->render_log_card('SEO', array(
			'Document title' => isset($seo['documenttitle']) ? $seo['documenttitle'] : '',
			'Meta title' => isset($seo['metatitle']) ? $seo['metatitle'] : '',
			'Description' => isset($seo['description']) ? $seo['description'] : '',
			'Robots' => isset($seo['robots']) ? $seo['robots'] : '',
			'Canonical' => isset($seo['canonical']) ? $seo['canonical'] : '',
			'OG title' => isset($seo['ogtitle']) ? $seo['ogtitle'] : '',
			'OG URL' => isset($seo['ogurl']) ? $seo['ogurl'] : '',
			'Twitter card' => isset($seo['twittercard']) ? $seo['twittercard'] : '',
			'H1' => isset($seo['h1']) && is_array($seo['h1']) ? implode(' | ', $seo['h1']) : '',
			'JSON-LD' => isset($seo['jsonldtypes']) && is_array($seo['jsonldtypes']) ? implode(', ', $seo['jsonldtypes']) : '',
		));
		$this->render_log_card(__('Files', 'mxp-dev-tools'), array(
			'Log' => isset($files['log']) ? $files['log'] : $relative,
			'Screenshot' => isset($files['screenshot']) ? $files['screenshot'] : '',
			'Video' => isset($files['video']) ? $files['video'] : '',
		));
		echo '</div>';
		$this->render_log_screenshot_preview($files);
		$this->render_log_video_preview($files);
		echo __('<h3>User Description</h3><div class="mxp-feedback-log-card mxp-feedback-log-message">', 'mxp-dev-tools') . nl2br(esc_html(isset($log['message']) ? (string) $log['message'] : '')) . '</div>';
		$console_errors = isset($context['consoleerrors']) && is_array($context['consoleerrors']) ? $context['consoleerrors'] : (isset($context['consoleErrors']) && is_array($context['consoleErrors']) ? $context['consoleErrors'] : array());
		if (!empty($console_errors)) {
			echo '<h3>Console errors</h3><div class="mxp-feedback-log-card"><ol>';
			foreach (array_slice(array_map('strval', $console_errors), -10) as $error) {
				echo '<li>' . esc_html($error) . '</li>';
			}
			echo '</ol></div>';
		}

		echo '<details><summary>Raw JSON</summary><pre class="mxp-feedback-log-raw">' . esc_html(wp_json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre></details>';
		echo '</section>';
	}
	private function render_webhook_config_notice() {
		$webhook_url = $this->configured_webhook_url();
		if (!MDT_FEEDBACK_REPORTER_ENABLE) {
			echo __('<div class="notice notice-warning inline"><p><strong>Feedback Reporter is disabled by a constant.</strong>`MDT_FEEDBACK_REPORTER_ENABLE` is currently false. Reporting is enabled by default when the add-on is active; only this constant can override and disable it.</p></div>', 'mxp-dev-tools');
			return;
		}
		if ($webhook_url === '') {
			echo __('<div class="notice notice-warning inline"><p><strong>Webhook URL is not configured.</strong>Feedback Reporter is enabled and will save local logs, screenshots, and recordings, but it will not send external notifications. To enable notifications, define <code>MDT_FEEDBACK_REPORTER_WEBHOOK_URL</code> before WordPress loads.</p></div>', 'mxp-dev-tools');
			return;
		}
		$format = $this->webhook_format($webhook_url);
		/* translators: 1: webhook format label, 2: webhook host name. */
		$message = sprintf(__('Webhook URL is configured. Current notification type: %1$s; Host: %2$s.', 'mxp-dev-tools'), $this->webhook_format_label($format), (string) wp_parse_url($webhook_url, PHP_URL_HOST));
		if ($format === 'slack') {
			$message .= __(' Slack incoming webhooks use JSON + Block Kit. Screenshots and recordings remain in local logs and appear in notifications as text links and an admin Log link; they are not uploaded directly or embedded as previews.', 'mxp-dev-tools');
		}
		echo MDTAdminView::notice('info', $message, array('inline' => true));
	}

	private function resend_action_link($url, $class = 'button') {
		if ($this->configured_webhook_url() === '') {
			return '<span class="' . esc_attr($class) . __(' disabled" aria-disabled="true" title="MDT_FEEDBACK_REPORTER_WEBHOOK_URL is not configured, so the webhook cannot be resent.">Resend webhook</span>', 'mxp-dev-tools');
		}
		return '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . __('">Resend webhook</a>', 'mxp-dev-tools');
	}

	private function render_log_card($title, $rows, $badge = '') {
		echo MDTAdminView::key_value_card($title, $rows, array($this, 'format_log_value'), $badge);
	}

	private function render_log_file_cell($log_relative, $log_size, $screenshot_relative, $screenshot_url, $video_relative = '', $video_url = '') {
		$html = '<div class="mxp-feedback-log-file-cell">';
		$html .= '<div><strong>Log</strong><br><code>' . esc_html($log_relative) . '</code><br>' . esc_html($this->format_bytes($log_size)) . '</div>';
		if ($screenshot_url !== '') {
			$html .= '<div><strong>Screenshot</strong><br><a href="' . esc_url($screenshot_url) . '" target="_blank" rel="noopener noreferrer"><img class="mxp-feedback-log-thumb" src="' . esc_url($screenshot_url) . __('" alt="Screenshot preview" loading="lazy"></a><code>', 'mxp-dev-tools') . esc_html($screenshot_relative) . '</code></div>';
		} elseif ($screenshot_relative !== '') {
			$html .= '<div><strong>Screenshot</strong><br><code>' . esc_html($screenshot_relative) . __('</code><br><span aria-hidden="true">File not found</span></div>', 'mxp-dev-tools');
		}
		if ($video_url !== '') {
			$html .= '<div><strong>Video</strong><br><a href="' . esc_url($video_url) . __('" target="_blank" rel="noopener noreferrer">Open video</a><br><code>', 'mxp-dev-tools') . esc_html($video_relative) . '</code></div>';
		} elseif ($video_relative !== '') {
			$html .= '<div><strong>Video</strong><br><code>' . esc_html($video_relative) . __('</code><br><span aria-hidden="true">File not found</span></div>', 'mxp-dev-tools');
		}
		$html .= '</div>';
		return $html;
	}

	private function render_log_screenshot_preview($files) {
		$screenshot_relative = isset($files['screenshot']) ? (string) $files['screenshot'] : '';
		$screenshot_url = $this->screenshot_view_url($screenshot_relative);
		echo '<section class="mxp-feedback-log-screenshot">';
		echo __('<h3>Screenshot Preview</h3>', 'mxp-dev-tools');
		if ($screenshot_url === '') {
			echo __('<div class="mxp-feedback-log-card">The screenshot file for this report was not found.</div>', 'mxp-dev-tools');
			echo '</section>';
			return;
		}
		echo '<a class="mxp-feedback-log-screenshot__frame" href="' . esc_url($screenshot_url) . '" target="_blank" rel="noopener noreferrer">';
		echo '<img src="' . esc_url($screenshot_url) . __('" alt="Feedback Reporter screenshot preview" loading="eager">', 'mxp-dev-tools');
		echo '</a>';
		echo '<p class="mxp-feedback-log-screenshot__meta"><code>' . esc_html($screenshot_relative) . '</code></p>';
		echo '</section>';
	}

	private function render_log_video_preview($files) {
		$video_relative = isset($files['video']) ? (string) $files['video'] : '';
		$video_url = $this->video_view_url($video_relative);
		if ($video_relative === '') {
			return;
		}
		echo '<section id="mxp-feedback-log-video" class="mxp-feedback-log-video">';
		echo __('<h3>Recording Preview</h3>', 'mxp-dev-tools');
		if ($video_url === '') {
			echo __('<div class="mxp-feedback-log-card">The recording file for this report was not found.</div>', 'mxp-dev-tools');
			echo '</section>';
			return;
		}
		echo '<video controls preload="metadata" src="' . esc_url($video_url) . '"></video>';
		echo '<p class="mxp-feedback-log-screenshot__meta"><code>' . esc_html($video_relative) . '</code></p>';
		echo '</section>';
	}

	private function screenshot_view_url($relative) {
		$relative = $this->sanitize_report_relative_file($relative, array('png', 'jpg', 'jpeg', 'webp'));
		if ($relative === '' || $this->absolute_report_file_path($relative, array('png', 'jpg', 'jpeg', 'webp')) === '') {
			return '';
		}
		return wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_view_screenshot&file=' . rawurlencode($relative)), 'mxp_feedback_view_screenshot_' . $relative);
	}

	private function video_view_url($relative) {
		$allowed = array('webm', 'mp4', 'mov');
		$relative = $this->sanitize_report_relative_file($relative, $allowed);
		if ($relative === '' || $this->absolute_report_file_path($relative, $allowed) === '') {
			return '';
		}
		return wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_view_video&file=' . rawurlencode($relative)), 'mxp_feedback_view_video_' . $relative);
	}

	private function format_log_value($value) {
		if (is_array($value)) {
			$value = wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}
		$value = trim((string) $value);
		if ($value === '') {
			return '<span aria-hidden="true">-</span>';
		}
		if (preg_match('#^https?://#i', $value)) {
			return '<a href="' . esc_url($value) . '" target="_blank" rel="noopener noreferrer">' . esc_html($value) . '</a>';
		}
		return esc_html($value);
	}

	public function handle_delete_log() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to do that.', 'default'));
		}
		$relative = isset($_REQUEST['log']) ? $this->sanitize_relative_path(wp_unslash($_REQUEST['log'])) : '';
		check_admin_referer('mxp_feedback_delete_log_' . $relative);
		$deleted = $relative !== '' && $this->delete_report_for_log($relative);
		$notice = $deleted ? 'deleted' : 'delete_failed';
		wp_safe_redirect(add_query_arg(array('page' => 'mxp-feedback-reporter-logs', 'mxp_feedback_notice' => $notice), admin_url('tools.php')));
		exit;
	}

	public function handle_resend_log() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to do that.', 'default'));
		}
		$relative = isset($_REQUEST['log']) ? $this->sanitize_relative_path(wp_unslash($_REQUEST['log'])) : '';
		check_admin_referer('mxp_feedback_resend_log_' . $relative);
		$result = $relative !== '' ? $this->resend_report_for_log($relative) : new \WP_Error('missing_log', __('The specified log file was not found.', 'mxp-dev-tools'));
		$notice = is_wp_error($result) ? 'resend_failed' : (!empty($result['success']) ? 'resent' : 'resend_failed');
		wp_safe_redirect(add_query_arg(array('page' => 'mxp-feedback-reporter-logs', 'log' => $relative, 'mxp_feedback_notice' => $notice), admin_url('tools.php')));
		exit;
	}

	public function handle_view_screenshot() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'default'), 403);
		}
		$relative = isset($_GET['file']) ? $this->sanitize_report_relative_file(wp_unslash($_GET['file']), array('png', 'jpg', 'jpeg', 'webp')) : '';
		if ($relative === '') {
			wp_die(__('The specified screenshot file was not found.', 'mxp-dev-tools'), 404);
		}
		check_admin_referer('mxp_feedback_view_screenshot_' . $relative);
		$absolute = $this->absolute_report_file_path($relative, array('png', 'jpg', 'jpeg', 'webp'));
		if ($absolute === '') {
			wp_die(__('The specified screenshot file was not found.', 'mxp-dev-tools'), 404);
		}
		nocache_headers();
		header('Content-Type: ' . $this->image_content_type($relative));
		header('Content-Length: ' . filesize($absolute));
		header('Content-Disposition: inline; filename="' . sanitize_file_name(basename($relative)) . '"');
		header('X-Content-Type-Options: nosniff');
		readfile($absolute);
		exit;
	}

	public function handle_view_video() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'default'), 403);
		}
		$allowed = array('webm', 'mp4', 'mov');
		$relative = isset($_GET['file']) ? $this->sanitize_report_relative_file(wp_unslash($_GET['file']), $allowed) : '';
		if ($relative === '') {
			wp_die(__('The specified recording file was not found.', 'mxp-dev-tools'), 404);
		}
		check_admin_referer('mxp_feedback_view_video_' . $relative);
		$absolute = $this->absolute_report_file_path($relative, $allowed);
		if ($absolute === '') {
			wp_die(__('The specified recording file was not found.', 'mxp-dev-tools'), 404);
		}
		nocache_headers();
		header('Content-Type: ' . $this->video_content_type($relative));
		header('Content-Length: ' . filesize($absolute));
		header('Content-Disposition: inline; filename="' . sanitize_file_name(basename($relative)) . '"');
		header('X-Content-Type-Options: nosniff');
		readfile($absolute);
		exit;
	}

}
