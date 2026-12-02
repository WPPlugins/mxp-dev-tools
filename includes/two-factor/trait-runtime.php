<?php
/**
 * Two Factor dependency detection and runtime policy integration.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTTwoFactorRuntime {
	public function is_supported() {
		return class_exists('\\Two_Factor_Core')
			&& defined('TWO_FACTOR_VERSION')
			&& version_compare((string) TWO_FACTOR_VERSION, self::MINIMUM_TWO_FACTOR_VERSION, '>=');
	}

	public function supports_email_token_length() {
		return $this->is_supported()
			&& version_compare((string) TWO_FACTOR_VERSION, self::EMAIL_TOKEN_LENGTH_VERSION, '>=');
	}

	public function is_two_factor_installed() {
		if (is_bool($this->two_factor_installed)) {
			return $this->two_factor_installed;
		}
		if (class_exists('\\Two_Factor_Core') || defined('TWO_FACTOR_VERSION')) {
			$this->two_factor_installed = true;
			return true;
		}
		if (defined('WP_PLUGIN_DIR') && file_exists(WP_PLUGIN_DIR . '/two-factor/two-factor.php')) {
			$this->two_factor_installed = true;
			return true;
		}
		if (!function_exists('get_plugins') && defined('ABSPATH')) {
			$plugin_functions = ABSPATH . 'wp-admin/includes/plugin.php';
			if (file_exists($plugin_functions)) {
				require_once $plugin_functions;
			}
		}
		if (function_exists('get_plugins')) {
			foreach (get_plugins() as $plugin_file => $plugin_data) {
				$text_domain = isset($plugin_data['TextDomain']) ? $plugin_data['TextDomain'] : '';
				if ('two-factor/two-factor.php' === $plugin_file || 'two-factor' === $text_domain) {
					$this->two_factor_installed = true;
					return true;
				}
			}
		}
		$this->two_factor_installed = false;
		return false;
	}

	public function should_show_controls() {
		return $this->get_settings()['enabled'] || $this->is_two_factor_installed();
	}

	public function email_provider_available() {
		if (is_bool($this->email_provider_available)) {
			return $this->email_provider_available;
		}
		if (!$this->is_supported() || !is_callable(array('\\Two_Factor_Core', 'get_providers'))) {
			$this->email_provider_available = false;
			return false;
		}
		try {
			$providers = \Two_Factor_Core::get_providers();
		} catch (\Throwable $error) {
			$this->email_provider_available = false;
			return false;
		}
		$this->email_provider_available = is_array($providers) && isset($providers[self::EMAIL_PROVIDER]);
		return $this->email_provider_available;
	}

	public function user_requires_policy($user) {
		if (!($user instanceof \WP_User)) {
			return false;
		}
		$settings = $this->get_settings();
		if (!$settings['enabled']) {
			return false;
		}
		$required = false;
		if ($settings['require_super_admins'] && is_multisite() && is_super_admin($user->ID)) {
			$required = true;
		}
		if (!$required && array_intersect($settings['required_roles'], (array) $user->roles)) {
			$required = true;
		}
		return (bool) apply_filters('mxp_dev_two_factor_required_for_user', $required, $user, $settings);
	}

	public function enable_email_provider($providers, $user_id) {
		$providers = is_array($providers) ? array_values(array_filter($providers, 'is_string')) : array();
		$user = get_userdata((int) $user_id);
		if ($this->user_requires_policy($user) && !in_array(self::EMAIL_PROVIDER, $providers, true)) {
			$providers[] = self::EMAIL_PROVIDER;
		}
		return $providers;
	}

	public function enforce_runtime_dependencies($user, $password) {
		unset($password);
		if (!($user instanceof \WP_User) || !$this->user_requires_policy($user)) {
			return $user;
		}
		if ($this->is_supported() && $this->email_provider_available()) {
			return $user;
		}
		return new \WP_Error(
			'mdt_two_factor_unavailable',
			__('This account requires two-factor authentication, but the authentication service is currently unavailable. Contact the site administrator.', 'mxp-dev-tools')
		);
	}

	public function select_primary_provider($provider, $user_id) {
		$settings = $this->get_settings();
		$user = get_userdata((int) $user_id);
		if ('email' === $settings['primary_mode'] && $this->user_requires_policy($user)) {
			return self::EMAIL_PROVIDER;
		}
		return $provider;
	}

	public function filter_email_token_ttl($ttl, $user_id) {
		$user = get_userdata((int) $user_id);
		if ($this->user_requires_policy($user)) {
			return $this->get_settings()['email_token_ttl'];
		}
		return $ttl;
	}

	public function filter_email_token_length($length) {
		return $this->get_settings()['email_token_length'];
	}

	public function render_profile_policy_note($user) {
		if (!$this->user_requires_policy($user)) {
			return;
		}
		$settings = $this->get_settings();
		$message = __('The site policy requires Email verification codes for this account, so they cannot be disabled in the profile settings.', 'mxp-dev-tools');
		if ('email' === $settings['primary_mode']) {
			$message .= __(' Email is the primary authentication method; other configured methods remain available as alternatives.', 'mxp-dev-tools');
		} else {
			$message .= __(' You can still select another configured method as your primary authentication method.', 'mxp-dev-tools');
		}
		echo __('<p class="description"><strong>MXP Site Policy:</strong> ', 'mxp-dev-tools') . esc_html($message) . '</p>';
	}
}
