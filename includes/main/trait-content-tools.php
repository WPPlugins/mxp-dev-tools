<?php
/**
 * Main plugin PHP, theme, plugin, and content administration pages.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('WPINC')) {
	die;
}

trait MxpDevToolsContentTools {
	public function getphpinfo_page_cb() {
		$this->page_wraper(__('View Server PHP Settings', 'mxp-dev-tools'), function () {
			ob_start();
			phpinfo();
			$info_arr = array();
			$info_lines = explode("\n", strip_tags(ob_get_clean(), "<tr><td><h2>"));
			$cat = "General";
			foreach ($info_lines as $line) {
				// new cat?
				preg_match("~<h2>(.*)</h2>~", $line, $title) ? $cat = $title[1] : null;
				if (preg_match("~<tr><td[^>]+>([^<]*)</td><td[^>]+>([^<]*)</td></tr>~", $line, $val)) {
					$info_arr[$cat][$val[1]] = $val[2];
				} elseif (preg_match("~<tr><td[^>]+>([^<]*)</td><td[^>]+>([^<]*)</td><td[^>]+>([^<]*)</td></tr>~", $line, $val)) {
					$info_arr[$cat][$val[1]] = array("local" => $val[2], "master" => $val[3]);
				}
			}
			$this->phpinfo_print_r($info_arr);
		});
	}

	public function themearchive_page_cb() {
		$this->page_wraper(__('Theme Packaging Tool', 'mxp-dev-tools'), function () {
			$all_themes = wp_get_themes();
			$themes_arr = array();
			foreach ($all_themes as $theme_slug => $theme_info) {
				$child_theme = '';
				if ($child_theme = $theme_info->parent()) {
					$child_theme = $child_theme->display('Name');
				} else {
					$child_theme = __('None', 'mxp-dev-tools');
				}
				$path = str_replace('/', DIRECTORY_SEPARATOR, $theme_info->get_stylesheet_directory() . '/style.css');
				$type = 'folder';
				$context = 'themes';
				$mxp_download_action_link = admin_url('admin-ajax.php?action=mxp_current_plugin_download&path=' . base64_encode($path) . '&type=' . $type . '&context=' . $context);
				$mxp_download_action_link = add_query_arg('_wpnonce', wp_create_nonce('mxp-download-current-plugins-' . base64_encode($path)), $mxp_download_action_link);
				$download_link = '<a class="button" target="_blank" href="' . esc_url($mxp_download_action_link) . __('" class="mxp_plugin_download_link">Package Theme</a>', 'mxp-dev-tools');
				// echo "<li>" . $child_theme . " " . $theme_info->display('Name') . "(" . $theme_info->display('Version') . ") ->" . $theme_info->display('Status') . " By " . $theme_info->display('Author') . " | " . $download_link . "</li>";
				$themes_arr[] = array(__('Name', 'mxp-dev-tools') => $theme_info->display('Name'), __('Parent Theme', 'mxp-dev-tools') => $child_theme, __('Author', 'mxp-dev-tools') => $theme_info->display('Author'), __('Actions', 'mxp-dev-tools') => $download_link);
			}
			echo $this->build_table($themes_arr);
		});
	}
	public function searchplugin_page_cb() {
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all_plugins = get_plugins();
		$slugs = array();
		foreach ($all_plugins as $key => $info) {
			$slug = explode('/', $key);
			$slugs[] = $slug[0];
		}
		wp_localize_script($this->plugin_slug . '-search-plugins', 'MxpSearchPlugins', array(
			'ajaxurl' => admin_url('admin-ajax.php'),
			'nonce' => wp_create_nonce('mxp-ajax-nonce-for-search-plugins'),
			'install_plugins' => $slugs,
		));

		wp_enqueue_script($this->plugin_slug . '-search-plugins');
		echo '<div id="search_iframe"></div>';
	}

	public function listauthorplugin_page_cb() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-plugin-install-list-table.php';
		$transient = 'mxp-plugins';
		$cached = get_transient($transient);
		if (false !== $cached) {
			echo $cached;
			return;
		}
		$_POST['tab'] = 'mxp-plugins';
		ob_start();
		$table = new \WP_Plugin_Install_List_Table();
		$table->prepare_items();
		$table->display();
		$content = ob_get_clean();
		set_transient($transient, $content, DAY_IN_SECONDS);
		echo $content;
	}

	public function changepostowner_page_cb() {
		$this->page_wraper(__('Change Sitewide Content Ownership', 'mxp-dev-tools'), function () {
			$ps = get_post_types(array('exclude_from_search' => false), 'names', 'or');
			$select = __('<p>Select a content type: <select name="mxp_dev_post_type"><option value="">All</option>', 'mxp-dev-tools');
			foreach ($ps as $key => $value) {
				$select .= '<option value="' . $value . '">' . $value . '</option>';
			}
			$select .= '</select></p>';
			echo "<form name='post_owner' method='POST'>" . $select . __('<p>Select a user:', 'mxp-dev-tools') . wp_dropdown_users(array('name' => 'mxp_dev_post_author', 'selected' => 1, 'echo' => false)) . "</p><input type='hidden' name='nonce' value='" . wp_create_nonce('mxp-dev-change-owner-page') . __('\'><input type=\'submit\' value=\'Submit\' class=\'button action\'/></form>', 'mxp-dev-tools');
		});
		if (isset($_POST['nonce']) && wp_verify_nonce($_POST['nonce'], 'mxp-dev-change-owner-page') && isset($_POST['mxp_dev_post_author'])) {
			global $wpdb;
			$uid = 1;
			$type = empty($_POST['mxp_dev_post_type']) ? "" : $_POST['mxp_dev_post_type'];
			if (is_numeric($_POST['mxp_dev_post_author'])) {
				$uid = $_POST['mxp_dev_post_author'];
			}
			if ($type == "") {
				$wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}posts SET post_author = %s", $uid));
			} else {
				$wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}posts SET post_author = %s WHERE post_type = %s", $uid, $type));
			}
			echo __('<p>Updated successfully.</p>', 'mxp-dev-tools');
		} else if (!empty($_POST)) {
			echo __('<p>Invalid action.</p>', 'mxp-dev-tools');
		}
	}
}
