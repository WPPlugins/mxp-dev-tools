<?php
/**
 * Two Factor policy settings normalization and validation.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTTwoFactorSettings {
	public function get_settings() {
		if (is_array($this->settings)) {
			return $this->settings;
		}
		$defaults = array(
			'enabled' => false,
			'required_roles' => array('administrator'),
			'require_super_admins' => is_multisite(),
			'primary_mode' => 'email',
			'email_token_ttl' => 10 * MINUTE_IN_SECONDS,
			'email_token_length' => 8,
		);
		$stored = get_option(self::OPTION_NAME, array());
		if (!is_array($stored)) {
			$stored = array();
		}
		$settings = wp_parse_args($stored, $defaults);
		$settings['enabled'] = !empty($settings['enabled']);
		$settings['require_super_admins'] = !empty($settings['require_super_admins']);
		$settings['required_roles'] = $this->normalize_roles($settings['required_roles']);
		$settings['primary_mode'] = in_array($settings['primary_mode'], array('email', 'user'), true)
			? $settings['primary_mode']
			: $defaults['primary_mode'];
		$settings['email_token_ttl'] = $this->bounded_integer(
			$settings['email_token_ttl'],
			5 * MINUTE_IN_SECONDS,
			30 * MINUTE_IN_SECONDS,
			$defaults['email_token_ttl']
		);
		$settings['email_token_length'] = $this->bounded_integer(
			$settings['email_token_length'],
			6,
			10,
			$defaults['email_token_length']
		);
		if ($this->is_supported() && !$this->supports_email_token_length()) {
			$settings['email_token_length'] = 8;
		}
		$this->settings = $settings;
		return $this->settings;
	}

	public function validate_settings_submission($submitted) {
		if (!is_array($submitted)) {
			return new \WP_Error('mdt_two_factor_invalid_settings', __('The settings data format is invalid.', 'mxp-dev-tools'));
		}

		$settings = array(
			'enabled' => !empty($submitted['enabled']),
			'required_roles' => $this->normalize_roles(isset($submitted['required_roles']) ? $submitted['required_roles'] : array()),
			'require_super_admins' => !empty($submitted['require_super_admins']),
			'primary_mode' => isset($submitted['primary_mode']) && in_array($submitted['primary_mode'], array('email', 'user'), true)
				? $submitted['primary_mode']
				: 'email',
			'email_token_ttl' => $this->bounded_integer(
				isset($submitted['email_token_ttl_minutes']) ? (int) $submitted['email_token_ttl_minutes'] * MINUTE_IN_SECONDS : 0,
				5 * MINUTE_IN_SECONDS,
				30 * MINUTE_IN_SECONDS,
				10 * MINUTE_IN_SECONDS
			),
			'email_token_length' => $this->bounded_integer(
				isset($submitted['email_token_length']) ? $submitted['email_token_length'] : 0,
				6,
				10,
				8
			),
		);
		if ($this->is_supported() && !$this->supports_email_token_length()) {
			$settings['email_token_length'] = 8;
		}

		if (!$settings['enabled']) {
			return $settings;
		}
		$has_super_admin_target = is_multisite() && $settings['require_super_admins'];
		if (empty($settings['required_roles']) && !$has_super_admin_target) {
			return new \WP_Error('mdt_two_factor_no_targets', __('Select at least one required role. On Multisite, you can also require two-factor authentication for super admins.', 'mxp-dev-tools'));
		}
		if (!$this->is_supported()) {
			return new \WP_Error(
				'mdt_two_factor_dependency_missing',
				__('Activate WordPress.org Two Factor 0.9.1 or later before enabling the sitewide two-factor authentication policy.', 'mxp-dev-tools')
			);
		}
		if (!$this->email_provider_available()) {
			return new \WP_Error(
				'mdt_two_factor_email_unavailable',
				__('The Email provider is currently disabled. Enable it in the Two Factor plugin first.', 'mxp-dev-tools')
			);
		}
		return $settings;
	}

	private function normalize_roles($roles) {
		$roles = is_array($roles) ? array_map('sanitize_key', $roles) : array();
		$available = array_keys(wp_roles()->roles);
		return array_values(array_unique(array_intersect($roles, $available)));
	}

	private function bounded_integer($value, $minimum, $maximum, $default) {
		$value = filter_var($value, FILTER_VALIDATE_INT);
		if (false === $value) {
			return (int) $default;
		}
		return max((int) $minimum, min((int) $maximum, (int) $value));
	}
}
