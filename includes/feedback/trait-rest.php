<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTFeedbackRest {
	public function register_rest_routes() {
		$this->rest_permission_callback = apply_filters('mxp_feedback_reporter_rest_permission_callback', '__return_true', $this);
		MDTFeedbackRestTransport::register_routes($this, array($this, 'authorize_rest_route'));
	}

	public function authorize_rest_route($request) {
		$extension_permission = call_user_func($this->rest_permission_callback, $request);
		if (is_wp_error($extension_permission) || false === $extension_permission || null === $extension_permission) {
			return $extension_permission;
		}
		return $this->authorize_enabled_feedback_request($request);
	}

	public function handle_pow_challenge($request) {
		$authorization = $this->authorize_enabled_feedback_request($request);
		if (is_wp_error($authorization)) {
			return $authorization;
		}
		$is_anonymous = !is_user_logged_in();

		return MDTFeedbackRestTransport::no_cache_response($this->pow->issue_challenge(
			$is_anonymous,
			$this->feedback_pow_actor($is_anonymous)
		));
	}

	public function handle_feedback_report($request) {
		$authorization = $this->authorize_enabled_feedback_request($request);
		if (is_wp_error($authorization)) {
			return $authorization;
		}
		$is_anonymous = !is_user_logged_in();

		$proof = $this->pow->validate_submission(
			$request,
			$is_anonymous,
			$this->feedback_pow_actor($is_anonymous)
		);
		if (is_wp_error($proof)) {
			return $proof;
		}

		$rate = $is_anonymous
			? $this->check_anonymous_rate_limit($request)
			: $this->check_rate_limit(get_current_user_id());
		if (is_wp_error($rate)) {
			return $this->rest_error($rate->get_error_code(), $rate->get_error_message(), 429);
		}

		$webhook_url = $this->configured_webhook_url();
		if ($webhook_url !== '') {
			$webhook_validation = $this->validate_webhook_url($webhook_url);
			if (is_wp_error($webhook_validation)) {
				return $this->rest_error($webhook_validation->get_error_code(), $webhook_validation->get_error_message(), 400);
			}
		}

		$message = sanitize_textarea_field((string) $request->get_param(MDTFeedbackProtocol::MESSAGE_FIELD));
		if ($message === '') {
			return $this->rest_error('empty_message', __('Please describe the issue.', 'mxp-dev-tools'), 400);
		}
		if (function_exists('mb_strlen') ? mb_strlen($message) > MDT_FEEDBACK_REPORTER_MAX_MESSAGE_LENGTH : strlen($message) > MDT_FEEDBACK_REPORTER_MAX_MESSAGE_LENGTH) {
			return $this->rest_error('message_too_long', __('The issue description is too long.', 'mxp-dev-tools'), 400);
		}

		$file = $this->get_screenshot_file($request);
		if (is_wp_error($file)) {
			return $this->rest_error($file->get_error_code(), $file->get_error_message(), 400);
		}

		$prepared_file = $this->prepare_screenshot_file($file, $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_IMAGE_BYTES) : null);
		if (is_wp_error($prepared_file)) {
			return $this->rest_error($prepared_file->get_error_code(), $prepared_file->get_error_message(), 400);
		}

		$video_file = $this->get_video_file($request);
		if (is_wp_error($video_file)) {
			return $this->rest_error($video_file->get_error_code(), $video_file->get_error_message(), 400);
		}
		$prepared_video = null;
		if (is_array($video_file)) {
			if ($is_anonymous && !MDT_FEEDBACK_REPORTER_ANON_ALLOW_VIDEO) {
				return $this->rest_error('anonymous_video_disabled', __('Video uploads are not available for anonymous reports.', 'mxp-dev-tools'), 403);
			}
			$prepared_video = $this->prepare_video_file($video_file, $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_BYTES) : null, $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_SECONDS) : null);
			if (is_wp_error($prepared_video)) {
				return $this->rest_error($prepared_video->get_error_code(), $prepared_video->get_error_message(), 400);
			}
		}

		$trace_id = $this->generate_trace_id();
		$paths = $this->store_screenshot($prepared_file['path'], $trace_id, $prepared_file['extension']);
		if (!empty($prepared_file['temporary'])) {
			@unlink($prepared_file['path']);
		}
		if (is_wp_error($paths)) {
			return $this->rest_error($paths->get_error_code(), $paths->get_error_message(), 500);
		}
		$video_relative = '';
		if (is_array($prepared_video)) {
			$video_paths = $this->store_report_attachment($prepared_video['path'], $paths, 'recording', $prepared_video['extension']);
			if (is_wp_error($video_paths)) {
				return $this->rest_error($video_paths->get_error_code(), $video_paths->get_error_message(), 500);
			}
			$video_relative = $video_paths['relative'];
		}


		$log = $this->build_log($request, $trace_id, $message, $paths['relative'], $paths['log_relative'], $video_relative, $is_anonymous);
		$log['webhook'] = $this->webhook_pending_result($webhook_url);
		if ($this->protection_warning !== '') {
			$log['protection_warning'] = $this->protection_warning;
		}
		$this->write_json_log($paths['log_absolute'], $log);

		$webhook_result = $webhook_url === '' ? $this->webhook_skipped_result(__('Webhook URL is not configured.', 'mxp-dev-tools')) : $this->send_webhook($trace_id, $message, $paths['absolute'], $request, $log);
		$log['webhook'] = $webhook_result;
		$this->write_json_log($paths['log_absolute'], $log);

		if ($webhook_url !== '' && empty($webhook_result['success'])) {
			return $this->rest_error('webhook_failed', __('The report was saved, but webhook delivery failed.', 'mxp-dev-tools'), 502, array(
				'trace_id' => $trace_id,
				'status_code' => $webhook_result['status_code'],
			));
		}

		return rest_ensure_response(array(
			'success' => true,
			'trace_id' => $trace_id,
		));
	}

	private function authorize_enabled_feedback_request($request) {
		if (!MDT_FEEDBACK_REPORTER_ENABLE) {
			return $this->rest_error('reporter_disabled', __('Issue reporting is disabled.', 'mxp-dev-tools'), 403);
		}
		return $this->authorize_feedback_request($request, !is_user_logged_in());
	}

	private function verify_rest_nonce($request) {
		$nonce = (string) $request->get_param(MDTFeedbackProtocol::NONCE_FIELD);
		if ($nonce === '' && isset($_SERVER['HTTP_X_WP_NONCE'])) {
			$nonce = (string) $_SERVER['HTTP_X_WP_NONCE'];
		}
		return $nonce !== '' && (bool) wp_verify_nonce($nonce, 'wp_rest');
	}

	private function authorize_feedback_request($request, $is_anonymous) {
		if ($is_anonymous) {
			return $this->verify_anonymous_request($request);
		}
		if (!$this->verify_rest_nonce($request)) {
			return new \WP_Error('bad_nonce', __('Refresh the page and try again.', 'mxp-dev-tools'), array('status' => 403));
		}
		if (!$this->current_user_allowed()) {
			return new \WP_Error('forbidden_user', __('This account does not have permission to submit reports.', 'mxp-dev-tools'), array('status' => 403));
		}
		return true;
	}

	private function verify_anonymous_request($request) {
		if (!MDT_FEEDBACK_REPORTER_ALLOW_ANONYMOUS) {
			return new \WP_Error('anonymous_disabled', __('Anonymous reporting is disabled.', 'mxp-dev-tools'), array('status' => 401));
		}
		$honeypot_field = (string) MDT_FEEDBACK_REPORTER_ANON_HONEYPOT_FIELD;
		if ($honeypot_field !== '' && trim((string) $request->get_param($honeypot_field)) !== '') {
			return new \WP_Error('spam_rejected', __('Report validation failed.', 'mxp-dev-tools'), array('status' => 403));
		}
		if (!$this->request_from_same_origin()) {
			return new \WP_Error('bad_origin', __('Report origin validation failed.', 'mxp-dev-tools'), array('status' => 403));
		}
		$page_url = esc_url_raw((string) $request->get_param(MDTFeedbackProtocol::PAGE_URL_FIELD));
		if (!$this->anonymous_page_url_allowed($page_url)) {
			return new \WP_Error('bad_page_url', __('Anonymous reports are not allowed on this page.', 'mxp-dev-tools'), array('status' => 403));
		}
		return true;
	}

	private function feedback_pow_actor($is_anonymous) {
		return $is_anonymous ? $this->get_request_ip() : (string) get_current_user_id();
	}

	private function request_from_same_origin() {
		$source = '';
		if (!empty($_SERVER['HTTP_ORIGIN'])) {
			$source = (string) wp_unslash($_SERVER['HTTP_ORIGIN']);
		} elseif (!empty($_SERVER['HTTP_REFERER'])) {
			$source = (string) wp_unslash($_SERVER['HTTP_REFERER']);
		}
		if ($source === '') {
			return false;
		}
		return $this->url_same_origin($source, home_url('/'));
	}

	private function anonymous_page_url_allowed($page_url) {
		if ($page_url === '' || !$this->url_same_origin($page_url, home_url('/'))) {
			return false;
		}
		$parsed = wp_parse_url($page_url);
		$path = $this->normalize_url_path(is_array($parsed) && isset($parsed['path']) ? $parsed['path'] : '/');
		$admin_path = $this->normalize_url_path($this->url_path(admin_url()));
		$login_path = $this->normalize_url_path($this->url_path(wp_login_url()));
		if ($this->path_prefix_match($path, $admin_path) || $this->path_prefix_match($path, $login_path)) {
			return false;
		}
		return $this->request_path_allowed($this->path_relative_to_home($path));
	}

	private function url_path($url) {
		$parsed = wp_parse_url($url);
		return is_array($parsed) && isset($parsed['path']) ? $parsed['path'] : '/';
	}

	private function normalize_url_path($path) {
		$path = '/' . ltrim((string) $path, '/');
		for ($i = 0; $i < 3; $i++) {
			$decoded = rawurldecode($path);
			if ($decoded === $path) {
				break;
			}
			$path = $decoded;
		}
		$path = str_replace('\\', '/', $path);
		$segments = explode('/', $path);
		$normalized = array();
		foreach ($segments as $segment) {
			if ($segment === '' || $segment === '.') {
				continue;
			}
			if ($segment === '..') {
				array_pop($normalized);
				continue;
			}
			$normalized[] = $segment;
		}
		return '/' . implode('/', $normalized);
	}

	private function path_relative_to_home($path) {
		$path = '/' . ltrim((string) $path, '/');
		$home_path = untrailingslashit($this->url_path(home_url('/')));
		if ($home_path !== '' && $home_path !== '/' && ($path === $home_path || strpos($path, $home_path . '/') === 0)) {
			$path = substr($path, strlen($home_path));
			$path = $path === '' ? '/' : $path;
		}
		return '/' . ltrim($path, '/');
	}

	private function url_same_origin($url, $base_url) {
		$url_parts = wp_parse_url($url);
		$base_parts = wp_parse_url($base_url);
		if (!is_array($url_parts) || !is_array($base_parts)) {
			return false;
		}
		$scheme = isset($url_parts['scheme']) ? strtolower($url_parts['scheme']) : '';
		$base_scheme = isset($base_parts['scheme']) ? strtolower($base_parts['scheme']) : '';
		$host = isset($url_parts['host']) ? strtolower($url_parts['host']) : '';
		$base_host = isset($base_parts['host']) ? strtolower($base_parts['host']) : '';
		$port = isset($url_parts['port']) ? (int) $url_parts['port'] : ($scheme === 'https' ? 443 : 80);
		$base_port = isset($base_parts['port']) ? (int) $base_parts['port'] : ($base_scheme === 'https' ? 443 : 80);
		return $scheme !== '' && $scheme === $base_scheme && $host !== '' && $host === $base_host && $port === $base_port;
	}

	public function current_user_allowed($user = null) {
		$user = $user instanceof \WP_User ? $user : wp_get_current_user();
		if (!$user || empty($user->ID)) {
			return false;
		}
		$user_id = (int) $user->ID;
		if (in_array($user_id, array_map('intval', $this->constant_array('MDT_FEEDBACK_REPORTER_DENIED_USER_IDS')), true)) {
			return false;
		}
		if (in_array($user_id, array_map('intval', $this->constant_array('MDT_FEEDBACK_REPORTER_ALLOWED_USER_IDS')), true)) {
			return true;
		}
		$allowed_roles = array_map('strval', $this->constant_array('MDT_FEEDBACK_REPORTER_ALLOWED_ROLES'));
		return count(array_intersect($allowed_roles, (array) $user->roles)) > 0;
	}

	public function request_path_allowed($path) {
		$path = '/' . ltrim((string) $path, '/');
		foreach ($this->constant_array('MDT_FEEDBACK_REPORTER_DENIED_PATHS') as $denied) {
			if ($this->path_prefix_match($path, $denied)) {
				return false;
			}
		}
		$allowed = $this->constant_array('MDT_FEEDBACK_REPORTER_ALLOWED_PATHS');
		if (empty($allowed)) {
			return true;
		}
		foreach ($allowed as $prefix) {
			if ($this->path_prefix_match($path, $prefix)) {
				return true;
			}
		}
		return false;
	}

	private function path_prefix_match($path, $prefix) {
		$prefix = '/' . ltrim((string) $prefix, '/');
		$prefix = rtrim($prefix, '/');
		if ($prefix === '') {
			$prefix = '/';
		}
		return $prefix === '/' || $path === $prefix || strpos($path, $prefix . '/') === 0;
	}

	private function current_request_path() {
		$uri = isset($_SERVER['REQUEST_URI']) ? rawurldecode((string) $_SERVER['REQUEST_URI']) : '/';
		$parsed = wp_parse_url($uri);
		return is_array($parsed) && isset($parsed['path']) ? $parsed['path'] : '/';
	}

	private function check_rate_limit($user_id) {
		$window = max(1, (int) MDT_FEEDBACK_REPORTER_RATE_LIMIT_WINDOW);
		$max = max(1, (int) MDT_FEEDBACK_REPORTER_RATE_LIMIT_MAX);
		$key = 'mxp_feedback_rate_' . (int) $user_id;
		$hits = get_transient($key);
		$hits = is_array($hits) ? array_map('intval', $hits) : array();
		$now = time();
		$hits = array_values(array_filter($hits, function($ts) use ($now, $window) {
			return $ts > ($now - $window);
		}));
		if (count($hits) >= $max) {
			return new \WP_Error('rate_limited', __('Too many reports. Try again later.', 'mxp-dev-tools'));
		}
		$hits[] = $now;
		set_transient($key, $hits, $window);
		return true;
	}


	private function anonymous_rate_key() {
		return 'mxp_feedback_anon_rate_' . md5($this->get_request_ip());
	}

	private function site_anonymous_rate_key() {
		return 'mxp_feedback_anon_rate_site';
	}

	private function check_rate_limit_key($key, $window, $max) {
		$hits = get_transient($key);
		$hits = is_array($hits) ? array_map('intval', $hits) : array();
		$now = time();
		$hits = array_values(array_filter($hits, function($ts) use ($now, $window) {
			return $ts > ($now - $window);
		}));
		if (count($hits) >= $max) {
			return new \WP_Error('rate_limited', __('Too many reports. Try again later.', 'mxp-dev-tools'));
		}
		$hits[] = $now;
		set_transient($key, $hits, $window);
		return true;
	}
	private function check_anonymous_rate_limit($request) {
		$window = max(1, (int) MDT_FEEDBACK_REPORTER_ANON_RATE_LIMIT_WINDOW);
		$max = max(1, (int) MDT_FEEDBACK_REPORTER_ANON_RATE_LIMIT_MAX);
		$ip_rate = $this->check_rate_limit_key($this->anonymous_rate_key(), $window, $max);
		if (is_wp_error($ip_rate)) {
			return $ip_rate;
		}
		return $this->check_rate_limit_key($this->site_anonymous_rate_key(), $window, max($max, $max * 10));
	}
}
