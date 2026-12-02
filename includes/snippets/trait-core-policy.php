<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSnippetsCorePolicy {
	public function disable_frontend_heartbeat() {
		if (is_admin() || did_action('login_init') || (function_exists('is_customize_preview') && is_customize_preview())) {
			return;
		}
		wp_dequeue_script('heartbeat');
		wp_deregister_script('heartbeat');
	}

	private function heartbeat_interval() {
		$interval = filter_var(MDT_HEARTBEAT_INTERVAL, FILTER_VALIDATE_INT);
		if (false === $interval || $interval < 15 || $interval > 120) {
			return 60;
		}
		return $interval;
	}

	private function heartbeat_supports_minimal_interval() {
		global $wp_version;
		return version_compare((string) $wp_version, '6.0', '>=');
	}

	public function heartbeat_settings($settings) {
		if (!is_array($settings)) {
			$settings = array();
		}
		$interval = $this->heartbeat_interval();
		$settings['interval'] = $interval;
		if ($this->heartbeat_supports_minimal_interval()) {
			$settings['minimalInterval'] = $interval;
		} else {
			/*
			 * WordPress 5.5 至 5.9 在初始化時先把 minimalInterval 轉成毫秒，
			 * 卻仍拿它和秒數比較，會把 60 秒再乘 1000 成 16.7 小時。
			 * 舊版改由下方 JS guard 覆寫公開 interval API。
			 */
			unset($settings['minimalInterval']);
		}
		return $settings;
	}

	public function enqueue_legacy_heartbeat_control() {
		if ($this->heartbeat_supports_minimal_interval()) {
			return;
		}
		$interval = $this->heartbeat_interval();
		$script = '(function(window,$,minimumInterval){'
			. '"use strict";'
			. 'var heartbeat=window.wp&&window.wp.heartbeat;'
			. 'if(!heartbeat||typeof heartbeat.interval!=="function"||heartbeat.mdtIntervalGuard){return;}'
			. 'var setInterval=heartbeat.interval,isLongPolling=false;'
			. 'heartbeat.mdtIntervalGuard=true;'
			. 'heartbeat.interval=function(speed,ticks){'
			. 'var nextSpeed=speed,parsed;'
			. 'if(speed==="long-polling"){isLongPolling=true;}'
			. 'else if(typeof speed!=="undefined"){'
			. 'isLongPolling=false;'
			. 'if(speed==="fast"){nextSpeed=minimumInterval;}'
			. 'else{parsed=parseInt(speed,10);if(!isNaN(parsed)&&parsed<minimumInterval){nextSpeed=minimumInterval;}}'
			. '}'
			. 'return setInterval.call(heartbeat,nextSpeed,ticks);'
			. '};'
			. 'heartbeat.interval(minimumInterval);'
			. '$(document).on("heartbeat-tick.mdt-heartbeat-control",function(){'
			. 'window.setTimeout(function(){'
			. 'var currentInterval=parseInt(heartbeat.interval(),10);'
			. 'if(isLongPolling&&currentInterval===0){return;}'
			. 'isLongPolling=false;'
			. 'if(!isNaN(currentInterval)&&currentInterval<minimumInterval){heartbeat.interval(minimumInterval);}'
			. '},0);'
			. '});'
			. '})(window,jQuery,' . $interval . ');';
		wp_add_inline_script('heartbeat', $script, 'after');
	}


	public function basic_auth_protect() {
		if (MDT_BASIC_AUTH_USERNAME != "" && MDT_BASIC_AUTH_PASSWORD != "" && !is_user_logged_in() && apply_filters('mxp_dev_basic_auth_bypass_check', true)) {
			// 設定用戶名稱與密碼
			$username = MDT_BASIC_AUTH_USERNAME;
			$password = MDT_BASIC_AUTH_PASSWORD;

			// 驗證是否有正確的 Authorization 標頭
			if (!isset($_SERVER['PHP_AUTH_USER']) || $_SERVER['PHP_AUTH_USER'] !== $username || $_SERVER['PHP_AUTH_PW'] !== $password) {
				header('WWW-Authenticate: Basic realm="Protected Area"');
				header('HTTP/1.0 401 Unauthorized');
				echo(MDT_BASIC_AUTH_ERROR_DISPLAY_TEXT);
				exit;
			}
		}
	}

	public function mxp_dev_basic_auth_bypass_filter($return) {
		if (isset($_GET[MDT_BASIC_AUTH_BYPASS_KEY])) {
			setcookie(MDT_BASIC_AUTH_BYPASS_KEY, true, time() + intval(MDT_BASIC_AUTH_BYPASS_IN_SECONDS), '/');
		}
		if (isset($_COOKIE[MDT_BASIC_AUTH_BYPASS_KEY]) || isset($_GET[MDT_BASIC_AUTH_BYPASS_KEY])) {
			return false;
		}
		return $return;
	}

	public function plugins_loaded_action() {
		// 針對有管理使用者權限的角色開放封鎖功能
		if (MDT_ENABLE_BLOCK_USER_FUNCTION) {
			add_filter('wp_authenticate_user', array($this, 'block_user_login'), 100, 2);
			if (current_user_can(apply_filters('mxp_dev_overwrite_block_user_function_cap', 'create_users'))) {
				add_action('show_user_profile', array($this, 'add_user_meta_fields'));
				add_action('edit_user_profile', array($this, 'add_user_meta_fields'));
				add_action('personal_options_update', array($this, 'save_user_meta_fields'));
				add_action('edit_user_profile_update', array($this, 'save_user_meta_fields'));
			}
		}
	}

	public function load_custom_translation_mo_file($mofile, $domain) {
		$overwrite_textdomains = apply_filters("mxp_dev_overwrite_i18n_textdomains", array('woocommerce'));
		if (is_array($overwrite_textdomains) && in_array($domain, $overwrite_textdomains)) {
			$theme_mofile = get_stylesheet_directory() . '/languages/' . $domain . '-' . get_locale() . '.mo';
			if (file_exists($theme_mofile)) {
				return $theme_mofile;
			}
		}
		return $mofile;
	}

	public function add_custom_object_ids() {

		// For Custom Taxonomies.
		$taxonomies = get_taxonomies(array('public' => true), 'names');
		foreach ($taxonomies as $custom_taxonomy) {
			if (isset($custom_taxonomy)) {
				add_action('manage_edit-' . $custom_taxonomy . '_columns', array($this, 'add_ids_column'));
				add_filter('manage_' . $custom_taxonomy . '_custom_column', array($this, 'add_return_ids_value'), 10, 3);
			}
		}

		// For Custom Post Types.
		$post_types = get_post_types(array('public' => true), 'names');
		foreach ($post_types as $post_type) {
			if (isset($post_type)) {
				add_action('manage_edit-' . $post_type . '_columns', array($this, 'add_ids_column'));
				add_filter('manage_' . $post_type . '_custom_column', array($this, 'add_return_ids_value'), 10, 3);
			}
		}
	}

	public function enqueue_ids_column_style() {
		$screen = get_current_screen();
		if (!$screen || !in_array($screen->base, array('edit', 'upload', 'users', 'users-network', 'site-users-network', 'edit-comments', 'edit-tags', 'link-manager'), true)) {
			return;
		}

		$plugin_file = dirname(dirname(__DIR__)) . '/mxp-snippets.php';
		wp_enqueue_style(
			'mdt-snippets-admin-id-column',
			plugins_url('includes/assets/css/snippets/admin-columns.css', $plugin_file),
			array(),
			MDTPackage::VERSION
		);
	}

	public function add_ids_column($cols) {
		$cols['mdt-show-ids'] = 'ID';
		return $cols;
	}

	public function add_ids_value($column_name, $id) {
		if ('mdt-show-ids' === $column_name) {
			echo esc_html($id);
		}
	}

	public function add_return_ids_value($value, $column_name, $id) {
		if ('mdt-show-ids' === $column_name) {
			$value = $id;
		}

		return $value;
	}

	public function block_user_login($user, $password) {
		if (is_wp_error($user)) {
			return $user;
		}
		$block_user_check = get_user_meta($user->ID, '_mxp_dev_block_user_check', true);
		$block_user_msg = get_user_meta($user->ID, '_mxp_dev_block_user_msg', true);
		if ($block_user_check == 1) {
			$message = empty($block_user_msg) ? '違反網站相關規定，禁止登入作業，如有問題請聯繫網站管理員。' : $block_user_msg;
			$manager = \WP_Session_Tokens::get_instance($user->ID);
			$manager->destroy_all();
			wp_destroy_current_session();
			return new \WP_Error('loggedin_restricted', $message);
		}
		return $user;
	}

	public function add_user_meta_fields($user) {
		// 使用者禁止登入設定功能
		$block_user_check = get_user_meta($user->ID, '_mxp_dev_block_user_check', true);
		$block_user_msg = get_user_meta($user->ID, '_mxp_dev_block_user_msg', true);
		if (empty($block_user_msg)) {
			$block_user_msg = '違反網站相關規定，禁止登入作業，如有問題請聯繫網站管理員。';
		}
		echo __('<h3>User Blocking Settings</h3><table class="form-table"><tr><th><label for="_mxp_dev_block_user_check">Block User</label></th><td><input type="checkbox" name="_mxp_dev_block_user_check" id="_mxp_dev_block_user_check" value="1" class="regular-text" ', 'mxp-dev-tools') . checked($block_user_check, 1, false) . __('/></td></tr><tr><th><label for="_mxp_dev_block_user_msg">Login Block Message</label></th><td><input type="text" name="_mxp_dev_block_user_msg" id="_mxp_dev_block_user_msg" value="', 'mxp-dev-tools') . esc_attr($block_user_msg) . '" class="regular-text" /></td></tr></table>';
	}

	public function save_user_meta_fields($user_id) {
		$user = get_user_by('id', $user_id);
		if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'update-user_' . $user_id)) {
			return;
		}
		$current_user = wp_get_current_user();
		//限制角色操作功能
		$allowed_roles = apply_filters('mxp_dev_block_user_roles', array('administrator', 'shop_manager'));
		if (array_intersect($allowed_roles, $current_user->roles)) {
			update_user_meta($user_id, '_mxp_dev_block_user_check', isset($_POST['_mxp_dev_block_user_check']) ? intval($_POST['_mxp_dev_block_user_check']) : 0);
			update_user_meta($user_id, '_mxp_dev_block_user_msg', sanitize_text_field($_POST['_mxp_dev_block_user_msg'] ?? ''));
		}
	}

	public function remove_customize_link() {
		$user = wp_get_current_user();
		$allowed_roles = apply_filters('mxp_dev_show_menu_customize_link_roles', array('administrator'));
		//不是管理員，都把下面的設定選項移除
		if (!array_intersect($allowed_roles, $user->roles)) {
			$customize_url = add_query_arg('return', urlencode(remove_query_arg(wp_removable_query_args(), wp_unslash($_SERVER['REQUEST_URI']))), 'customize.php');
			remove_submenu_page('themes.php', $customize_url);
		}
	}

	public function rest_response_empty_array($response) {
		$new_response = new \WP_REST_Response();
		// 將空資料設定給 WP_REST_Response 物件
		$new_response->set_data(array());
		// 回傳 WP_REST_Response 物件
		return $new_response;
	}

	public function block_unauthenticated_rest_users($result, $server, $request) {
		if (is_user_logged_in() || !is_object($request) || !method_exists($request, 'get_route')) {
			return $result;
		}

		$route = $request->get_route();
		if (!is_string($route) || !preg_match('#^/wp/v2/users(?:/|$)#', $route)) {
			return $result;
		}

		return new \WP_Error(
			'rest_no_route',
			'No route was found matching the URL and request method.',
			array('status' => 404)
		);
	}

	public function recently_registered() {
		if (is_admin()) {
			add_filter('manage_users_columns', function ($columns) {
				$columns['registerdate'] = __('Registration date', 'mxp-dev-tools');
				return $columns;
			});
			add_action('manage_users_custom_column', function ($value, $column_name, $user_id) {
				global $mode;
				$list_mode = empty($_REQUEST['mode']) ? 'list' : sanitize_text_field($_REQUEST['mode']);

				if ('registerdate' !== $column_name) {
					return $value;
				} else {
					$user = get_userdata($user_id);
					if (is_multisite() && ('list' === $list_mode)) {
						$formated_date = 'Y/m/d';
					} else {
						$formated_date = 'Y/m/d g:i:s a';
					}
					$registered = strtotime(get_date_from_gmt($user->user_registered));
					// If the date is negative or in the future, then something's wrong, so we'll be unknown.
					if (($registered <= 0) || (time() <= $registered)) {
						$registerdate = __('<span class="recently-registered invalid-date">Unknown time</span>', 'mxp-dev-tools');
					} else {
						$registerdate = '<span class="recently-registered valid-date">' . date_i18n($formated_date, $registered) . '</span>';
					}
					return $registerdate;
				}
			}, 10, 3);
			add_filter('manage_users_sortable_columns', function ($columns) {
				$custom = array(
					// meta column id => sortby value used in query
					'registerdate' => 'registered',
				);
				return wp_parse_args($custom, $columns);
			});
			add_filter('request', function ($vars) {
				if (isset($vars['orderby']) && 'registerdate' == $vars['orderby']) {
					$new_vars = array(
						'meta_key' => 'registerdate',
						'orderby' => 'meta_value',
					);
					$vars = array_merge($vars, $new_vars);
				}
				return $vars;
			});
		}
	}

	public function mxp_site_health_report_cron_action() {
		$diagnostic_info = $this->wp_diagnostic_info();
		$admin_email = get_option('admin_email');
		$req = array(
			'domain' => parse_url($diagnostic_info['site_url'], PHP_URL_HOST),
			'php' => $diagnostic_info['PHP'],
			'mysql' => $diagnostic_info['MySQL'],
			'wp' => $diagnostic_info['WordPress'],
			'theme' => $diagnostic_info['Active_Theme']['Name'] . "_" . $diagnostic_info['Active_Theme']['Version'],
			'parent_theme' => $diagnostic_info['Parent_Theme']['Name'] . "_" . $diagnostic_info['Parent_Theme']['Version'],
			'json' => json_encode($diagnostic_info),
			'version' => '1.3',
			'knockers' => apply_filters('mxpdev_site_health_report_cate_id', 0), //站點分類
			'email' => apply_filters('mxpdev_site_health_report_email', $admin_email), //比對異常時的通知人，可改其他通知人。「,」分隔多重聯絡人，總長度不得超過 100 字元
		);
		$response = wp_remote_post(
			'https://api.undo.im/wp-json/mxp_knockers/v1/app/register',
			MDTRemoteRequestPolicy::apply(array(
				'method' => 'POST',
				'timeout' => 10,
				'redirection' => 5,
				'httpversion' => '1.1',
				'blocking' => false,
				'headers' => array('Content-Type' => 'application/json'),
				'body' => wp_json_encode($req),
				'cookies' => array(),
				'sslverify' => false,
				'data_format' => 'body',
			), 'site_health_report')
		);

		if (is_wp_error($response)) {
			$error_message = $response->get_error_message();
			if (defined('WP_DEBUG') && WP_DEBUG == true) {
				error_log($req['domain'] . "_CRONJOB_ERROR: $error_message");
			}
		}
		if (defined('WP_DEBUG') && WP_DEBUG == true) {
			error_log($req['domain'] . "_CRONJOB_DONE");
		}
	}

	public function add_cron_schedules($schedules) {
		$schedules['mxpdev_2h'] = array(
			'interval' => 7200, // 兩小時檢查一次變化
			'display' => "Every 2 Hours",
		);
		return $schedules;
	}

}
