<?php
/**
 * User session administration and revocation surfaces.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTUserSessionAdmin {
	private function can_manage_sessions() {
		if (is_multisite()) {
			return current_user_can('manage_network_users');
		}
		return current_user_can('manage_options');
	}

	private function can_logout_user($user_id) {
		return $this->can_manage_sessions() && current_user_can('edit_user', (int) $user_id);
	}

	private function users_url($args = array()) {
		$base_url = is_multisite() ? network_admin_url('users.php') : admin_url('users.php');
		return $args ? add_query_arg($args, $base_url) : $base_url;
	}

	private function session_page_url($user_id = 0) {
		$args = array('page' => self::PAGE_SLUG);
		if ((int) $user_id > 0) {
			$args['user_id'] = (int) $user_id;
		}
		return $this->users_url($args);
	}

	public function add_user_row_action($actions, $user) {
		if (!($user instanceof \WP_User) || !$this->can_logout_user($user->ID)) {
			return $actions;
		}

		$actions[self::BULK_ACTION] = sprintf(
			/* translators: 1: session-management URL, 2: accessible action label. */
			__('<a href="%1$s" aria-label="%2$s">Log out of site</a>', 'mxp-dev-tools'),
			esc_url($this->session_page_url($user->ID)),
			/* translators: %s: user login. */
			esc_attr(sprintf(__('Revoke all site login sessions for %s', 'mxp-dev-tools'), $user->user_login))
		);
		return $actions;
	}

	public function add_bulk_action($actions) {
		if ($this->can_manage_sessions()) {
			$actions[self::BULK_ACTION] = __('Log out selected users', 'mxp-dev-tools');
		}
		return $actions;
	}

	public function handle_bulk_action($redirect_url, $action, $user_ids) {
		if ($action !== self::BULK_ACTION) {
			return $redirect_url;
		}

		check_admin_referer('bulk-users');
		return $this->destroy_selected_sessions($redirect_url, $user_ids);
	}

	public function handle_network_bulk_action($redirect_url, $action, $user_ids, $site_id) {
		if ($action !== self::BULK_ACTION) {
			return $redirect_url;
		}

		check_admin_referer('bulk-users-network');
		return $this->destroy_selected_sessions($redirect_url, $user_ids);
	}

	private function destroy_selected_sessions($redirect_url, $user_ids) {
		if (!$this->can_manage_sessions()) {
			wp_die(__('You do not have permission to revoke user login sessions.', 'mxp-dev-tools'), '', array('response' => 403));
		}

		$user_ids = array_values(array_unique(array_filter(array_map('intval', (array) $user_ids))));
		$destroyed = 0;
		$skipped = 0;
		$logged_out_current_user = false;
		$current_user_id = get_current_user_id();

		foreach ($user_ids as $user_id) {
			if (!$this->can_logout_user($user_id) || !get_userdata($user_id)) {
				$skipped++;
				continue;
			}
			\WP_Session_Tokens::get_instance($user_id)->destroy_all();
			$destroyed++;
			if ($user_id === $current_user_id) {
				$logged_out_current_user = true;
			}
		}

		$redirect_url = add_query_arg(array(
			'mdt_sessions_logged_out' => $destroyed,
			'mdt_sessions_skipped' => $skipped,
		), $redirect_url ?: $this->users_url());

		if ($logged_out_current_user) {
			wp_clear_auth_cookie();
			wp_set_current_user(0);
			return wp_login_url($redirect_url);
		}
		return $redirect_url;
	}

	public function register_admin_page() {
		if (!is_multisite()) {
			MDTAdminScreenRegistry::instance()->register('sessions', array(
				'parent' => 'users.php',
				'page_title' => __('User Sessions', 'mxp-dev-tools'),
				'menu_title' => __('User Sessions', 'mxp-dev-tools'),
				'capability' => 'manage_options',
				'slug' => self::PAGE_SLUG,
				'callback' => array($this, 'render_session_page'),
				'category' => 'users',
				'risk' => 'destructive',
			));
		}
	}

	public function register_network_admin_page() {
		if (is_multisite()) {
			MDTAdminScreenRegistry::instance()->register('sessions', array(
				'parent' => 'users.php',
				'page_title' => __('User Sessions', 'mxp-dev-tools'),
				'menu_title' => __('User Sessions', 'mxp-dev-tools'),
				'capability' => 'manage_network_users',
				'slug' => self::PAGE_SLUG,
				'callback' => array($this, 'render_session_page'),
				'category' => 'users',
				'risk' => 'destructive',
			));
		}
	}

	public function render_session_page() {
		if (!$this->can_manage_sessions()) {
			wp_die(__('You do not have permission to manage user login sessions.', 'mxp-dev-tools'), '', array('response' => 403));
		}

		$user_id = isset($_GET['user_id']) ? absint($_GET['user_id']) : 0;
		echo MDTAdminView::open_page('', array('opening_html' => __('<div class="wrap"><h1>User Sessions</h1>', 'mxp-dev-tools')));
		if ($user_id > 0) {
			$this->render_user_logout_confirmation($user_id);
			echo MDTAdminView::close_page();
			return;
		}

		echo __('<p>You can revoke login sessions individually or in bulk from the Users list. The action below will immediately log out all users. They must log in again to continue using the site.</p>', 'mxp-dev-tools');
		if (is_multisite()) {
			echo __('<div class="notice notice-warning inline"><p><strong>This action affects the entire WordPress Network, not just the current site.</strong></p></div>', 'mxp-dev-tools');
		}
		echo __('<div class="notice notice-error inline"><p><strong>Logging out everyone will also revoke your current session. After submitting, you will return to the login page.</strong></p></div>', 'mxp-dev-tools');
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<input type="hidden" name="action" value="mdt_logout_all_user_sessions" />';
		wp_nonce_field('mdt_logout_all_user_sessions');
		submit_button(__('Log Out All Users', 'mxp-dev-tools'), 'delete');
		echo '</form>' . MDTAdminView::close_page();
	}

	private function render_user_logout_confirmation($user_id) {
		$user = get_userdata($user_id);
		if (!$user || !$this->can_logout_user($user_id)) {
			wp_die(__('The user was not found, or you do not have permission to revoke this user\'s sessions.', 'mxp-dev-tools'), '', array('response' => 403));
		}

		echo __('<p>You are about to revoke all site login sessions for <strong>', 'mxp-dev-tools') . esc_html($user->user_login) . __('</strong>.</p>', 'mxp-dev-tools');
		if ($user_id === get_current_user_id()) {
			echo __('<div class="notice notice-warning inline"><p>This is your current account. After submitting, you will return to the login page.</p></div>', 'mxp-dev-tools');
		}
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<input type="hidden" name="action" value="mdt_logout_user_sessions" />';
		echo '<input type="hidden" name="user_id" value="' . (int) $user_id . '" />';
		wp_nonce_field('mdt_logout_user_sessions_' . $user_id);
		submit_button(__('Confirm User Logout', 'mxp-dev-tools'), 'delete');
		echo ' <a class="button" href="' . esc_url($this->users_url()) . __('">Cancel</a>', 'mxp-dev-tools');
		echo '</form>';
	}

	public function logout_user_sessions() {
		$user_id = isset($_POST['user_id']) ? absint($_POST['user_id']) : 0;
		check_admin_referer('mdt_logout_user_sessions_' . $user_id);
		if ($user_id < 1 || !$this->can_logout_user($user_id) || !get_userdata($user_id)) {
			wp_die(__('The user was not found, or you do not have permission to revoke this user\'s sessions.', 'mxp-dev-tools'), '', array('response' => 403));
		}

		\WP_Session_Tokens::get_instance($user_id)->destroy_all();
		$redirect_url = add_query_arg('mdt_sessions_logged_out', 1, $this->users_url());
		if ($user_id === get_current_user_id()) {
			wp_clear_auth_cookie();
			wp_set_current_user(0);
			wp_safe_redirect(wp_login_url($redirect_url));
			exit;
		}

		wp_safe_redirect($redirect_url);
		exit;
	}

	public function logout_all_user_sessions() {
		check_admin_referer('mdt_logout_all_user_sessions');
		if (!$this->can_manage_sessions()) {
			wp_die(__('You do not have permission to log out all users.', 'mxp-dev-tools'), '', array('response' => 403));
		}

		\WP_Session_Tokens::destroy_all_for_all_users();
		wp_clear_auth_cookie();
		wp_set_current_user(0);
		$redirect_url = add_query_arg('mdt_sessions_logged_out_all', 1, $this->session_page_url());
		wp_safe_redirect(wp_login_url($redirect_url));
		exit;
	}

	public function render_admin_notice() {
		if (!$this->can_manage_sessions()) {
			return;
		}

		if (!empty($_GET['mdt_sessions_logged_out_all'])) {
			echo __('<div class="notice notice-success is-dismissible"><p>All user login sessions have been revoked.</p></div>', 'mxp-dev-tools');
			return;
		}

		$destroyed = isset($_GET['mdt_sessions_logged_out']) ? absint($_GET['mdt_sessions_logged_out']) : 0;
		$skipped = isset($_GET['mdt_sessions_skipped']) ? absint($_GET['mdt_sessions_skipped']) : 0;
		if ($destroyed < 1 && $skipped < 1) {
			return;
		}

		/* translators: %s: number of users whose sessions were revoked. */
		$message = sprintf(__('Revoked login sessions for %s users.', 'mxp-dev-tools'), number_format_i18n($destroyed));
		if ($skipped > 0) {
			/* translators: %s: number of users skipped. */
			$message .= sprintf(__(' %s users were skipped because they do not exist or you lack permission.', 'mxp-dev-tools'), number_format_i18n($skipped));
		}
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
	}
}
