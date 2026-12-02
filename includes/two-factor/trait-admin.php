<?php
/**
 * Two Factor administration and Site Health surfaces.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTTwoFactorAdmin {
	public function register_admin_page() {
		if (!$this->should_show_controls()) {
			return;
		}
		MDTAdminScreenRegistry::instance()->register('two_factor', array(
			'parent' => 'options-general.php',
			'page_title' => __('MXP Two Factor Integration', 'mxp-dev-tools'),
			'menu_title' => 'MXP Two Factor',
			'capability' => 'manage_options',
			'slug' => self::PAGE_SLUG,
			'callback' => array($this, 'render_settings_page'),
			'category' => 'security',
			'risk' => 'change',
		));
	}

	public function render_settings_page() {
		if (!current_user_can('manage_options')) {
			wp_die(__('You do not have permission to manage the two-factor authentication policy.', 'mxp-dev-tools'), '', array('response' => 403));
		}

		$settings = $this->get_settings();
		$roles = wp_roles()->roles;
		$supported = $this->is_supported();
		$email_available = $this->email_provider_available();
		$two_factor_version = defined('TWO_FACTOR_VERSION') ? (string) TWO_FACTOR_VERSION : __('Not enabled', 'mxp-dev-tools');

		echo MDTAdminView::open_page('', array('opening_html' => __('<div class="wrap"><h1>MXP Two Factor Integration</h1>', 'mxp-dev-tools')));
		echo __('<p>Uses the official WordPress.org Two Factor providers, login nonce, throttling, and one-time token. MXP only manages the site policy and anti-cache PoW for the second-step form; it does not implement a separate OTP system.</p>', 'mxp-dev-tools');
		$this->render_page_notice();
		echo __('<h2>Integration Status</h2><table class="widefat striped" style="max-width:900px"><tbody>', 'mxp-dev-tools');
		$this->render_status_row(__('Two Factor Version', 'mxp-dev-tools'), $two_factor_version, $supported);
		$this->render_status_row('Email provider', $email_available ? __('Available', 'mxp-dev-tools') : __('Unavailable', 'mxp-dev-tools'), $email_available);
		$this->render_status_row(__('MXP Site Policy', 'mxp-dev-tools'), $settings['enabled'] ? __('Currently Enabled', 'mxp-dev-tools') : __('Not enabled', 'mxp-dev-tools'), !$settings['enabled'] || ($supported && $email_available));
		echo '</tbody></table>';
		if (defined('MDT_OVERWRITE_EMAIL') && MDT_OVERWRITE_EMAIL) {
			echo __('<div class="notice notice-warning inline"><p><code>MDT_OVERWRITE_EMAIL</code> currently overrides all recipients, including Email OTP recipients. Confirm that this is intended before enabling it in production.</p></div>', 'mxp-dev-tools');
		}
		echo __('<div class="notice notice-warning inline"><p><strong>Email OTP security:</strong> The email account must use a unique password and MFA. For privileged accounts, use TOTP as the primary method and generate Recovery Codes. In the official plugin, Email, TOTP, and Recovery Codes are interchangeable providers, not three consecutive authentication steps.</p></div>', 'mxp-dev-tools');

		echo __('<h2>Site Policy</h2>', 'mxp-dev-tools');
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<input type="hidden" name="action" value="mdt_save_two_factor_policy" />';
		wp_nonce_field('mdt_save_two_factor_policy');
		echo '<table class="form-table" role="presentation"><tbody>';
		echo __('<tr><th scope="row">Enable Policy</th><td><label><input type="checkbox" name="settings[enabled]" value="1" ', 'mxp-dev-tools') . checked($settings['enabled'], true, false) . __('> Require Two Factor authentication after password entry for selected roles</label></td></tr>', 'mxp-dev-tools');
		echo __('<tr><th scope="row">Required Roles</th><td><fieldset>', 'mxp-dev-tools');
		foreach ($roles as $role_key => $role) {
			$label = isset($role['name']) ? translate_user_role($role['name']) : $role_key;
			echo '<label style="display:block;margin-bottom:4px"><input type="checkbox" name="settings[required_roles][]" value="' . esc_attr($role_key) . '" ' . checked(in_array($role_key, $settings['required_roles'], true), true, false) . '> ' . esc_html($label) . ' <code>' . esc_html($role_key) . '</code></label>';
		}
		echo '</fieldset></td></tr>';
		$super_admin_disabled = is_multisite() ? '' : ' disabled="disabled"';
		echo __('<tr><th scope="row">Multisite Super Admins</th><td><label><input type="checkbox" name="settings[require_super_admins]" value="1" ', 'mxp-dev-tools') . checked($settings['require_super_admins'], true, false) . $super_admin_disabled . __('> Require for all (Multisite only)</label></td></tr>', 'mxp-dev-tools');
		echo __('<tr><th scope="row"><label for="mdt-two-factor-primary">Primary Authentication Method</label></th><td><select id="mdt-two-factor-primary" name="settings[primary_mode]">', 'mxp-dev-tools');
		echo '<option value="email" ' . selected($settings['primary_mode'], 'email', false) . __('>Site Email OTP</option>', 'mxp-dev-tools');
		echo '<option value="user" ' . selected($settings['primary_mode'], 'user', false) . __('>Use the user\'s primary method selected in Two Factor</option>', 'mxp-dev-tools');
		echo __('</select><p class="description">The Email provider is always enabled for accounts covered by the policy. If Email is selected, TOTP, Recovery Codes, and other methods remain available as alternatives; they are not chained into three-step Email-then-TOTP authentication.</p></td></tr>', 'mxp-dev-tools');
		echo __('<tr><th scope="row"><label for="mdt-two-factor-ttl">Email OTP Validity</label></th><td><input id="mdt-two-factor-ttl" type="number" min="5" max="30" name="settings[email_token_ttl_minutes]" value="', 'mxp-dev-tools') . esc_attr((string) ((int) $settings['email_token_ttl'] / MINUTE_IN_SECONDS)) . __('" class="small-text"> minutes</td></tr>', 'mxp-dev-tools');
		if ($this->supports_email_token_length()) {
			echo __('<tr><th scope="row"><label for="mdt-two-factor-length">Email OTP Length</label></th><td><input id="mdt-two-factor-length" type="number" min="6" max="10" name="settings[email_token_length]" value="', 'mxp-dev-tools') . esc_attr((string) $settings['email_token_length']) . __('" class="small-text"> digits<p class="description">This setting uses the official Two Factor filter and applies to all Email provider users on this site.</p></td></tr>', 'mxp-dev-tools');
		} else {
			echo __('<tr><th scope="row">Email OTP Length</th><td>8 digits<p class="description">Two Factor 0.9.1 uses a fixed length of 8 digits; the official length filter is available only in version 0.11.0 or later.</p></td></tr>', 'mxp-dev-tools');
		}
		echo '</tbody></table>';
		submit_button(__('Save Two Factor Policy', 'mxp-dev-tools'));
		echo '</form>';

		echo __('<h2>Email Test</h2><p>Test whether WordPress accepts the email request. Success only means <code>wp_mail()</code> handed it to the mail transport; confirm that it was actually received.</p>', 'mxp-dev-tools');
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<input type="hidden" name="action" value="mdt_test_two_factor_email" />';
		wp_nonce_field('mdt_test_two_factor_email');
		submit_button(__('Send Test Email to Current Administrator', 'mxp-dev-tools'), 'secondary', 'submit', true, $supported && $email_available ? array() : array('disabled' => 'disabled'));
		echo '</form>';
		echo '<p>';
		if (defined('TWO_FACTOR_VERSION') && version_compare((string) TWO_FACTOR_VERSION, '0.16.0', '>=')) {
			echo '<a href="' . esc_url(admin_url('options-general.php?page=two-factor-settings')) . __('">Manage Sitewide Two Factor Providers</a> | ', 'mxp-dev-tools');
		}
		echo '<a href="' . esc_url(get_edit_profile_url()) . __('">Manage My Authentication Methods and Recovery Codes</a></p>', 'mxp-dev-tools');
		echo MDTAdminView::close_page();
	}

	public function save_policy() {
		$this->assert_admin_request('mdt_save_two_factor_policy');
		$submitted = isset($_POST['settings']) ? wp_unslash($_POST['settings']) : array();
		$settings = $this->validate_settings_submission($submitted);
		if (is_wp_error($settings)) {
			$this->redirect_with_notice($settings->get_error_code());
		}
		update_option(self::OPTION_NAME, $settings, true);
		$this->redirect_with_notice('saved');
	}

	public function send_test_email() {
		$this->assert_admin_request('mdt_test_two_factor_email');
		if (!$this->is_supported() || !$this->email_provider_available()) {
			$this->redirect_with_notice('mail_unavailable');
		}
		$user = wp_get_current_user();
		if (!$user->exists() || !is_email($user->user_email)) {
			$this->redirect_with_notice('mail_recipient_invalid');
		}

		$failure = '';
		$failure_handler = static function ($error) use (&$failure) {
			if ($error instanceof \WP_Error) {
				$failure = implode(' ', $error->get_error_messages());
			}
		};
		add_action('wp_mail_failed', $failure_handler);
		$sent = wp_mail(
			$user->user_email,
			'[' . wp_specialchars_decode(get_option('blogname'), ENT_QUOTES) . __('] Two Factor Email Test', 'mxp-dev-tools'),
			__('This is a test email from the MXP Two Factor integration.

Receiving this email means the site can deliver mail to this address. This is not a login verification code.', 'mxp-dev-tools')
		);
		remove_action('wp_mail_failed', $failure_handler);
		if (!$sent) {
			set_transient('mdt_two_factor_mail_error_' . $user->ID, $failure !== '' ? $failure : __('wp_mail() returned failure.', 'mxp-dev-tools'), MINUTE_IN_SECONDS);
			$this->redirect_with_notice('mail_failed');
		}
		$this->redirect_with_notice('mail_sent');
	}

	public function render_admin_notice() {
		if (!current_user_can('manage_options')) {
			return;
		}
		$settings = $this->get_settings();
		if (!$settings['enabled']) {
			return;
		}
		$message = '';
		if (!$this->is_supported()) {
			$message = __('The MXP Two Factor policy is enabled, but Two Factor 0.9.1 or later is not active. The policy cannot currently be enforced.', 'mxp-dev-tools');
		} elseif (!$this->email_provider_available()) {
			$message = __('The MXP Two Factor policy is enabled, but the Email provider is unavailable. Accounts covered by the policy will fail closed; fix the settings immediately.', 'mxp-dev-tools');
		}
		if ($message !== '') {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__('MXP Two Factor:', 'mxp-dev-tools') . '</strong> ' . esc_html($message) . ' <a href="' . esc_url($this->settings_url()) . '">' . esc_html__('Review Settings', 'mxp-dev-tools') . '</a></p></div>';
		}
	}

	public function register_site_health_test($tests) {
		if (!is_array($tests)) {
			$tests = array();
		}
		if (!$this->should_show_controls()) {
			return $tests;
		}
		if (!isset($tests['direct']) || !is_array($tests['direct'])) {
			$tests['direct'] = array();
		}
		$tests['direct']['mdt_two_factor_policy'] = array(
			'label' => __('MXP Two Factor Integration', 'mxp-dev-tools'),
			'test' => array($this, 'run_site_health_test'),
		);
		return $tests;
	}

	public function run_site_health_test() {
		$settings = $this->get_settings();
		$result = array(
			'label' => __('MXP Two Factor Site Policy Is Not Enabled', 'mxp-dev-tools'),
			'status' => 'good',
			'badge' => array('label' => 'Security', 'color' => 'blue'),
			'description' => __('<p>Enable the Two Factor integration under Settings → MXP Two Factor.</p>', 'mxp-dev-tools'),
			'actions' => '<p><a href="' . esc_url($this->settings_url()) . __('">Manage Two Factor Policy</a></p>', 'mxp-dev-tools'),
			'test' => 'mdt_two_factor_policy',
		);
		if (!$settings['enabled']) {
			return $result;
		}
		if (!$this->is_supported()) {
			$result['label'] = __('MXP Two Factor Requires a Compatible Two Factor Plugin', 'mxp-dev-tools');
			$result['status'] = 'critical';
			$result['description'] = __('<p>The policy is enabled, but WordPress.org Two Factor 0.9.1 or later is unavailable.</p>', 'mxp-dev-tools');
			return $result;
		}
		if (!$this->email_provider_available()) {
			$result['label'] = __('MXP Two Factor Email Provider Is Unavailable', 'mxp-dev-tools');
			$result['status'] = 'critical';
			$result['description'] = __('<p>Accounts covered by the policy require the Email provider. The current configuration prevents these accounts from completing login.</p>', 'mxp-dev-tools');
			return $result;
		}
		$result['label'] = __('MXP Two Factor Site Policy Is Working', 'mxp-dev-tools');
		$result['description'] = __('<p>The Two Factor version, Email provider, second-step anti-cache protection, and payload-bound PoW all meet policy requirements.</p>', 'mxp-dev-tools');
		return $result;
	}

	private function render_page_notice() {
		$notice = isset($_GET['mdt_two_factor_notice']) ? sanitize_key(wp_unslash($_GET['mdt_two_factor_notice'])) : '';
		if ($notice === '') {
			return;
		}
		$messages = array(
			'saved' => array('success', __('Two Factor site policy saved.', 'mxp-dev-tools')),
			'mdt_two_factor_no_targets' => array('error', __('No required users or roles were selected. Settings were not changed.', 'mxp-dev-tools')),
			'mdt_two_factor_dependency_missing' => array('error', __('Two Factor 0.9.1 or later is not active. Settings were not changed.', 'mxp-dev-tools')),
			'mdt_two_factor_email_unavailable' => array('error', __('The Two Factor Email provider is unavailable. Settings were not changed.', 'mxp-dev-tools')),
			'mail_sent' => array('success', __('The test email was handed to the WordPress mail transport. Confirm that it was actually received.', 'mxp-dev-tools')),
			'mail_unavailable' => array('error', __('The email test cannot run because Two Factor or the Email provider is unavailable.', 'mxp-dev-tools')),
			'mail_recipient_invalid' => array('error', __('The current administrator account does not have a valid email address.', 'mxp-dev-tools')),
			'mail_failed' => array('error', __('Failed to send the test email.', 'mxp-dev-tools')),
		);
		if (!isset($messages[$notice])) {
			return;
		}
		$type = $messages[$notice][0];
		$message = $messages[$notice][1];
		if ('mail_failed' === $notice) {
			$error = get_transient('mdt_two_factor_mail_error_' . get_current_user_id());
			delete_transient('mdt_two_factor_mail_error_' . get_current_user_id());
			if (is_string($error) && $error !== '') {
				$message .= ' ' . $error;
			}
		}
		echo MDTAdminView::notice($type, $message, array('inline' => true));
	}

	private function render_status_row($label, $value, $healthy) {
		echo MDTAdminView::status_row($label, $value, $healthy, array('label_width' => 240));
	}

	private function assert_admin_request($nonce_action) {
		if (!current_user_can('manage_options')) {
			wp_die(__('You do not have permission to manage the two-factor authentication policy.', 'mxp-dev-tools'), '', array('response' => 403));
		}
		check_admin_referer($nonce_action);
	}

	private function redirect_with_notice($notice) {
		wp_safe_redirect(add_query_arg('mdt_two_factor_notice', sanitize_key($notice), $this->settings_url()));
		exit;
	}

	private function settings_url() {
		return admin_url('options-general.php?page=' . self::PAGE_SLUG);
	}
}
