<?php
/**
 * Cache-safe honeypot token, rendering, and validation core.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTHoneypot {
	const AJAX_ACTION = 'mxp_honeypot_token';
	const SCRIPT_HANDLE = 'mxp-dev-tools-honeypot';
	const SCRIPT_VERSION = MDTAssetVersions::HONEYPOT;
	const POW_TOKEN_VERSION = 'v4';
	const ACTION_FIELD = 'mxp_hp_action';
	const TOKEN_FIELD = 'mxp_hp_token';
	const POW_FIELD = 'mxp_hp_pow';

	private const DEFAULT_EXCLUDED_PAYLOAD_FIELDS = array(
		'g-recaptcha-response',
		'h-captcha-response',
		'cf-turnstile-response',
		'_wpcf7_recaptcha_response',
		'wpcloud_bb_session',
	);

	private $actions = array();

	public function __construct() {
		add_action('wp_ajax_' . self::AJAX_ACTION, array($this, 'ajax_issue_token'));
		add_action('wp_ajax_nopriv_' . self::AJAX_ACTION, array($this, 'ajax_issue_token'));
	}

	/**
	 * Registers one integration action and its optional context validator.
	 *
	 * Actions without a validator only accept an empty context. A validator
	 * receives the normalized context and must return true to allow it.
	 */
	public function register_action($action, $context_validator = null) {
		if (!$this->valid_action_name($action) || array_key_exists($action, $this->actions)) {
			return false;
		}
		if (null !== $context_validator && !is_callable($context_validator)) {
			return false;
		}
		$this->actions[$action] = $context_validator;
		return true;
	}

	public function render_fields($action, $context = '') {
		if (!$this->context_is_allowed($action, $context)) {
			return '';
		}

		$token = $this->issue_token($action, $context);
		$this->enqueue_script();
		$endpoint = admin_url('admin-ajax.php');
		$worker_url = add_query_arg('ver', self::SCRIPT_VERSION, plugins_url('assets/js/honeypot/pow-worker.js', __FILE__));
		$excluded_fields_json = wp_json_encode($this->excluded_payload_fields($action, $context));
		$hidden_style = 'position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);clip-path:inset(50%);white-space:nowrap;';

		$html = '<span data-mxp-honeypot="1" data-endpoint="' . esc_url($endpoint) . '" data-form-action="' . esc_attr($action) . '" data-form-context="' . esc_attr($context) . '" data-server-time="' . esc_attr($token['server_time']) . '" data-issued-at="' . esc_attr($token['issued_at']) . '" data-min-submit-at="' . esc_attr($token['min_submit_at']) . '" data-expires-at="' . esc_attr($token['expires_at']) . '" data-pow-required="1" data-pow-difficulty="' . esc_attr($token['pow_difficulty']) . '" data-pow-worker="' . esc_url($worker_url) . '" data-excluded-payload-fields="' . esc_attr($excluded_fields_json) . '" data-pow-pending-text="' . esc_attr__('Completing security verification. Please wait...', 'mxp-dev-tools') . '" data-pow-error-text="' . esc_attr__('Security verification could not be completed. Please try again.', 'mxp-dev-tools') . '">';
		$html .= '<input type="hidden" name="' . esc_attr(self::ACTION_FIELD) . '" value="' . esc_attr($action) . '" />';
		$html .= '<input type="hidden" name="' . esc_attr(self::TOKEN_FIELD) . '" value="' . esc_attr($token['token']) . '" />';
		$html .= '<input type="hidden" name="' . esc_attr(self::POW_FIELD) . '" value="" />';
		$html .= '<span data-mxp-pow-status="1" role="status" aria-live="polite" style="' . esc_attr($hidden_style) . '"></span>';
		$html .= '<span style="' . esc_attr($hidden_style) . '" aria-hidden="true">';
		$html .= '<label>Contact email <input type="text" name="' . esc_attr($token['honeypot_field']) . '" value="" tabindex="-1" autocomplete="off" /></label>';
		$html .= '</span></span>';
		return $html;
	}

	/**
	 * Validates submitted honeypot fields without deciding response semantics.
	 *
	 * Integrations can translate WP_Error into an HTTP 403, a form validation
	 * error, or the host plugin's native spam status.
	 */
	public function validate_submission($expected_action, $expected_context = '', $submission = null) {
		if (!$this->context_is_allowed($expected_action, $expected_context)) {
			return $this->validation_error('mxp_honeypot_action_disabled');
		}
		if (null === $submission) {
			$submission = $_POST;
		}
		if (!is_array($submission)) {
			return $this->validation_error('mxp_honeypot_submission_invalid');
		}
		if (!isset($submission[self::ACTION_FIELD]) || !is_string($submission[self::ACTION_FIELD])) {
			return $this->validation_error('mxp_honeypot_action_missing');
		}

		$posted_action = wp_unslash($submission[self::ACTION_FIELD]);
		if ($expected_action !== $posted_action) {
			return $this->validation_error('mxp_honeypot_action_mismatch');
		}
		if (!isset($submission[self::TOKEN_FIELD]) || !is_string($submission[self::TOKEN_FIELD])) {
			return $this->validation_error('mxp_honeypot_token_missing');
		}

		$token = wp_unslash($submission[self::TOKEN_FIELD]);
		if (1024 < strlen($token)) {
			return $this->validation_error('mxp_honeypot_token_format');
		}
		$parts = explode('|', $token);
		if (8 !== count($parts)) {
			return $this->validation_error('mxp_honeypot_token_format');
		}

		list($version, $token_action, $token_context, $issued_at_raw, $expires_at_raw, $difficulty_raw, $nonce, $signature) = $parts;
		if (self::POW_TOKEN_VERSION !== $version || $expected_action !== $token_action || $expected_context !== $token_context) {
			return $this->validation_error('mxp_honeypot_token_scope');
		}
		if (1 !== preg_match('/\A[0-9]{1,12}\z/', $issued_at_raw)
			|| 1 !== preg_match('/\A[0-9]{1,12}\z/', $expires_at_raw)
			|| 1 !== preg_match('/\A[0-9]{1,2}\z/', $difficulty_raw)
			|| 1 !== preg_match('/\A[A-Za-z0-9]{32}\z/', $nonce)) {
			return $this->validation_error('mxp_honeypot_token_format');
		}

		$signed_payload = implode('|', array_slice($parts, 0, 7));
		$expected_signature = wp_hash($signed_payload, 'nonce');
		if (!hash_equals($expected_signature, $signature)) {
			return $this->validation_error('mxp_honeypot_token_signature');
		}

		$issued_at = (int) $issued_at_raw;
		$expires_at = (int) $expires_at_raw;
		$difficulty = (int) $difficulty_raw;
		$now = time();
		if ($issued_at > $now
			|| $now - $issued_at < $this->minimum_seconds()
			|| $expires_at < $now
			|| $expires_at <= $issued_at
			|| $expires_at - $issued_at > $this->pow_maximum_seconds()
			|| $difficulty < 8
			|| $difficulty > 24) {
			return $this->validation_error('mxp_honeypot_token_age');
		}

		if (!isset($submission[self::POW_FIELD]) || !is_string($submission[self::POW_FIELD])) {
			return $this->validation_error('mxp_honeypot_pow_missing');
		}
		$counter_raw = wp_unslash($submission[self::POW_FIELD]);
		if (1 !== preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $counter_raw)
			|| 2147483647 < (float) $counter_raw) {
			return $this->validation_error('mxp_honeypot_pow_format');
		}

		$honeypot_field = $this->honeypot_field_name($nonce, $signature);
		if (!array_key_exists($honeypot_field, $submission) || !is_string($submission[$honeypot_field])) {
			return $this->validation_error('mxp_honeypot_field_missing');
		}
		if ('' !== wp_unslash($submission[$honeypot_field])) {
			return $this->validation_error('mxp_honeypot_field_filled');
		}

		$payload_hash = $this->submission_payload_hash($submission, $honeypot_field, $expected_action, $expected_context);
		if (is_wp_error($payload_hash)) {
			return $payload_hash;
		}
		$proof_hash = hash('sha256', $token . hex2bin($payload_hash) . pack('N', (int) $counter_raw), true);
		if (!$this->has_leading_zero_bits($proof_hash, $difficulty)) {
			return $this->validation_error('mxp_honeypot_pow_invalid');
		}
		return true;
	}

	public function ajax_issue_token() {
		if (!$this->is_post_request()) {
			$this->send_json(false, array('message' => 'Method not allowed.'), 405);
		}

		$action = isset($_POST['form_action']) && is_string($_POST['form_action'])
			? wp_unslash($_POST['form_action'])
			: '';
		$context = isset($_POST['form_context']) && is_string($_POST['form_context'])
			? wp_unslash($_POST['form_context'])
			: '';
		if (!$this->context_is_allowed($action, $context)) {
			$this->send_json(false, array('message' => 'Unsupported form action or context.'), 400);
		}

		$this->send_json(true, $this->issue_token($action, $context), 200);
	}

	private function send_json($success, $data, $status_code) {
		if (!headers_sent()) {
			status_header($status_code);
			nocache_headers();
			header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
			header('Content-Type: application/json; charset=' . get_option('blog_charset'));
		}
		echo wp_json_encode(array('success' => (bool) $success, 'data' => $data)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	private function issue_token($action, $context) {
		$issued_at = time();
		$expires_at = $issued_at + $this->pow_maximum_seconds();
		$difficulty = $this->pow_difficulty($action);
		$nonce = wp_generate_password(32, false, false);
		$payload = self::POW_TOKEN_VERSION . '|' . $action . '|' . $context . '|' . $issued_at . '|' . $expires_at . '|' . $difficulty . '|' . $nonce;
		$signature = wp_hash($payload, 'nonce');
		return array(
			'action' => $action,
			'context' => $context,
			'token' => $payload . '|' . $signature,
			'honeypot_field' => $this->honeypot_field_name($nonce, $signature),
			'server_time' => $issued_at,
			'issued_at' => $issued_at,
			'min_submit_at' => $issued_at + $this->minimum_seconds(),
			'expires_at' => $expires_at,
			'pow_required' => true,
			'pow_difficulty' => $difficulty,
		);
	}

	private function enqueue_script() {
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url('assets/js/honeypot/app.js', __FILE__),
			array(),
			self::SCRIPT_VERSION,
			true
		);
	}

	private function context_is_allowed($action, $context) {
		if (!$this->valid_action_name($action) || !$this->valid_context($context) || !array_key_exists($action, $this->actions)) {
			return false;
		}
		$validator = $this->actions[$action];
		if (null === $validator) {
			return '' === $context;
		}
		return true === $validator($context);
	}

	private function valid_action_name($action) {
		return is_string($action)
			&& 1 === preg_match('/\A[a-z0-9_-]{1,64}\z/', $action);
	}

	private function valid_context($context) {
		return is_string($context)
			&& 1 === preg_match('/\A[A-Za-z0-9_-]{0,96}\z/', $context);
	}

	private function honeypot_field_name($nonce, $signature) {
		return 'contact_email_' . substr(hash('sha256', $nonce . '|' . $signature), 0, 16);
	}

	private function minimum_seconds() {
		return max(0, (int) MDT_HONEYPOT_MIN_SECONDS);
	}

	/**
	 * Hashes every successful scalar control except the proof's own fields, the
	 * dynamic decoy, and trusted short-lived fields excluded for this action.
	 * File controls are intentionally outside this scalar payload contract;
	 * their accompanying form fields remain bound.
	 */
	private function submission_payload_hash($submission, $honeypot_field, $action, $context) {
		$entries = array();
		$excluded_fields = $this->excluded_payload_fields($action, $context);
		$submission = wp_unslash($submission);
		foreach ($submission as $name => $value) {
			$name = (string) $name;
			if ($this->is_internal_payload_field($name, $honeypot_field, $excluded_fields)) {
				continue;
			}
			if (!$this->flatten_payload_value($name, $value, $entries)) {
				return $this->validation_error('mxp_honeypot_pow_payload');
			}
		}

		usort($entries, array($this, 'compare_payload_entries'));
		$hash = hash_init('sha256');
		foreach ($entries as $entry) {
			$name = $entry[0];
			$value = $entry[1];
			hash_update($hash, strlen($name) . ':' . $name . ':' . strlen($value) . ':');
			hash_update($hash, $value);
		}
		return hash_final($hash);
	}

	private function is_internal_payload_field($name, $honeypot_field, $excluded_fields) {
		return self::ACTION_FIELD === $name
			|| self::TOKEN_FIELD === $name
			|| self::POW_FIELD === $name
			|| $honeypot_field === $name
			|| in_array($name, $excluded_fields, true);
	}

	/**
	 * Returns trusted top-level fields excluded from payload binding.
	 *
	 * @param string $action  Registered honeypot action.
	 * @param string $context Validated action context.
	 * @return string[]
	 */
	private function excluded_payload_fields($action, $context) {
		/**
		 * Filters trusted top-level fields excluded from payload binding.
		 *
		 * @param string[] $fields  Default excluded fields.
		 * @param string   $action  Registered honeypot action.
		 * @param string   $context Validated action context.
		 */
		$fields = apply_filters(
			'mxp_honeypot_excluded_payload_fields',
			self::DEFAULT_EXCLUDED_PAYLOAD_FIELDS,
			$action,
			$context
		);
		if (!is_array($fields)) {
			$fields = self::DEFAULT_EXCLUDED_PAYLOAD_FIELDS;
		}

		$normalized = array();
		foreach ($fields as $field) {
			if (!is_string($field) || '' === $field || 256 < strlen($field) || false !== strpos($field, "\0")) {
				continue;
			}
			if ($field !== wp_check_invalid_utf8($field)) {
				continue;
			}
			$bracket = strpos($field, '[');
			if (false !== $bracket) {
				$field = substr($field, 0, $bracket);
			}
			$field = str_replace(array(' ', '.'), '_', $field);
			if ('' === $field) {
				continue;
			}
			$normalized[$field] = true;
		}
		return array_keys($normalized);
	}

	private function flatten_payload_value($name, $value, &$entries) {
		if (is_string($value)) {
			$entries[] = array($name, str_replace(array("\r\n", "\r"), "\n", $value));
			return true;
		}
		if (!is_array($value)) {
			return false;
		}
		foreach ($value as $key => $child) {
			if (is_int($key)) {
				$child_name = $name . '[]';
			} else {
				$child_name = $name . '[' . (string) $key . ']';
			}
			if (!$this->flatten_payload_value($child_name, $child, $entries)) {
				return false;
			}
		}
		return true;
	}

	private function compare_payload_entries($left, $right) {
		$name_comparison = strcmp($left[0], $right[0]);
		return 0 !== $name_comparison ? $name_comparison : strcmp($left[1], $right[1]);
	}

	private function pow_difficulty($action) {
		$base = min(24, max(8, (int) MDT_HONEYPOT_POW_DIFFICULTY));
		return min(24, max(8, (int) apply_filters('mxp_honeypot_pow_difficulty', $base, $action)));
	}

	private function pow_maximum_seconds() {
		$configured = min(300, max(3, (int) MDT_HONEYPOT_POW_MAX_SECONDS));
		return max($this->minimum_seconds() + 1, $configured);
	}

	private function has_leading_zero_bits($hash, $difficulty) {
		$full_bytes = intdiv($difficulty, 8);
		for ($index = 0; $index < $full_bytes; $index++) {
			if (0 !== ord($hash[$index])) {
				return false;
			}
		}
		$remaining_bits = $difficulty % 8;
		if (0 === $remaining_bits) {
			return true;
		}
		$mask = (0xff << (8 - $remaining_bits)) & 0xff;
		return 0 === (ord($hash[$full_bytes]) & $mask);
	}

	private function validation_error($code) {
		return new \WP_Error($code, 'Invalid honeypot proof.', array('status' => 403));
	}

	private function is_post_request() {
		return isset($_SERVER['REQUEST_METHOD']) && 'POST' === $_SERVER['REQUEST_METHOD'];
	}
}
