<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSnippetsLoginAdmin {
	public function update_admin_email() {
		update_option('admin_email', MDT_ADMIN_EMAIL);
	}

	public function login_css_enqueues() {
		$css = $this->build_admin_login_page_css($this->login_logo_url);
		if ($css !== '') {
			echo '<style type="text/css">' . $css . '</style>';
		}
	}

	public function admin_login_page_css($image) {
		$image = $this->normalize_login_logo_url($image);
		return $image === '' ? '' : $this->build_admin_login_page_css($image);
	}

	private function normalize_login_logo_url($url) {
		if (!is_string($url)) {
			return '';
		}

		$url = trim(wp_check_invalid_utf8($url));
		if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
			return '';
		}

		$parts = wp_parse_url($url);
		if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
			return '';
		}

		$scheme = strtolower($parts['scheme']);
		if (!in_array($scheme, array('http', 'https'), true)) {
			return '';
		}

		$host = $this->normalize_login_logo_host($parts['host']);
		if ($host === '') {
			return '';
		}

		$port = '';
		if (isset($parts['port'])) {
			$port_number = (int) $parts['port'];
			if ($port_number < 1 || $port_number > 65535) {
				return '';
			}
			$port = ':' . $port_number;
		}

		$path = isset($parts['path']) ? $this->encode_login_logo_uri_component($parts['path'], false) : '';
		$query = isset($parts['query']) ? '?' . $this->encode_login_logo_uri_component($parts['query'], true) : '';
		$fragment = isset($parts['fragment']) ? '#' . $this->encode_login_logo_uri_component($parts['fragment'], true) : '';
		$normalized = $scheme . '://' . $host . $port . $path . $query . $fragment;
		$normalized = esc_url_raw($normalized, array('http', 'https'));

		return filter_var($normalized, FILTER_VALIDATE_URL) !== false ? $normalized : '';
	}

	private function normalize_login_logo_host($host) {
		$host = trim((string) $host);
		if ($host === '') {
			return '';
		}

		$has_brackets = $host[0] === '[' && substr($host, -1) === ']';
		$unbracketed_host = $has_brackets ? substr($host, 1, -1) : $host;
		if (filter_var($unbracketed_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			return '[' . strtolower($unbracketed_host) . ']';
		}
		if ($has_brackets || strpos($host, '[') !== false || strpos($host, ']') !== false) {
			return '';
		}
		if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			return $host;
		}

		$normalizer = new \MxpDevTools\DomainExpiry\DomainNormalizer();
		$host = $normalizer->to_ascii($host);
		if ($host === '') {
			return '';
		}
		if ($host !== 'localhost' && !$normalizer->is_valid_ascii_domain($host)) {
			return '';
		}

		return $host;
	}

	private function encode_login_logo_uri_component($value, $allow_question_mark) {
		$allowed = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&\'()*+,;=:@/';
		if ($allow_question_mark) {
			$allowed .= '?';
		}

		$hex = '0123456789ABCDEF';
		$output = '';
		$length = strlen($value);
		for ($i = 0; $i < $length; $i++) {
			$character = $value[$i];
			if ($character === '%' && $i + 2 < $length && ctype_xdigit($value[$i + 1]) && ctype_xdigit($value[$i + 2])) {
				$output .= $character . $value[++$i] . $value[++$i];
				continue;
			}
			if (ord($character) < 128 && strpos($allowed, $character) !== false) {
				$output .= $character;
				continue;
			}

			$byte = ord($character);
			$output .= '%' . $hex[$byte >> 4] . $hex[$byte & 15];
		}

		return $output;
	}

	private function build_admin_login_page_css($image) {
		if ($image === '') {
			return '';
		}

		$width = 0;
		$height = 0;
		$attachment_url = preg_replace('/[?#].*$/', '', $image);
		$img_id = attachment_url_to_postid($attachment_url);
		if ($img_id) {
			$img_meta = wp_get_attachment_metadata($img_id);
			if (is_array($img_meta) && isset($img_meta['width'], $img_meta['height'])) {
				$width = absint($img_meta['width']);
				$height = absint($img_meta['height']);
			}
		}

		$background_size = 'auto 80px';
		$height_rule = '';
		if ($width > 0 && $height > 0) {
			$display_width = min($width, 320);
			$display_height = max(1, (int) round($height * ($display_width / $width)));
			$background_size = $display_width . 'px auto';
			$height_rule = "\n\theight: " . $display_height . 'px;';
		}

		return 'body.login div#login h1 a {' .
			"\n\tbackground-image: url(\"" . $image . '");' .
			"\n\tbackground-size: " . $background_size . ';' .
			$height_rule .
			"\n\twidth: 100%;" .
			"\n\tbackground-position: bottom;" .
			"\n}";
	}

	public function login_redirect($redirect_to, $requested_redirect_to, $user) {
		if (is_wp_error($user) || !($user instanceof \WP_User)) {
			return $redirect_to;
		}

		if (is_string($requested_redirect_to) && $requested_redirect_to !== '') {
			$validated_redirect = wp_validate_redirect($requested_redirect_to, '');
			if ($validated_redirect !== '') {
				return $validated_redirect;
			}
		}

		$dashboard_roles = apply_filters('mxp_dev_admin_roles', array('editor', 'administrator', 'author', 'shop_manager'));
		if (!is_array($dashboard_roles)) {
			return $redirect_to;
		}
		$dashboard_roles = array_filter($dashboard_roles, 'is_string');

		if (array_intersect((array) $user->roles, $dashboard_roles)) {
			return admin_url();
		}

		return $redirect_to;
	}

	public function login_page_url_title() {
		return esc_attr(get_bloginfo('name', 'display'));
	}

	public function login_page_url() {
		return get_bloginfo('url');
	}

	public function get_edit_user_link($link, $user_id) {
		if (is_array(MDT_DISALLOW_FILE_MODS_ADMINS) && in_array($user_id, MDT_DISALLOW_FILE_MODS_ADMINS) && get_current_user_id() != $user_id) {
			return '#';
		}
		return $link;
	}

	public function filter_user_row_actions(array $actions, \WP_User $user) {
		if (is_array(MDT_DISALLOW_FILE_MODS_ADMINS) && in_array($user->ID, MDT_DISALLOW_FILE_MODS_ADMINS) && get_current_user_id() != $user->ID) {
			if (isset($actions['switch_to_user'])) {
				unset($actions['switch_to_user']);
			}
			if (isset($actions['delete'])) {
				unset($actions['delete']);
			}
			if (isset($actions['edit'])) {
				unset($actions['edit']);
			}
			if (isset($actions['resetpassword'])) {
				unset($actions['resetpassword']);
			}
		}
		return $actions;
	}

	public function modify_action_link($actions, $plugin_file, $plugin_data, $context) {
		if (strpos($plugin_file, 'mxp-dev-tools') === 0 && isset($actions['delete'])) {
			unset($actions['delete']);
			return $actions;
		} else {
			return $actions;
		}
	}

	public function plugin_display_none() {
		global $wp_list_table;
		$h = array('mxp-dev-tools/mxp-snippets.php');
		$myplugins = $wp_list_table->items;
		foreach ($myplugins as $key => $val) {
			if (in_array($key, $h) && !MDT_SNIPPETS_DISPLAY) {
				unset($wp_list_table->items[$key]);
			}
		}
	}

	public function disable_this_plugin_updates($value) {
		$pluginsNotUpdatable = [
			'mxp-dev-tools/mxp-snippets.php',
		];
		if (isset($value) && is_object($value)) {
			foreach ($pluginsNotUpdatable as $plugin) {
				if (isset($value->response[$plugin])) {
					unset($value->response[$plugin]);
				}
			}
		}
		return $value;
	}

	public function pre_update_site_option_auto_update_plugins($auto_updates, $old_value, $option = '', $network_id = '') {
		if (is_array($auto_updates) && !in_array('mxp-dev-tools/index.php', $auto_updates, true)) {
			$auto_updates[] = 'mxp-dev-tools/index.php';
		}
		return $auto_updates;
	}

	//最佳化主題樣式相關
}
