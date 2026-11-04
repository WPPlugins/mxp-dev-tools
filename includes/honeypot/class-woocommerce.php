<?php
/**
 * Honeypot integration for public WooCommerce account and review forms.
 *
 * The Customer Account block is navigation-only for logged-out visitors and
 * links to these same server-rendered My Account forms.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTHoneypotWooCommerce implements MDTHoneypotCommentIntegration {
	private $honeypot;
	private $enabled;
	private $template_capture_stack = array();

	public function __construct($enabled) {
		$this->enabled = (bool) $enabled;
	}

	public function id() {
		return 'woocommerce';
	}

	public function register_comment_route(MDTHoneypotCommentRouter $comment_router) {
		$comment_router->add_route(
			$this->id(),
			array($this, 'owns_product_review'),
			$this->enabled,
			MDT_COMMENT_SPAM_FUCKOFF_DISPLAY_TEXT,
			100
		);
	}

	public function register(MDTHoneypot $honeypot) {
		if (!$this->enabled) {
			return;
		}
		$this->honeypot = $honeypot;
		$actions = array(
			'woocommerce_login',
			'woocommerce_register',
			'woocommerce_lostpassword',
			'woocommerce_resetpass',
		);
		foreach ($actions as $action) {
			$this->honeypot->register_action($action, array($this, 'context_is_allowed'));
		}

		add_action('woocommerce_login_form', array($this, 'render_login_fields'));
		add_action('woocommerce_register_form', array($this, 'render_register_fields'));
		add_action('woocommerce_lostpassword_form', array($this, 'render_lostpassword_fields'));
		add_action('woocommerce_resetpassword_form', array($this, 'render_resetpass_fields'));
		add_action('wp_loaded', array($this, 'validate_request'), 5);
		add_action('woocommerce_before_template_part', array($this, 'begin_template_capture'), PHP_INT_MAX, 1);
		add_action('woocommerce_after_template_part', array($this, 'end_template_capture'), PHP_INT_MIN, 1);
	}

	public function owns_product_review($post_id) {
		return class_exists('WooCommerce') && 'product' === get_post_type(absint($post_id));
	}

	public function context_is_allowed($context) {
		return '' === $context && class_exists('WooCommerce');
	}

	public function render_login_fields() {
		$this->output_fields('woocommerce_login');
	}

	public function render_register_fields() {
		$this->output_fields('woocommerce_register');
	}

	public function render_lostpassword_fields() {
		$this->output_fields('woocommerce_lostpassword');
	}

	public function render_resetpass_fields() {
		$this->output_fields('woocommerce_resetpass');
	}

	/**
	 * Starts a narrow output buffer around WooCommerce templates whose themes
	 * commonly override and occasionally omit the documented form hooks.
	 */
	public function begin_template_capture($template_name) {
		if (!$this->should_capture_template($template_name)) {
			return;
		}

		$buffer_level = ob_get_level();
		if (!ob_start()) {
			return;
		}
		$this->template_capture_stack[] = array(
			'template_name' => $template_name,
			'buffer_level' => $buffer_level,
		);
	}

	/**
	 * Injects only into forms carrying WooCommerce/Core submission markers.
	 * Standard templates already contain a wrapper from the normal form hook
	 * and are returned unchanged.
	 */
	public function end_template_capture($template_name) {
		if (empty($this->template_capture_stack)) {
			return;
		}

		$index = count($this->template_capture_stack) - 1;
		$capture = $this->template_capture_stack[$index];
		if ($template_name !== $capture['template_name'] || ob_get_level() !== $capture['buffer_level'] + 1) {
			return;
		}

		$html = ob_get_clean();
		array_pop($this->template_capture_stack);
		echo $this->inject_honeypot_fields($html); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public function validate_request() {
		if (!$this->is_post_request() || !class_exists('WooCommerce')) {
			return;
		}
		if ($this->has_nonce_marker('woocommerce-login-nonce', 'woocommerce-login') && isset($_POST['login'], $_POST['username'], $_POST['password'])) {
			$this->reject_invalid_submission('woocommerce_login');
			return;
		}
		if ($this->has_nonce_marker('woocommerce-register-nonce', 'woocommerce-register') && isset($_POST['register'], $_POST['email'])) {
			$this->reject_invalid_submission('woocommerce_register');
			return;
		}
		if ($this->has_nonce_marker('woocommerce-reset-password-nonce', 'reset_password') && isset($_POST['wc_reset_password'], $_POST['password_1'], $_POST['password_2'], $_POST['reset_key'], $_POST['reset_login'])) {
			$this->reject_invalid_submission('woocommerce_resetpass');
			return;
		}
		if ($this->has_nonce_marker('woocommerce-lost-password-nonce', 'lost_password') && isset($_POST['wc_reset_password'], $_POST['user_login'])) {
			$this->reject_invalid_submission('woocommerce_lostpassword');
		}
	}

	private function should_capture_template($template_name) {
		if (!is_string($template_name)) {
			return false;
		}
		if ('single-product/tabs/tabs.php' === $template_name) {
			return true;
		}
		return in_array(
			$template_name,
			array(
				'myaccount/form-login.php',
				'myaccount/form-lost-password.php',
				'myaccount/form-reset-password.php',
				'global/form-login.php',
			),
			true
		);
	}

	private function inject_honeypot_fields($html) {
		if (!is_string($html) || false === stripos($html, '<form')) {
			return $html;
		}

		$filtered = preg_replace_callback(
			'~<form\b[^>]*>.*?</form\s*>~is',
			function ($matches) {
				$form = $matches[0];
				if (false !== strpos($form, 'data-mxp-honeypot="1"')) {
					return $form;
				}

				$action = $this->identify_form_action($form);
				if ('' === $action) {
					return $form;
				}

				$context = 'comment' === $action
					? $this->form_field_value($form, 'comment_post_ID')
					: '';
				$fields = $this->honeypot->render_fields($action, $context);
				$position = strripos($form, '</form');
				if ('' === $fields || false === $position) {
					return $form;
				}
				return substr_replace($form, $fields, $position, 0);
			},
			$html
		);

		return is_string($filtered) ? $filtered : $html;
	}

	private function identify_form_action($form) {
		if (
			$this->form_has_field($form, 'woocommerce-reset-password-nonce')
			|| (
				$this->form_has_field($form, 'wc_reset_password')
				&& $this->form_has_field($form, 'password_1')
				&& $this->form_has_field($form, 'password_2')
				&& $this->form_has_field($form, 'reset_key')
				&& $this->form_has_field($form, 'reset_login')
			)
		) {
			return 'woocommerce_resetpass';
		}

		if (
			$this->form_has_field($form, 'woocommerce-lost-password-nonce')
			|| (
				$this->form_has_field($form, 'wc_reset_password')
				&& $this->form_has_field($form, 'user_login')
			)
		) {
			return 'woocommerce_lostpassword';
		}

		if (
			$this->form_has_field($form, 'woocommerce-register-nonce')
			|| (
				$this->form_has_field($form, 'register')
				&& $this->form_has_field($form, 'email')
			)
		) {
			return 'woocommerce_register';
		}

		if (
			$this->form_has_field($form, 'woocommerce-login-nonce')
			|| (
				$this->form_has_field($form, 'login')
				&& $this->form_has_field($form, 'username')
				&& $this->form_has_field($form, 'password')
			)
		) {
			return 'woocommerce_login';
		}

		if (
			$this->form_has_field($form, 'comment_post_ID')
			&& $this->form_has_field($form, 'comment')
		) {
			return 'comment';
		}

		return '';
	}

	private function form_has_field($form, $name) {
		$name = preg_quote($name, '/');
		return 1 === preg_match('/\bname\s*=\s*(["\'])' . $name . '\1/i', $form)
			|| 1 === preg_match('/\bname\s*=\s*' . $name . '(?=\s|\/?>)/i', $form);
	}

	private function form_field_value($form, $name) {
		if (!is_string($form) || !is_string($name)) {
			return '';
		}
		if (false === preg_match_all('/<input\b[^>]*>/i', $form, $matches) || empty($matches[0])) {
			return '';
		}
		foreach ($matches[0] as $input) {
			if (!$this->form_has_field($input, $name)) {
				continue;
			}
			if (1 === preg_match('/\bvalue\s*=\s*(["\'])(.*?)\1/is', $input, $value_match)) {
				return html_entity_decode($value_match[2], ENT_QUOTES, get_bloginfo('charset'));
			}
			if (1 === preg_match('/\bvalue\s*=\s*([^\s>\/]+)/i', $input, $value_match)) {
				return html_entity_decode($value_match[1], ENT_QUOTES, get_bloginfo('charset'));
			}
			return '';
		}
		return '';
	}

	private function has_nonce_marker($field, $generic_action) {
		if (isset($_POST[$field])) {
			return true;
		}
		if (!isset($_POST['_wpnonce']) || !is_string($_POST['_wpnonce'])) {
			return false;
		}
		return false !== wp_verify_nonce(wp_unslash($_POST['_wpnonce']), $generic_action);
	}

	private function output_fields($action) {
		echo $this->honeypot->render_fields($action); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private function reject_invalid_submission($action) {
		$result = $this->honeypot->validate_submission($action);
		if (is_wp_error($result)) {
			wp_die(MDT_LOGIN_BOT_FUCKOFF_DISPLAY_TEXT, '403 Forbidden', array('response' => 403));
		}
	}

	private function is_post_request() {
		return isset($_SERVER['REQUEST_METHOD']) && 'POST' === $_SERVER['REQUEST_METHOD'];
	}
}
