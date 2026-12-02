<?php
/**
 * Concurrent login serialization and single-session enforcement.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTUserSessionConcurrency {
	public function enforce_single_session($user, $username, $password) {
		if (!($user instanceof \WP_User)) {
			return $user;
		}

		$user_id = (int) $user->ID;
		if (!$this->acquire_login_lock($user_id, 0)) {
			return new \WP_Error(
				'mdt_concurrent_login_pending',
				__('Another login is in progress for this account. Try again shortly.', 'mxp-dev-tools')
			);
		}

		$manager = \WP_Session_Tokens::get_instance($user_id);
		if (!$manager->get_all() || $this->request_has_valid_session($user_id)) {
			return $user;
		}

		$this->release_login_lock();
		$message = apply_filters(
			'mxp_dev_concurrent_login_message',
			__('This account is already logged in on another device. Log out of the existing session first, or contact a site administrator for help.', 'mxp-dev-tools'),
			$user
		);
		if (!is_string($message) || $message === '') {
			$message = __('This account is already logged in on another device.', 'mxp-dev-tools');
		}

		return new \WP_Error('mdt_concurrent_session', $message);
	}

	private function request_has_valid_session($user_id) {
		if (empty($_COOKIE[LOGGED_IN_COOKIE])) {
			return false;
		}

		return (int) wp_validate_auth_cookie('', 'logged_in') === (int) $user_id;
	}

	public function finalize_created_session($logged_in_cookie, $expire, $expiration, $user_id, $scheme, $token) {
		$user_id = (int) $user_id;
		if ($user_id < 1 || !is_string($token) || $token === '') {
			return;
		}

		if (!$this->has_login_lock($user_id) && !$this->acquire_login_lock($user_id, 5)) {
			\WP_Session_Tokens::get_instance($user_id)->destroy($token);
			return;
		}

		try {
			$manager = \WP_Session_Tokens::get_instance($user_id);
			if ($manager->verify($token)) {
				$manager->destroy_others($token);
			}
		} finally {
			$this->release_login_lock();
		}
	}

	public function normalize_valid_session($cookie_elements, $user) {
		if (!($user instanceof \WP_User)
			|| !is_array($cookie_elements)
			|| empty($cookie_elements['token'])
		) {
			return;
		}

		$user_id = (int) $user->ID;
		$already_locked = $this->has_login_lock($user_id);
		if (!$already_locked && !$this->acquire_login_lock($user_id, 0)) {
			return;
		}

		try {
			$manager = \WP_Session_Tokens::get_instance($user_id);
			if (count($manager->get_all()) > 1 && $manager->verify($cookie_elements['token'])) {
				$manager->destroy_others($cookie_elements['token']);
			}
		} finally {
			if (!$already_locked) {
				$this->release_login_lock();
			}
		}
	}

	private function acquire_login_lock($user_id, $wait_seconds) {
		global $wpdb;

		$user_id = (int) $user_id;
		if ($user_id < 1) {
			return false;
		}
		if ($this->has_login_lock($user_id)) {
			return true;
		}
		if ($this->lock_name !== '') {
			$this->release_login_lock();
		}

		$database = defined('DB_NAME') ? DB_NAME : '';
		$identity = $database . '|' . $wpdb->base_prefix . '|' . $user_id;
		$lock_name = 'mdt_user_session_' . substr(hash('sha256', $identity), 0, 40);
		$acquired = $wpdb->get_var($wpdb->prepare(
			'SELECT GET_LOCK(%s, %d)',
			$lock_name,
			max(0, (int) $wait_seconds)
		));
		if ((string) $acquired !== '1') {
			return false;
		}

		$this->lock_name = $lock_name;
		$this->lock_user_id = $user_id;
		if (!$this->shutdown_registered) {
			register_shutdown_function(array($this, 'release_login_lock'));
			$this->shutdown_registered = true;
		}
		return true;
	}

	private function has_login_lock($user_id) {
		return $this->lock_name !== '' && $this->lock_user_id === (int) $user_id;
	}

	public function release_login_lock() {
		global $wpdb;

		if ($this->lock_name === '') {
			return;
		}

		$lock_name = $this->lock_name;
		$this->lock_name = '';
		$this->lock_user_id = 0;
		$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
	}
}
