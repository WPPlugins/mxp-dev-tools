<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSnippetsPrivacyPolicy {
	public function hide_author_link($link, $author_id, $author_nicename) {
		$identity = $this->public_author_identity(get_userdata($author_id));
		return $identity['searchable'] ? $identity['url'] : '#';
	}

	public function register_public_author_query_var($query_vars) {
		$query_vars[] = 'mdt_public_author';
		return $query_vars;
	}

	public function prepare_public_author_search($query) {
		if (is_admin() || !$query->is_main_query() || !$query->is_search() || '1' !== (string) $query->get('mdt_public_author')) {
			return;
		}

		$display_name = $this->public_author_search_name($query);
		$author_ids = $this->find_public_author_ids($display_name);
		if (empty($author_ids)) {
			// post ID 0 不存在；author ID 0 可能存在於搬站或匯入後的歷史資料，不能拿來表示空集合。
			$query->set('post__in', array(0));
		} else {
			$query->set('author__in', $author_ids);
		}
		if (!is_user_logged_in()) {
			$query->set('has_password', false);
		}
		$query->set('orderby', 'date');
		$query->set('order', 'DESC');
	}

	public function replace_public_author_search_clause($search, $query) {
		if (!is_admin() && $query->is_main_query() && $query->is_search() && '1' === (string) $query->get('mdt_public_author')) {
			return '';
		}
		return $search;
	}

	private function public_author_search_name($query) {
		$display_name = stripslashes((string) $query->get('s'));
		// WP_Query 在 pre_get_posts 之後才解碼 pretty-permalink 的搜尋字串；此處先套用同一規則供作者比對。
		if (empty($_GET['s'])) {
			$display_name = urldecode($display_name);
		}
		return $display_name;
	}

	private function find_public_author_ids($display_name) {
		if ('' === $display_name) {
			return array();
		}

		global $wpdb;
		$authors = $wpdb->get_results($wpdb->prepare(
			"SELECT ID, user_login, display_name FROM {$wpdb->users} WHERE display_name = %s",
			$display_name
		));
		$author_ids = array();
		foreach ($authors as $author) {
			// MySQL 的使用者欄位通常不分大小寫；公開名稱規則則使用 PHP 嚴格比較，兩處必須一致。
			if ((string) $author->display_name === $display_name && (string) $author->display_name !== (string) $author->user_login) {
				$author_ids[] = (int) $author->ID;
			}
		}
		return array_values(array_unique($author_ids));
	}

	public function hide_author_sitemap_provider($provider, $name) {
		return 'users' === $name ? false : $provider;
	}

	public function redirect_hidden_author_archive() {
		$author_id = get_query_var('author');
		$author_name = get_query_var('author_name');
		if (!is_author() && empty($author_id) && empty($author_name)) {
			return;
		}

		wp_safe_redirect(home_url('/'), 301);
		exit;
	}

	public function hide_oembed_author($data, $post, $width, $height) {
		if (!is_array($data)) {
			return $data;
		}

		$author = is_object($post) && isset($post->post_author) ? get_userdata($post->post_author) : false;
		$identity = $this->public_author_identity($author);
		if (MDT_HIDE_AUTHOR_NAME && array_key_exists('author_name', $data)) {
			$data['author_name'] = $identity['name'];
		}
		if (MDT_HIDE_AUTHOR_LINK && array_key_exists('author_url', $data)) {
			$data['author_url'] = $identity['searchable'] ? $identity['url'] : home_url('/');
		}

		return $data;
	}

	// 預設不顯示出系統輸出的作者連結與頁面，避免資安問題
	public function hide_author_name($name) {
		if (is_admin()) {
			return $name;
		}
		global $authordata;
		return $this->public_author_name($authordata);
	}

	public function hide_author_display_name($name, $user_id, $original_user_id) {
		if (is_admin()) {
			return $name;
		}
		$author = get_userdata($user_id);
		return $this->public_author_name($author);
	}

	public function hide_comment_author_name($name, $comment_id, $comment) {
		if (is_admin() || !is_object($comment) || empty($comment->user_id)) {
			return $name;
		}
		return $this->public_author_name(get_userdata($comment->user_id));
	}

	public function hide_rest_comment_author($response, $comment, $request) {
		if (is_user_logged_in() || !is_object($response) || !method_exists($response, 'get_data') || !method_exists($response, 'set_data') || !is_object($comment) || empty($comment->user_id)) {
			return $response;
		}
		$data = $response->get_data();
		if (is_array($data) && array_key_exists('author_name', $data)) {
			$data['author_name'] = $this->public_author_name(get_userdata($comment->user_id));
			$response->set_data($data);
		}
		return $response;
	}

	private function public_author_name($author) {
		$identity = $this->public_author_identity($author);
		return $identity['name'];
	}

	private function public_author_identity($author) {
		$identity = array(
			'name' => MDT_AUTHOR_DISPLAY_NAME,
			'url' => '',
			'searchable' => false,
		);
		if (!is_object($author) || !isset($author->display_name, $author->user_login) || $author->display_name === $author->user_login) {
			return $identity;
		}

		$identity['name'] = $author->display_name;
		$identity['url'] = add_query_arg('mdt_public_author', '1', get_search_link($author->display_name));
		$identity['searchable'] = true;
		return $identity;
	}

	// 取消站內的全球大頭貼功能，全改為預設大頭貼
	public function empty_avatar_data($args, $id_or_email) {
		//email md5 wordpress.gravatar@mxp.tw
		if (is_ssl()) {
			$url = 'https://secure.gravatar.com/avatar/fcb68cd8e48d96e2bc306b17422e34ea?s=192&d=mm&r=g';
		} else {
			$url = 'http://0.gravatar.com/avatar/fcb68cd8e48d96e2bc306b17422e34ea?s=192&d=mm&r=g';
		}
		$args['url'] = $url;
		return $args;
	}
	// 內對外請求管制方法
	public function block_external_request($preempt, $parsed_args, $url) {
		$domains = array();
		if (MDT_BLOCK_ALL_NETWORK_FUNCTION) {
			$domains[0] = '*';
		}
		$block_urls = apply_filters('mxp_dev_block_urls', $domains);
		$block_urls = array_map('strtolower', $block_urls);
		$localhost = strtolower(parse_url(get_home_url(), PHP_URL_HOST));
		$allow_urls = array();
		$allow_urls[] = $localhost;
		$allow_urls[] = 'localhost';
		$allow_urls[] = '127.0.0.1';
		$allow_urls[] = 'api.wordpress.org';
		$allow_urls[] = 'downloads.wordpress.org';
		$allow_urls = apply_filters('mxp_dev_allow_urls', $allow_urls);
		$allow_urls = array_map('strtolower', $allow_urls);
		$request_domain = strtolower(parse_url($url, PHP_URL_HOST));
		if (count($block_urls) == 1 && $block_urls[0] == '*') {
			if (!in_array($request_domain, $allow_urls, true)) {
				return new \WP_Error('http_request_block', __('Outbound request path not allowed', 'mxp-dev-tools') . "\n:: {$url}", $url);
			}
		} else {
			if (in_array($request_domain, $block_urls, true) && !in_array($request_domain, $allow_urls, true)) {
				return new \WP_Error('http_request_block', __('Outbound request path not allowed', 'mxp-dev-tools') . "\n:: {$url}", $url);
			}
		}
		return $preempt;
	}
	// 給發信標題全都加上請勿回覆字樣
	public function overwrite_wp_mail_receiver($atts) {
		if (MDT_OVERWRITE_EMAIL_RECEIVER != '' && filter_var(MDT_OVERWRITE_EMAIL_RECEIVER, FILTER_VALIDATE_EMAIL)) {
			$atts['to'] = MDT_OVERWRITE_EMAIL_RECEIVER;
		}
		return $atts;
	}
	// 給內建的檔案編輯鎖多一點彈性，可以指定管理員開放
	public function overwrite_file_mods() {
		if (MDT_DISALLOW_FILE_MODS && !defined('DISALLOW_FILE_MODS')) {
			if (empty(MDT_DISALLOW_FILE_MODS_ADMINS)) {
				define('DISALLOW_FILE_MODS', true);
			} elseif (is_array(MDT_DISALLOW_FILE_MODS_ADMINS) && in_array(get_current_user_id(), MDT_DISALLOW_FILE_MODS_ADMINS)) {
				define('DISALLOW_FILE_MODS', false);
			} else {
				define('DISALLOW_FILE_MODS', true);
			}
			if (!defined('DISALLOW_FILE_EDIT')) {
				define('DISALLOW_FILE_EDIT', true);
			}
		}
	}

	public function filter_file_mod_allowed($file_mod_allowed, $context) {
		if (!defined('MDT_DISALLOW_FILE_MODS') || MDT_DISALLOW_FILE_MODS !== true) {
			return $file_mod_allowed;
		}
		if (MDT_ENABLE_CRON_AUTO_UPDATE && $context === 'automatic_updater' && wp_doing_cron() && doing_action('wp_maybe_auto_update')) {
			return true;
		}
		if (defined('MDT_DISALLOW_FILE_MODS_ADMINS') && is_array(MDT_DISALLOW_FILE_MODS_ADMINS) && in_array(get_current_user_id(), MDT_DISALLOW_FILE_MODS_ADMINS, true)) {
			return true;
		}
		return false;
	}

	public function mxp_get_plugin_details($plugin_path, $suffix = '') {
		if (!function_exists('get_plugin_data')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugin_data = get_plugin_data($plugin_path);
		if (empty($plugin_data['Name'])) {
			return basename($plugin_path);
		}
		return array("Name" => $plugin_data['Name'], "Version" => $plugin_data['Version'], "Author" => strip_tags($plugin_data['AuthorName']), "plugin_path" => $plugin_path);
	}

	public function mxp_upload_mimes($mimes, $user) {
		if (in_array(get_current_user_id(), MDT_DISALLOW_FILE_MODS_ADMINS)) {
			// 允許所有副檔名
			$mimes['*'] = 'application/octet-stream';
		}
		return $mimes;
	}

	public function mxp_upload_size_limit($size, $u_bytes, $p_bytes) {
		$u_bytes = wp_convert_hr_to_bytes(ini_get('upload_max_filesize'));
		$p_bytes = wp_convert_hr_to_bytes(ini_get('post_max_size'));
		if (defined('MDT_DISALLOW_FILE_MODS_ADMINS') && is_array(MDT_DISALLOW_FILE_MODS_ADMINS) && in_array(get_current_user_id(), MDT_DISALLOW_FILE_MODS_ADMINS)) {
			return min($u_bytes, $p_bytes); // 跟進伺服器最大限制
		}
		// 其餘限制固定上傳大小，預設 1MB
		return apply_filters('mxp_dev_upload_file_size_limit', MDT_UPLOAD_FILE_SIZE_LIMIT);
	}

	public function mxp_wp_check_filetype_and_ext($data, $file, $filename, $mimes) {
		if (in_array(get_current_user_id(), MDT_DISALLOW_FILE_MODS_ADMINS)) {
			$ext = pathinfo($filename, PATHINFO_EXTENSION);

			// 使用 PHP 的 Fileinfo 來偵測真實 MIME 類型
			if (function_exists('finfo_open')) {
				$finfo = finfo_open(FILEINFO_MIME_TYPE);
				$mime_type = finfo_file($finfo, $file);
				finfo_close($finfo);
			} elseif (function_exists('mime_content_type')) {
				$mime_type = mime_content_type($file);
			} else {
				$mime_type = 'application/octet-stream';
			}

			$data['ext'] = strtolower($ext);
			$data['type'] = $mime_type ?: 'application/octet-stream';
			$data['proper_filename'] = $filename;
		}
		return $data;
	}
	public function filter_user_query_qrgs($args) {
		//Exclude superusers if the current user is not a superuser.
		$super_users = MDT_DISALLOW_FILE_MODS_ADMINS;
		if (empty($super_users)) {
			return $args;
		}

		if (!in_array(get_current_user_id(), MDT_DISALLOW_FILE_MODS_ADMINS)) {
			$args['exclude'] = array_merge(
				isset($args['exclude']) ? $args['exclude'] : array(),
				$super_users
			);

			//Exclude hidden users even if specifically included. This can happen
			//when looking at the "None" view on the "Users" page (this view shows
			//users that have no role on the current site).
			if (isset($args['include']) && !empty($args['include'])) {
				$args['include'] = array_diff($args['include'], $super_users);
				if (empty($args['include'])) {
					unset($args['include']);
				}
			}
		}

		return $args;
	}

	public function restrict_user_editing($required_caps, $capability, $this_user_id, $args) {
		static $edit_user_caps = array('edit_user', 'delete_user', 'promote_user', 'remove_user');
		if (!in_array($capability, $edit_user_caps) || !isset($args[0])) {
			return $required_caps;
		}

		/** @var int The user that might be edited or deleted. */
		$that_user_id = intval($args[0]);
		$this_user_id = intval($this_user_id);

		if (in_array($that_user_id, MDT_DISALLOW_FILE_MODS_ADMINS) && !in_array($this_user_id, MDT_DISALLOW_FILE_MODS_ADMINS)) {
			return array_merge($required_caps, array('do_not_allow'));
		}

		return $required_caps;
	}

	public function filter_user_counts($result = null, $strategy = 'time', $site_id = null) {
		// 避免無限重複執行導致記憶體被吃光的問題
		remove_filter('pre_count_users', array($this, 'filter_user_counts'), 99999, 3);

		//Perform this filtering only on the "Users" page.
		if (!isset($GLOBALS['parent_file']) || ($GLOBALS['parent_file'] !== 'users.php')) {
			return $result;
		}

		if (in_array(get_current_user_id(), MDT_DISALLOW_FILE_MODS_ADMINS)) {
			//This user can see other hidden users.
			return $result;
		}

		$super_users = array();
		foreach (MDT_DISALLOW_FILE_MODS_ADMINS as $index => $user_id) {
			$user_obj = get_user_by('id', $user_id);
			if ($user_obj) {
				$super_users[] = $user_obj;
			}
		}
		//Note the $site_id. We want the roles that each user has on the specified site.
		//This should normally be the current site, but it doesn't have to be.

		if (empty($super_users)) {
			//There are no users that need to be hidden.
			return $result;
		}

		$result = count_users($strategy, $site_id);

		//Adjust the total number of users.
		$result['total_users'] -= count($super_users);

		//For each hidden user, subtract one from each of the roles that the user has.
		foreach ($super_users as $user) {
			if (!empty($user->roles) && is_array($user->roles)) {
				foreach ($user->roles as $roleId) {
					if (isset($result['avail_roles'][$roleId])) {
						$result['avail_roles'][$roleId]--;
						if ($result['avail_roles'][$roleId] <= 0) {
							unset($result['avail_roles'][$roleId]);
						}
					}
				}
			} else if (isset($result['avail_roles']['none'])) {
				$result['avail_roles']['none']--;
			}
		}

		return $result;
	}

}
