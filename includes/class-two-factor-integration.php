<?php
/**
 * Site policy integration for the WordPress.org Two Factor plugin.
 *
 * The upstream plugin owns credential verification, token generation, throttling,
 * login nonces, and provider UI. This class applies site policy and adds the
 * shared payload-bound PoW gate; it never creates or validates OTP secrets.
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTTwoFactorIntegration {
	use MDTTwoFactorChallenge;
	use MDTTwoFactorSettings;
	use MDTTwoFactorAdmin;
	use MDTTwoFactorRuntime;

	const OPTION_NAME = 'mdt_two_factor_policy';
	const PAGE_SLUG = 'mdt-two-factor-policy';
	const MINIMUM_TWO_FACTOR_VERSION = '0.9.1';
	const EMAIL_TOKEN_LENGTH_VERSION = '0.11.0';
	const EMAIL_PROVIDER = 'Two_Factor_Email';
	const HONEYPOT_ACTION = 'two_factor_login';

	private $initialized = false;
	private $settings;
	private $email_provider_available;
	private $two_factor_installed;
	private $honeypot;
	private $challenge_fields = '';
	private $challenge_buffer_started = false;

	public function __construct(?MDTHoneypot $honeypot = null) {
		$this->honeypot = $honeypot instanceof MDTHoneypot ? $honeypot : new MDTHoneypot();
		add_action('admin_menu', array($this, 'register_admin_page'));
		add_action('admin_post_mdt_save_two_factor_policy', array($this, 'save_policy'));
		add_action('admin_post_mdt_test_two_factor_email', array($this, 'send_test_email'));
		add_action('admin_notices', array($this, 'render_admin_notice'));
		add_filter('site_status_tests', array($this, 'register_site_health_test'));

		if (did_action('plugins_loaded')) {
			$this->initialize();
		} else {
			add_action('plugins_loaded', array($this, 'initialize'), 20);
		}
	}

	public function initialize() {
		if ($this->initialized) {
			return;
		}
		$this->initialized = true;

		$settings = $this->get_settings();
		if (!$settings['enabled']) {
			return;
		}
		add_filter('wp_authenticate_user', array($this, 'enforce_runtime_dependencies'), PHP_INT_MAX - 1, 2);
		if (!$this->is_supported()) {
			return;
		}

		add_filter('two_factor_enabled_providers_for_user', array($this, 'enable_email_provider'), 20, 2);
		add_filter('two_factor_primary_provider_for_user', array($this, 'select_primary_provider'), 20, 2);
		if ($this->supports_email_token_length()) {
			add_filter('two_factor_email_token_ttl', array($this, 'filter_email_token_ttl'), 20, 2);
			add_filter('two_factor_email_token_length', array($this, 'filter_email_token_length'), 20, 1);
		} else {
			add_filter('two_factor_token_ttl', array($this, 'filter_email_token_ttl'), 20, 2);
		}
		add_action('two_factor_user_options_' . self::EMAIL_PROVIDER, array($this, 'render_profile_policy_note'));

		$this->honeypot->register_action(self::HONEYPOT_ACTION);
		add_action('wp_login', array($this, 'prepare_initial_challenge'), 9, 2);
		add_action('login_init', array($this, 'prepare_existing_challenge'), 1);
		add_action('login_form_validate_2fa', array($this, 'validate_challenge_request'), 1);
		add_action('login_form_revalidate_2fa', array($this, 'validate_challenge_request'), 1);
	}

}
