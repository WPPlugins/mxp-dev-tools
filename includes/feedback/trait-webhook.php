<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTFeedbackWebhook {
	private function build_log($request, $trace_id, $message, $screenshot_relative, $log_relative = '', $video_relative = '', $is_anonymous = false) {
		$user = $is_anonymous ? null : wp_get_current_user();
		$context = $this->decode_client_context((string) $request->get_param(MDTFeedbackProtocol::CLIENT_CONTEXT_FIELD));
		$request_ip = $this->get_request_ip();
		return array(
			'trace_id' => $trace_id,
			'created_at' => gmdate('c'),
			'site_url' => home_url('/'),
			'page_url' => esc_url_raw((string) $request->get_param(MDTFeedbackProtocol::PAGE_URL_FIELD)),
			'page_title' => sanitize_text_field((string) $request->get_param(MDTFeedbackProtocol::PAGE_TITLE_FIELD)),
			'message' => $message,
			'user' => $is_anonymous ? array(
				'id' => 0,
				'login' => 'anonymous',
				'email' => '',
				'roles' => array('anonymous'),
			) : array(
				'id' => (int) $user->ID,
				'login' => $user->user_login,
				'email' => $user->user_email,
				'roles' => array_values((array) $user->roles),
			),
			'request' => array(
				'ip' => $request_ip,
				'ip_hash' => $is_anonymous && $request_ip !== '' ? hash('sha256', $request_ip) : '',
				'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '',
				'referer' => isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '',
			),
			'client' => array(
				'viewport' => absint($request->get_param(MDTFeedbackProtocol::VIEWPORT_WIDTH_FIELD)) . 'x' . absint($request->get_param(MDTFeedbackProtocol::VIEWPORT_HEIGHT_FIELD)),
				'screen' => absint($request->get_param(MDTFeedbackProtocol::SCREEN_WIDTH_FIELD)) . 'x' . absint($request->get_param(MDTFeedbackProtocol::SCREEN_HEIGHT_FIELD)),
				'device_pixel_ratio' => sanitize_text_field((string) $request->get_param(MDTFeedbackProtocol::DEVICE_PIXEL_RATIO_FIELD)),
				'context' => $context,
			),
			'files' => array(
				'screenshot' => $screenshot_relative,
				'log' => $log_relative,
				'video' => $video_relative,
			),
		);
	}

	private function send_webhook($trace_id, $message, $screenshot_path, $request, $log) {
		$started = microtime(true);
		$webhook_url = $this->configured_webhook_url();
		$format = $this->webhook_format($webhook_url);
		$timestamp = (string) time();
		$file_hash = hash_file('sha256', $screenshot_path);
		$headers = array(
			'X-MXP-Feedback-Trace-Id' => $trace_id,
			'X-MXP-Feedback-Site' => home_url('/'),
			'X-MXP-Feedback-Timestamp' => $timestamp,
		);
		if ((string) MDT_FEEDBACK_REPORTER_WEBHOOK_SECRET !== '') {
			$canonical = $trace_id . "\n" . $timestamp . "\n" . $file_hash . "\n" . $message;
			$headers['X-MXP-Feedback-Signature'] = 'sha256=' . hash_hmac('sha256', $canonical, (string) MDT_FEEDBACK_REPORTER_WEBHOOK_SECRET);
		}

		$log_url = $this->log_admin_url($log);
		$video_url = !empty($log['files']['video']) ? $this->public_report_file_url($log['files']['video'], array('webm', 'mp4', 'mov')) : '';

		$fields = array(
			'trace_id' => $trace_id,
			'site_url' => home_url('/'),
			'page_url' => $log['page_url'],
			'page_title' => $log['page_title'],
			'message' => $message,
			'reported_at' => $log['created_at'],
			'user_id' => (string) $log['user']['id'],
			'user_login' => $log['user']['login'],
			'user_email' => $log['user']['email'],
			'user_roles' => wp_json_encode($log['user']['roles']),
			'ip' => $log['request']['ip'],
			'user_agent' => $log['request']['user_agent'],
			'viewport' => $log['client']['viewport'],
			'screen' => $log['client']['screen'],
			'device_pixel_ratio' => $log['client']['device_pixel_ratio'],
			'plugin_version' => self::VERSION,
			'context_json' => wp_json_encode($log['client']['context']),
			'seo_json' => wp_json_encode(isset($log['client']['context']['seo']) && is_array($log['client']['context']['seo']) ? $log['client']['context']['seo'] : array()),
			'screenshot_file' => isset($log['files']['screenshot']) ? $log['files']['screenshot'] : '',
			'video_file' => isset($log['files']['video']) ? $log['files']['video'] : '',
			'log_url' => $log_url,
			'video_url' => $video_url,
		);

		$request_body = $this->build_webhook_request($format, $fields, $screenshot_path, basename($screenshot_path), $message, $trace_id, $log);
		$headers = array_merge($headers, $request_body['headers']);
		$response = wp_safe_remote_post($webhook_url, array(
			'timeout' => max(1, (int) MDT_FEEDBACK_REPORTER_WEBHOOK_TIMEOUT),
			'redirection' => 0,
			'reject_unsafe_urls' => true,
			'sslverify' => (bool) MDT_FEEDBACK_REPORTER_WEBHOOK_SSL_VERIFY,
			'headers' => $headers,
			'body' => $request_body['body'],
		));
		$duration_ms = (int) round((microtime(true) - $started) * 1000);
		$result = array(
			'url_host' => wp_parse_url($webhook_url, PHP_URL_HOST),
			'format' => $format,
			'status_code' => null,
			'success' => false,
			'error' => null,
			'duration_ms' => $duration_ms,
		);
		if (is_wp_error($response)) {
			$result['error'] = $response->get_error_message();
			return $result;
		}
		$code = (int) wp_remote_retrieve_response_code($response);
		$result['status_code'] = $code;
		$result['success'] = $code >= 200 && $code < 300;
		if (!$result['success']) {
			$result['error'] = 'HTTP ' . $code;
		}
		return $result;
	}

	private function build_multipart_body($fields, $file_field, $file_path, $filename, $content_type = 'image/png') {
		$boundary = '----MxpFeedback' . wp_generate_password(24, false, false);
		$eol = "\r\n";
		$body = '';
		foreach ($fields as $name => $value) {
			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . str_replace('"', '', $name) . '"' . $eol . $eol;
			$body .= (string) $value . $eol;
		}
		$body .= '--' . $boundary . $eol;
		$body .= 'Content-Disposition: form-data; name="' . str_replace('"', '', $file_field) . '"; filename="' . sanitize_file_name($filename) . '"' . $eol;
		$body .= 'Content-Type: ' . $content_type . $eol . $eol;
		$body .= file_get_contents($file_path) . $eol;
		$body .= '--' . $boundary . '--' . $eol;
		return array('boundary' => $boundary, 'body' => $body);
	}

	private function build_webhook_request($format, $fields, $screenshot_path, $filename, $message, $trace_id, $log) {
		if ($format === 'slack') {
			return array(
				'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
				'body' => wp_json_encode($this->slack_payload($message, $trace_id, $log), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			);
		}
		$multipart = $this->build_webhook_multipart($format, $fields, $screenshot_path, $filename, $message, $trace_id, $log);
		return array(
			'headers' => array('Content-Type' => 'multipart/form-data; boundary=' . $multipart['boundary']),
			'body' => $multipart['body'],
		);
	}

	private function build_webhook_multipart($format, $fields, $screenshot_path, $filename, $message, $trace_id, $log) {
		$content_type = $this->image_content_type($filename);
		if ($format === 'discord') {
			$discord_filename = sanitize_file_name($trace_id . '-' . basename($filename));
			$embed = array(
				'title' => __('Website Issue Report', 'mxp-dev-tools'),
				'description' => $this->discord_description($message),
				'color' => 10040115,
				'fields' => $this->discord_embed_fields($trace_id, $log),
				'image' => array('url' => 'attachment://' . $discord_filename),
				'footer' => array('text' => 'MXP Feedback Reporter · ' . self::VERSION),
				'timestamp' => $log['created_at'],
			);
			$page_url = $this->message_url(isset($log['page_url']) ? $log['page_url'] : '');
			if ($page_url !== '') {
				$embed['url'] = $page_url;
			}
			$payload = array(
				'content' => $this->discord_content($message, $trace_id, $log),
				'allowed_mentions' => array('parse' => array()),
				'embeds' => array($embed),
				'attachments' => array(array(
					'id' => 0,
					'filename' => $discord_filename,
				)),
			);
			return $this->build_multipart_body(array(
				'payload_json' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			), 'files[0]', $screenshot_path, $discord_filename, $content_type);
		}
		return $this->build_multipart_body($fields, 'screenshot', $screenshot_path, $filename, $content_type);
	}

	private function webhook_format($url = '') {
		$url = $url === '' ? $this->configured_webhook_url() : (string) $url;
		$format = defined('MDT_FEEDBACK_REPORTER_WEBHOOK_FORMAT') ? strtolower(trim((string) MDT_FEEDBACK_REPORTER_WEBHOOK_FORMAT)) : 'auto';
		if (in_array($format, array('generic', 'discord', 'slack'), true)) {
			return $format;
		}
		if ($this->is_discord_webhook_url($url)) {
			return 'discord';
		}
		if ($this->is_slack_webhook_url($url)) {
			return 'slack';
		}
		return 'generic';
	}

	private function configured_webhook_url() {
		return trim((string) MDT_FEEDBACK_REPORTER_WEBHOOK_URL);
	}

	private function is_discord_webhook_url($url) {
		$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
		$path = (string) wp_parse_url($url, PHP_URL_PATH);
		return in_array($host, array('discord.com', 'www.discord.com', 'discordapp.com', 'www.discordapp.com'), true) && strpos($path, '/api/webhooks/') === 0;
	}

	private function is_slack_webhook_url($url) {
		$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
		$path = (string) wp_parse_url($url, PHP_URL_PATH);
		return in_array($host, array('hooks.slack.com', 'hooks.slack-gov.com'), true) && strpos($path, '/services/') === 0;
	}

	private function slack_payload($message, $trace_id, $log) {
		$page_url = $this->message_url(isset($log['page_url']) ? $log['page_url'] : '');
		$log_url = $this->log_admin_url($log);
		$video_url = !empty($log['files']['video']) ? $this->public_report_file_url($log['files']['video'], array('webm', 'mp4', 'mov')) : '';
		$blocks = array(
			array(
				'type' => 'header',
				'text' => array(
					'type' => 'plain_text',
					'text' => $this->slack_text(__('Website Issue Report', 'mxp-dev-tools'), 150),
					'emoji' => true,
				),
			),
			array(
				'type' => 'section',
				'text' => array(
					'type' => 'mrkdwn',
					'text' => $this->slack_mrkdwn(__('*User Description*', 'mxp-dev-tools') . "\n" . $message, 3000),
				),
			),
		);
		foreach (array_chunk($this->slack_fields($trace_id, $log), 10) as $field_chunk) {
			if (!empty($field_chunk)) {
				$blocks[] = array(
					'type' => 'section',
					'fields' => $field_chunk,
				);
			}
		}
		$actions = array();
		if ($page_url !== '') {
			$actions[] = $this->slack_button(__('Open Report Page', 'mxp-dev-tools'), $page_url, 'mxp_feedback_open_page');
		}
		if ($log_url !== '') {
			$actions[] = $this->slack_button(__('Open Log', 'mxp-dev-tools'), $log_url, 'mxp_feedback_open_log');
		}
		if ($video_url !== '') {
			$actions[] = $this->slack_button(__('Open Recording', 'mxp-dev-tools'), $video_url, 'mxp_feedback_open_video');
		}
		if (!empty($actions)) {
			$blocks[] = array(
				'type' => 'actions',
				'elements' => array_slice($actions, 0, 5),
			);
		}
		$blocks[] = array(
			'type' => 'context',
			'elements' => array(array(
				'type' => 'mrkdwn',
				'text' => $this->slack_mrkdwn('MXP Feedback Reporter ' . self::VERSION . __(' · Files are stored in the local WordPress log. Slack incoming webhook provides file links as text and does not use an image block.', 'mxp-dev-tools'), 300),
			)),
		);
		return array(
			/* translators: 1: trace ID, 2: user-submitted report message. */
			'text' => $this->slack_text(sprintf(__('Website Issue Report %1$s: %2$s', 'mxp-dev-tools'), $trace_id, $message), 3000),
			'mrkdwn' => true,
			'blocks' => $blocks,
		);
	}

	private function slack_fields($trace_id, $log) {
		$context = isset($log['client']['context']) && is_array($log['client']['context']) ? $log['client']['context'] : array();
		$console_errors = isset($context['consoleerrors']) && is_array($context['consoleerrors']) ? $context['consoleerrors'] : array();
		if (empty($console_errors) && isset($context['consoleErrors']) && is_array($context['consoleErrors'])) {
			$console_errors = $context['consoleErrors'];
		}
		$client_bits = array(
			'Viewport: ' . $log['client']['viewport'],
			'Screen: ' . $log['client']['screen'],
			'DPR: ' . $log['client']['device_pixel_ratio'],
		);
		if (!empty($context['language'])) {
			$client_bits[] = 'Lang: ' . $context['language'];
		}
		if (!empty($context['timezone'])) {
			$client_bits[] = 'TZ: ' . $context['timezone'];
		}
		$request_bits = array(
			'IP: ' . $log['request']['ip'],
			'Referer: ' . ($log['request']['referer'] ?: '-'),
			'UA: ' . $log['request']['user_agent'],
		);
		$seo_bits = $this->seo_context_lines(isset($context['seo']) && is_array($context['seo']) ? $context['seo'] : array());
		$screenshot_value = !empty($log['files']['screenshot']) ? ($this->public_report_file_url($log['files']['screenshot'], array('png', 'jpg', 'jpeg', 'webp')) ?: $log['files']['screenshot']) : '-';
		$video_value = !empty($log['files']['video']) ? ($this->public_report_file_url($log['files']['video'], array('webm', 'mp4', 'mov')) ?: $log['files']['video']) : '-';
		return array(
			$this->slack_field('Trace ID', $trace_id),
			$this->slack_field(__('Page', 'mxp-dev-tools'), trim((string) $log['page_title']) !== '' ? $log['page_title'] . "\n" . $log['page_url'] : $log['page_url']),
			$this->slack_field(__('Site', 'mxp-dev-tools'), isset($log['site_url']) ? $log['site_url'] : home_url('/')),
			$this->slack_field(__('Reporter', 'mxp-dev-tools'), $log['user']['login'] . ' (#' . $log['user']['id'] . ')' . "\n" . $log['user']['email']),
			$this->slack_field(__('Roles', 'mxp-dev-tools'), implode(', ', $log['user']['roles'])),
			$this->slack_field(__('Device/Screen', 'mxp-dev-tools'), implode("\n", $client_bits)),
			$this->slack_field(__('Request Details', 'mxp-dev-tools'), implode("\n", $request_bits)),
			$this->slack_field('SEO', empty($seo_bits) ? '-' : implode("\n", $seo_bits)),
			$this->slack_field('Console errors', empty($console_errors) ? '-' : implode("\n", array_slice(array_map('strval', $console_errors), -5))),
			$this->slack_field('Log', $this->log_admin_url($log) ?: (isset($log['files']['log']) ? $log['files']['log'] : '-')),
			$this->slack_field('Screenshot', $screenshot_value),
			$this->slack_field('Video', $video_value),
		);
	}

	private function slack_field($label, $value) {
		$value = trim((string) $value);
		return array(
			'type' => 'mrkdwn',
			'text' => $this->slack_mrkdwn('*' . $label . "*\n" . ($value === '' ? '-' : $value), 2000),
		);
	}

	private function slack_button($label, $url, $action_id) {
		return array(
			'type' => 'button',
			'text' => array(
				'type' => 'plain_text',
				'text' => $this->slack_text($label, 75),
				'emoji' => true,
			),
			'url' => esc_url_raw($url),
			'action_id' => sanitize_key($action_id),
		);
	}

	private function slack_mrkdwn($value, $limit) {
		$value = $this->slack_text($value, $limit);
		$value = str_replace('@', '@' . html_entity_decode('&#8203;', ENT_NOQUOTES, 'UTF-8'), $value);
		return str_replace(array('&', '<', '>'), array('&amp;', '&lt;', '&gt;'), $value);
	}

	private function slack_text($value, $limit) {
		$value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value);
		return $this->discord_trim($value, $limit);
	}

	private function message_url($url) {
		$url = esc_url_raw((string) $url);
		return preg_match('#^https?://#i', $url) ? $url : '';
	}

	private function log_admin_url($log, $anchor = '') {
		if (!isset($log['files']['log'])) {
			return '';
		}
		$relative = $this->sanitize_relative_path($log['files']['log']);
		if ($relative === '') {
			return '';
		}
		$url = add_query_arg(array(
			'page' => 'mxp-feedback-reporter-logs',
			'log' => $relative,
		), admin_url('tools.php'));
		$anchor = sanitize_key((string) $anchor);
		return $anchor === '' ? $url : $url . '#' . $anchor;
	}

	private function public_report_file_url($relative, $allowed_extensions) {
		$relative = $this->sanitize_report_relative_file($relative, $allowed_extensions);
		if ($relative === '' || $this->absolute_report_file_path($relative, $allowed_extensions) === '') {
			return '';
		}
		if (trim((string) MDT_FEEDBACK_REPORTER_LOG_DIR) !== '') {
			return '';
		}
		$uploads = wp_upload_dir(null, false);
		if (empty($uploads['baseurl'])) {
			return '';
		}
		return esc_url_raw(trailingslashit($uploads['baseurl']) . 'mxp-dev-tools/feedback-reporter/' . ltrim($relative, '/'));
	}

	private function discord_content($message, $trace_id, $log) {
		$page_url = $this->message_url(isset($log['page_url']) ? $log['page_url'] : '');
		$content = __('🧭 **Website Issue Report** `', 'mxp-dev-tools') . $trace_id . "`\n" . $this->discord_trim($message, 900) . ($page_url !== '' ? "\n\n<" . $page_url . ">" : '');
		return $this->discord_trim($content, 1900);
	}

	private function discord_description($message) {
		return $this->discord_trim(__('**User Description**
', 'mxp-dev-tools') . $message, 1800);
	}

	private function discord_embed_fields($trace_id, $log) {
		$context = isset($log['client']['context']) && is_array($log['client']['context']) ? $log['client']['context'] : array();
		$console_errors = isset($context['consoleerrors']) && is_array($context['consoleerrors']) ? $context['consoleerrors'] : array();
		if (empty($console_errors) && isset($context['consoleErrors']) && is_array($context['consoleErrors'])) {
			$console_errors = $context['consoleErrors'];
		}
		$client_bits = array(
			'Viewport: ' . $log['client']['viewport'],
			'Screen: ' . $log['client']['screen'],
			'DPR: ' . $log['client']['device_pixel_ratio'],
		);
		if (!empty($context['language'])) {
			$client_bits[] = 'Lang: ' . $context['language'];
		}
		if (!empty($context['timezone'])) {
			$client_bits[] = 'TZ: ' . $context['timezone'];
		}
		$seo_bits = $this->seo_context_lines(isset($context['seo']) && is_array($context['seo']) ? $context['seo'] : array());
		$request_bits = array(
			'IP: ' . $log['request']['ip'],
			'Referer: ' . ($log['request']['referer'] ?: '-'),
			'UA: ' . $log['request']['user_agent'],
		);
		$fields = array(
			array('name' => __('Page', 'mxp-dev-tools'), 'value' => $this->discord_field_value($log['page_title'] . "\n" . $log['page_url']), 'inline' => false),
			array('name' => 'SEO', 'value' => $this->discord_field_value(empty($seo_bits) ? '-' : implode("\n", $seo_bits)), 'inline' => false),
			array('name' => __('Site', 'mxp-dev-tools'), 'value' => $this->discord_field_value($log['site_url']), 'inline' => true),
			array('name' => __('Reporter', 'mxp-dev-tools'), 'value' => $this->discord_field_value($log['user']['login'] . ' (#' . $log['user']['id'] . ")\n" . $log['user']['email']), 'inline' => true),
			array('name' => __('Roles', 'mxp-dev-tools'), 'value' => $this->discord_field_value(implode(', ', $log['user']['roles'])), 'inline' => true),
			array('name' => __('Device/Screen', 'mxp-dev-tools'), 'value' => $this->discord_field_value(implode("\n", $client_bits)), 'inline' => true),
			array('name' => __('Request Details', 'mxp-dev-tools'), 'value' => $this->discord_field_value(implode("\n", $request_bits)), 'inline' => false),
			array('name' => 'Console errors', 'value' => $this->discord_field_value(empty($console_errors) ? '-' : implode("\n", array_slice(array_map('strval', $console_errors), -5))), 'inline' => false),
			array('name' => 'Trace ID', 'value' => $this->discord_field_value($trace_id), 'inline' => true),
			array('name' => 'Log', 'value' => $this->discord_field_value($this->log_admin_url($log) ?: $log['files']['log']), 'inline' => false),
		);
		if (!empty($log['files']['video'])) {
			$fields[] = array('name' => 'Video', 'value' => $this->discord_field_value($this->public_report_file_url($log['files']['video'], array('webm', 'mp4', 'mov')) ?: $log['files']['video']), 'inline' => false);
		}
		return $this->discord_budget_fields($fields, 3800);
	}

	private function seo_context_lines($seo) {
		$mapping = array(
			'documenttitle' => 'Title',
			'metatitle' => 'Meta title',
			'description' => 'Description',
			'robots' => 'Robots',
			'canonical' => 'Canonical',
			'ogtitle' => 'OG title',
			'ogdescription' => 'OG desc',
			'ogurl' => 'OG URL',
			'ogtype' => 'OG type',
			'ogimage' => 'OG image',
			'twittercard' => 'Twitter card',
			'twittertitle' => 'Twitter title',
			'twitterdescription' => 'Twitter desc',
			'twitterimage' => 'Twitter image',
		);
		$lines = array();
		foreach ($mapping as $key => $label) {
			if (!empty($seo[$key])) {
				$lines[] = $label . ': ' . $seo[$key];
			}
		}
		if (!empty($seo['h1']) && is_array($seo['h1'])) {
			$lines[] = 'H1: ' . implode(' | ', array_slice(array_map('strval', $seo['h1']), 0, 5));
		}
		if (!empty($seo['jsonldtypes']) && is_array($seo['jsonldtypes'])) {
			$lines[] = 'JSON-LD: ' . implode(', ', array_slice(array_map('strval', $seo['jsonldtypes']), 0, 10));
		}
		return $lines;
	}

	private function discord_budget_fields($fields, $budget) {
		$output = array();
		$remaining = max(0, (int) $budget);
		foreach ($fields as $field) {
			if (count($output) >= 25 || $remaining <= 0) {
				break;
			}
			$name = $this->discord_trim(isset($field['name']) ? $field['name'] : '-', 256);
			$name_length = $this->discord_length($name);
			$remaining -= $name_length;
			if ($remaining <= 0) {
				break;
			}
			$value_limit = min(1000, $remaining);
			$value = $this->discord_trim(isset($field['value']) ? $field['value'] : '-', $value_limit);
			$value_length = $this->discord_length($value);
			$remaining -= $value_length;
			$output[] = array(
				'name' => $name,
				'value' => $value === '' ? '-' : $value,
				'inline' => !empty($field['inline']),
			);
		}
		return $output;
	}

	private function discord_field_value($value) {
		return $this->discord_trim(trim((string) $value) === '' ? '-' : (string) $value, 1000);
	}

	private function discord_trim($value, $limit) {
		$value = (string) $value;
		$limit = (int) $limit;
		if ($limit <= 0) {
			return '';
		}
		if ($limit === 1) {
			return $this->discord_length($value) > 1 ? '…' : $value;
		}
		if (function_exists('mb_strlen') && function_exists('mb_substr')) {
			return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1) . '…' : $value;
		}
		return strlen($value) > $limit ? substr($value, 0, $limit - 1) . '…' : $value;
	}

	private function discord_length($value) {
		$value = (string) $value;
		return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
	}

	private function image_content_type($filename) {
		$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		if ($extension === 'jpg' || $extension === 'jpeg') {
			return 'image/jpeg';
		}
		if ($extension === 'webp') {
			return 'image/webp';
		}
		return 'image/png';
	}

	private function video_content_type($filename) {
		$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		if ($extension === 'mp4') {
			return 'video/mp4';
		}
		if ($extension === 'mov') {
			return 'video/quicktime';
		}
		return 'video/webm';
	}

	public function validate_webhook_url($url) {
		$url = trim((string) $url);
		$override = apply_filters('mxp_feedback_reporter_validate_webhook_url', null, $url);
		if ($override !== null) {
			return $override === true ? true : $override;
		}
		$parts = wp_parse_url($url);
		$scheme = is_array($parts) && !empty($parts['scheme']) ? strtolower($parts['scheme']) : '';
		$require_https = (bool) MDT_FEEDBACK_REPORTER_WEBHOOK_REQUIRE_HTTPS;
		if (!is_array($parts) || empty($parts['host']) || ($require_https && $scheme !== 'https') || (!$require_https && !in_array($scheme, array('http', 'https'), true))) {
			return new \WP_Error('bad_webhook_url', $require_https ? __('Webhook URL must use https.', 'mxp-dev-tools') : __('Webhook URL must use http or https.', 'mxp-dev-tools'));
		}
		$host = $parts['host'];
		$ips = $this->resolve_host_ips($host);
		if (empty($ips)) {
			return new \WP_Error('webhook_dns_failed', __('Webhook host could not be resolved.', 'mxp-dev-tools'));
		}
		foreach ($ips as $ip) {
			if (!$this->public_ip_allowed($ip)) {
				return new \WP_Error('webhook_private_ip', __('Webhook cannot point to a private/reserved IP.', 'mxp-dev-tools'));
			}
		}
		return true;
	}

	private function resolve_host_ips($host) {
		$ips = array();
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return array($host);
		}
		$v4 = function_exists('gethostbynamel') ? @gethostbynamel($host) : array();
		if (is_array($v4)) {
			$ips = array_merge($ips, $v4);
		}
		if (function_exists('dns_get_record')) {
			$records = @dns_get_record($host, DNS_AAAA);
			if (is_array($records)) {
				foreach ($records as $record) {
					if (!empty($record['ipv6'])) {
						$ips[] = $record['ipv6'];
					}
				}
			}
		}
		return array_values(array_unique($ips));
	}

	private function public_ip_allowed($ip) {
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
		}
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
		}
		return false;
	}

}
