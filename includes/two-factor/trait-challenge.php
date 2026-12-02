<?php
/**
 * Two Factor challenge form integration.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTTwoFactorChallenge {
	public function prepare_initial_challenge($user_login, $user) {
		unset($user_login);
		if (!($user instanceof \WP_User)
			|| !is_callable(array('\\Two_Factor_Core', 'is_user_using_two_factor'))
			|| !\Two_Factor_Core::is_user_using_two_factor($user)) {
			return;
		}
		$this->prepare_challenge_output();
	}

	public function prepare_existing_challenge() {
		$action = isset($_REQUEST['action']) && is_string($_REQUEST['action'])
			? sanitize_key(wp_unslash($_REQUEST['action']))
			: '';
		if (!in_array($action, array('validate_2fa', 'revalidate_2fa'), true)) {
			return;
		}
		$this->prepare_challenge_output();
	}

	public function validate_challenge_request() {
		$request_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : '';
		if ('POST' !== $request_method) {
			return;
		}
		$result = $this->honeypot->validate_submission(self::HONEYPOT_ACTION);
		if (is_wp_error($result)) {
			wp_die(MDT_LOGIN_FORM_REJECTION_MESSAGE, 'Request blocked', array('response' => 403));
		}
	}

	public function inject_challenge_fields($html) {
		if (!is_string($html) || '' === $html || '' === $this->challenge_fields) {
			return $html;
		}
		$matched = preg_match(
			"~<form\\b[^>]*\\bid=([\"'])loginform\\1[^>]*>~i",
			$html,
			$matches,
			PREG_OFFSET_CAPTURE
		);
		if (1 !== $matched) {
			return $html;
		}
		$form_open_end = $matches[0][1] + strlen($matches[0][0]);
		$form_close = stripos($html, '</form>', $form_open_end);
		if (false === $form_close) {
			return $html;
		}
		$form_html = substr($html, $form_open_end, $form_close - $form_open_end);
		if (false !== strpos($form_html, 'data-mxp-honeypot="1"')) {
			return $html;
		}
		$this->send_challenge_nocache_headers();
		return substr_replace($html, $this->challenge_fields, $form_close, 0);
	}

	public function get_challenge_nocache_headers() {
		$headers = wp_get_nocache_headers();
		$headers['Cache-Control'] = 'no-store, no-cache, must-revalidate, max-age=0';
		$headers['Pragma'] = 'no-cache';
		$headers['Expires'] = 'Wed, 11 Jan 1984 05:00:00 GMT';
		return $headers;
	}

	private function prepare_challenge_output() {
		if ($this->challenge_buffer_started) {
			return;
		}
		$this->send_challenge_nocache_headers();
		$fields = $this->honeypot->render_fields(self::HONEYPOT_ACTION);
		if ('' === $fields) {
			return;
		}
		$this->challenge_fields = $fields;
		$this->challenge_buffer_started = ob_start(array($this, 'inject_challenge_fields'));
	}

	private function send_challenge_nocache_headers() {
		if (headers_sent()) {
			return;
		}
		foreach ($this->get_challenge_nocache_headers() as $name => $value) {
			header($name . ': ' . $value, true);
		}
	}
}
