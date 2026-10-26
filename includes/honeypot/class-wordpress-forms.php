<?php
/**
 * Honeypot integration for public WordPress forms.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTHoneypotWordPressForms implements MDTHoneypotCommentIntegration {
	private $honeypot;
	private $login_enabled;
	private $comment_enabled;

	public function __construct($login_enabled, $comment_enabled) {
		$this->login_enabled = (bool) $login_enabled;
		$this->comment_enabled = (bool) $comment_enabled;
	}

	public function id() {
		return 'wordpress';
	}

	public function register_comment_route(MDTHoneypotCommentRouter $comment_router) {
		$comment_router->add_route(
			$this->id(),
			array($this, 'owns_comment'),
			$this->comment_enabled,
			MDT_COMMENT_SPAM_FUCKOFF_DISPLAY_TEXT,
			0
		);
	}

	public function register(MDTHoneypot $honeypot) {
		$this->honeypot = $honeypot;
		if (!$this->login_enabled && !$this->comment_enabled) {
			return;
		}

		$this->honeypot->register_action('custom');
		add_action('init', array($this, 'register_shortcode'));
		add_action('init', array($this, 'validate_routed_request'), 1);
		if ($this->login_enabled) {
			$this->register_login_hooks();
		}
	}

	public function owns_comment($post_id) {
		unset($post_id);
		return true;
	}

	private function register_login_hooks() {
		$actions = array('login', 'register', 'lostpassword', 'resetpass', 'multisite_signup', 'postpass');
		foreach ($actions as $action) {
			$this->honeypot->register_action($action);
		}

		add_action('login_form', array($this, 'render_login_fields'));
		add_action('register_form', array($this, 'render_register_fields'));
		add_action('lostpassword_form', array($this, 'render_lostpassword_fields'));
		add_action('resetpass_form', array($this, 'render_resetpass_fields'));
		add_action('signup_hidden_fields', array($this, 'render_multisite_signup_fields'));
		add_filter('the_password_form', array($this, 'filter_password_form'), 10, 3);

		add_action('login_form_login', array($this, 'validate_login_request'));
		add_action('login_form_register', array($this, 'validate_register_request'));
		add_action('login_form_lostpassword', array($this, 'validate_lostpassword_request'));
		add_action('login_form_retrievepassword', array($this, 'validate_lostpassword_request'));
		add_action('login_form_resetpass', array($this, 'validate_resetpass_request'));
		add_action('login_form_rp', array($this, 'validate_resetpass_request'));
		add_action('login_form_postpass', array($this, 'validate_postpass_request'));
	}

	public function register_shortcode() {
		add_shortcode('mxp_dev_honeypot', array($this, 'render_shortcode'));
	}

	public function render_shortcode($attributes) {
		$attributes = shortcode_atts(array('action' => 'custom'), $attributes, 'mxp_dev_honeypot');
		$action = is_string($attributes['action']) ? sanitize_key($attributes['action']) : '';
		return $this->honeypot->render_fields($action);
	}

	public function render_login_fields() {
		$this->output_fields('login');
	}

	public function render_register_fields() {
		$this->output_fields('register');
	}

	public function render_lostpassword_fields() {
		$this->output_fields('lostpassword');
	}

	public function render_resetpass_fields() {
		$this->output_fields('resetpass');
	}

	public function render_multisite_signup_fields() {
		$this->output_fields('multisite_signup');
	}

	public function filter_password_form($output, $post = null, $invalid_password = false) {
		unset($post, $invalid_password);
		if (!is_string($output)) {
			return $output;
		}
		$position = strripos($output, '</form>');
		if (false === $position) {
			return $output;
		}
		return substr_replace($output, $this->honeypot->render_fields('postpass'), $position, 0);
	}

	public function validate_routed_request() {
		if (!$this->is_post_request()) {
			return;
		}

		$script_name = isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME'])
			? basename(wp_unslash($_SERVER['SCRIPT_NAME']))
			: '';
		if ($this->login_enabled && 'wp-signup.php' === $script_name && isset($_POST['stage'])) {
			$this->reject_invalid_submission('multisite_signup', MDT_LOGIN_BOT_FUCKOFF_DISPLAY_TEXT);
			return;
		}
		if (isset($_POST[MDTHoneypot::ACTION_FIELD]) && is_string($_POST[MDTHoneypot::ACTION_FIELD]) && 'custom' === wp_unslash($_POST[MDTHoneypot::ACTION_FIELD])) {
			$this->reject_invalid_submission('custom', MDT_LOGIN_BOT_FUCKOFF_DISPLAY_TEXT);
		}
	}

	public function validate_login_request() {
		$this->reject_post_request('login');
	}

	public function validate_register_request() {
		$this->reject_post_request('register');
	}

	public function validate_lostpassword_request() {
		$this->reject_post_request('lostpassword');
	}

	public function validate_resetpass_request() {
		$this->reject_post_request('resetpass');
	}

	public function validate_postpass_request() {
		$this->reject_post_request('postpass');
	}

	private function output_fields($action) {
		echo $this->honeypot->render_fields($action); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private function reject_post_request($action) {
		if ($this->is_post_request()) {
			$this->reject_invalid_submission($action, MDT_LOGIN_BOT_FUCKOFF_DISPLAY_TEXT);
		}
	}

	private function reject_invalid_submission($action, $display_text) {
		$result = $this->honeypot->validate_submission($action);
		if (is_wp_error($result)) {
			wp_die($display_text, '403 Forbidden', array('response' => 403));
		}
	}

	private function is_post_request() {
		return isset($_SERVER['REQUEST_METHOD']) && 'POST' === $_SERVER['REQUEST_METHOD'];
	}
}
