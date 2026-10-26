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
	const SCRIPT_VERSION = '2.0.0';
	const TOKEN_VERSION = 'v2';
	const ACTION_FIELD = 'mxp_hp_action';
	const TOKEN_FIELD = 'mxp_hp_token';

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
		$style = 'position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);clip-path:inset(50%);white-space:nowrap;';

		$html = '<span data-mxp-honeypot="1" data-endpoint="' . esc_url($endpoint) . '" data-form-action="' . esc_attr($action) . '" data-form-context="' . esc_attr($context) . '" data-issued-at="' . esc_attr($token['issued_at']) . '" data-min-submit-at="' . esc_attr($token['min_submit_at']) . '" data-expires-at="' . esc_attr($token['expires_at']) . '">';
		$html .= '<input type="hidden" name="' . esc_attr(self::ACTION_FIELD) . '" value="' . esc_attr($action) . '" />';
		$html .= '<input type="hidden" name="' . esc_attr(self::TOKEN_FIELD) . '" value="' . esc_attr($token['token']) . '" />';
		$html .= '<span style="' . esc_attr($style) . '" aria-hidden="true">';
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
		if (768 < strlen($token)) {
			return $this->validation_error('mxp_honeypot_token_format');
		}
		$parts = explode('|', $token);
		if (6 !== count($parts)) {
			return $this->validation_error('mxp_honeypot_token_format');
		}
		list($version, $token_action, $token_context, $issued_at_raw, $nonce, $signature) = $parts;
		if (self::TOKEN_VERSION !== $version || $expected_action !== $token_action || $expected_context !== $token_context) {
			return $this->validation_error('mxp_honeypot_token_scope');
		}
		if (1 !== preg_match('/\A[0-9]{1,12}\z/', $issued_at_raw)) {
			return $this->validation_error('mxp_honeypot_token_time');
		}
		if (1 !== preg_match('/\A[A-Za-z0-9]{32}\z/', $nonce)) {
			return $this->validation_error('mxp_honeypot_token_nonce');
		}

		$payload = $version . '|' . $token_action . '|' . $token_context . '|' . $issued_at_raw . '|' . $nonce;
		$expected_signature = wp_hash($payload, 'nonce');
		if (!hash_equals($expected_signature, $signature)) {
			return $this->validation_error('mxp_honeypot_token_signature');
		}

		$elapsed = time() - (int) $issued_at_raw;
		if ($elapsed < $this->minimum_seconds() || $elapsed > $this->maximum_seconds()) {
			return $this->validation_error('mxp_honeypot_token_age');
		}

		$honeypot_field = $this->honeypot_field_name($nonce, $signature);
		if (!array_key_exists($honeypot_field, $submission) || !is_string($submission[$honeypot_field])) {
			return $this->validation_error('mxp_honeypot_field_missing');
		}
		if ('' !== wp_unslash($submission[$honeypot_field])) {
			return $this->validation_error('mxp_honeypot_field_filled');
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
		$nonce = wp_generate_password(32, false, false);
		$payload = self::TOKEN_VERSION . '|' . $action . '|' . $context . '|' . $issued_at . '|' . $nonce;
		$signature = wp_hash($payload, 'nonce');
		return array(
			'action' => $action,
			'context' => $context,
			'token' => $payload . '|' . $signature,
			'honeypot_field' => $this->honeypot_field_name($nonce, $signature),
			'server_time' => $issued_at,
			'issued_at' => $issued_at,
			'min_submit_at' => $issued_at + $this->minimum_seconds(),
			'expires_at' => $issued_at + $this->maximum_seconds(),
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

	private function maximum_seconds() {
		return max($this->minimum_seconds() + 1, (int) MDT_HONEYPOT_MAX_SECONDS);
	}

	private function validation_error($code) {
		return new \WP_Error($code, 'Invalid honeypot proof.', array('status' => 403));
	}

	private function is_post_request() {
		return isset($_SERVER['REQUEST_METHOD']) && 'POST' === $_SERVER['REQUEST_METHOD'];
	}
}
