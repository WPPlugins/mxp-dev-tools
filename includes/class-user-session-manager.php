<?php
/**
 * User session policy and administrative session revocation for Dev Tools: Snippets.
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

class MDTUserSessionManager {
	use MDTUserSessionConcurrency;
	use MDTUserSessionAdmin;

	const BULK_ACTION = 'mdt_logout_sessions';
	const PAGE_SLUG = 'mdt-user-sessions';

	private $enforce_single_session;
	private $lock_name = '';
	private $lock_user_id = 0;
	private $shutdown_registered = false;

	public function __construct($enforce_single_session) {
		$this->enforce_single_session = (bool) $enforce_single_session;
		$this->add_hooks();
	}

	private function add_hooks() {
		if ($this->enforce_single_session) {
			add_filter('authenticate', array($this, 'enforce_single_session'), PHP_INT_MAX, 3);
			add_action('set_logged_in_cookie', array($this, 'finalize_created_session'), PHP_INT_MAX, 6);
			add_action('auth_cookie_valid', array($this, 'normalize_valid_session'), PHP_INT_MAX, 2);
		}

		add_filter('user_row_actions', array($this, 'add_user_row_action'), 10, 2);
		add_filter('ms_user_row_actions', array($this, 'add_user_row_action'), 10, 2);
		add_filter('bulk_actions-users', array($this, 'add_bulk_action'));
		add_filter('handle_bulk_actions-users', array($this, 'handle_bulk_action'), 10, 3);
		add_filter('bulk_actions-users-network', array($this, 'add_bulk_action'));
		add_filter('handle_network_bulk_actions-users-network', array($this, 'handle_network_bulk_action'), 10, 4);
		add_action('admin_menu', array($this, 'register_admin_page'));
		add_action('network_admin_menu', array($this, 'register_network_admin_page'));
		add_action('admin_post_mdt_logout_user_sessions', array($this, 'logout_user_sessions'));
		add_action('admin_post_mdt_logout_all_user_sessions', array($this, 'logout_all_user_sessions'));
		add_action('admin_notices', array($this, 'render_admin_notice'));
		add_action('network_admin_notices', array($this, 'render_admin_notice'));
	}

}
