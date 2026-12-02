<?php
if (!defined('WPINC')) {
	die;
}
if (!class_exists('WP_List_Table')) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}
class Mxp_Plugins_List_Table extends WP_List_Table {
	private $table_id = 'mxp_plugins_list_table';
	public function prepare_items() {
		$columns = $this->get_columns();
		$hidden = $this->get_hidden_columns();
		$sortable = $this->get_sortable_columns();
		$this->waiting_info('on');
		$data = $this->table_data();
		$this->waiting_info('off');
		$this->handle_actions();
		//usort($data, array(&$this, 'sort_data'));
		$this->_column_headers = array($columns, $hidden, $sortable);
		$this->items = $data;
	}
	public function get_columns() {
		$columns = array(
			'id' => __('ID', 'mxp-dev-tools'),
			'cb' => __('Actions', 'mxp-dev-tools'),
			'name' => __('Plugin Name', 'mxp-dev-tools'),
			'slug' => __('Plugin Identifier', 'mxp-dev-tools'),
			'hosted' => __('Hosted Resources', 'mxp-dev-tools'),
			'dlink' => __('Download Link', 'mxp-dev-tools'),
			'status' => __('Status', 'mxp-dev-tools'),
			'file' => __('Local File', 'mxp-dev-tools'),
			'description' => __('Plugin Description', 'mxp-dev-tools'),
		);

		return $columns;
	}
	public function get_hidden_columns() {
		return array('slug', 'hosted', 'dlink', 'file');
	}
	public function get_sortable_columns() {
		return array(); //array('id' => array('id', false));
	}
	public function column_slug($items) {
		return $items['slug'];
	}
	public function get_bulk_actions() {
		$actions = array(
			'install' => __('Install', 'mxp-dev-tools'),
			'activate' => __('Activate', 'mxp-dev-tools'),
		);
		return $actions;
	}
	public function handle_actions() {
		//change to AJAX method
	}
	public function column_cb($item) {
		return sprintf('<input type="checkbox" class="plugins_list" data-id="p_%s" name="plugins[]"/><textarea id="p_%s" style="display:none">%s</textarea>', $item['id'], $item['id'], json_encode($item));
	}
	public function column_name($item) {
		$viewDetailsLink = $item['name'];
		$dlink = isset($item['dlink']) ? $item['dlink'] : '';
		if (strpos($dlink, 'https://downloads.wordpress.org') === 0) {
			$viewDetailsLink = sprintf('<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s" data-title="%s">%s</a>',
				esc_url(network_admin_url('plugin-install.php?tab=plugin-information&plugin=' . urlencode($item['slug']) .
					'&TB_iframe=true&width=600&height=550')),
				/* translators: %s: plugin name. */
				esc_attr(sprintf(__('More about %s', 'mxp-dev-tools'), $item['name'])),
				esc_attr($item['name']),
				$item['name']
			);
		}
		return $viewDetailsLink;
	}
	public function column_status($item) {
		$status = $item['status'];
		switch ($status) {
		case 'install':
			$status = __('Not installed', 'mxp-dev-tools');
			break;
		case 'latest_installed':
			$status = __('Latest version installed', 'mxp-dev-tools');
			break;
		case 'update_available':
			$status = __('Update required', 'mxp-dev-tools');
			break;
		default:
			$status = $item['status'];
			break;
		}
		return sprintf('<div class="p_%s">%s</div>', $item['id'], $status);
	}
	public function table_data() {
		$response = wp_remote_get('https://raw.githubusercontent.com/nczz/work_with_wordpress/master/plugins_list.json?t=' . time());
		if (is_array($response) && !is_wp_error($response) && $response['response']['code'] == 200) {
			$data = json_decode($response['body'], true);
			if (!$data) {
				echo __('<br/>Please report the following error details to im@mxp.tw:<br/>Invalid format:<br/><pre>', 'mxp-dev-tools') . esc_html(print_r($response, true)) . '</pre>';
				wp_die();
			}
		} else {
			echo __('<br/>Please report the following error details to im@mxp.tw:<br/>The file does not exist or the server encountered an error:<br/><pre>', 'mxp-dev-tools') . esc_html(print_r($response, true)) . '</pre>';
			wp_die();
		}
		$requests = [];
		for ($i = 0; $i < count($data); ++$i) {
			if ($data[$i]['dlink'] == "") {
				$requests[] = [
					'url' => 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=' . $data[$i]['slug'] . '&request[locale]=zh_TW&request[wp_version]=' . get_bloginfo('version'),
					'headers' => ['Accept' => 'application/json'],
				];
			}
		}
		if (class_exists('WpOrg\Requests\Requests')) {
			$responses = WpOrg\Requests\Requests::request_multiple($requests/*, $options*/);
		} else {
			$responses = Requests::request_multiple($requests/*, $options*/);
		}
		$resp_obj = [];
		foreach ($responses as $r_index => $p_info) {
			$plugin_info = isset($p_info->body) ? json_decode($p_info->body) : '';
			if (json_last_error() === JSON_ERROR_NONE && property_exists($plugin_info, 'slug')) {
				$resp_obj[$plugin_info->slug] = $plugin_info;
			}
		}
		for ($i = 0; $i < count($data); ++$i) {
			$data[$i]['id'] = $i + 1;
			$wp = isset($resp_obj[$data[$i]['slug']]) ? $resp_obj[$data[$i]['slug']] : ''; //$this->check_status_from_wp($data[$i]['slug']);
			if (!empty($wp) && $data[$i]['dlink'] == "" && property_exists($wp, 'version') && property_exists($wp, 'download_link')) {
				$data[$i]['version'] = $wp->version;
				$data[$i]['dlink'] = $wp->download_link;
			} else {
				$data[$i]['version'] = isset($data[$i]['version']) ? $data[$i]['version'] : '0.0.0';
			}
			$local = $this->check_status_from_local($data[$i]);
			$data[$i]['status'] = $local['status'];
			$data[$i]['file'] = $local['file'];
			$data[$i]['activated'] = is_plugin_active($local['file']);
		}
		return $data;
	}
	//$api = (Object){name:plugin_name,slug:plugin_slug,version:plugin_version}
	private function check_status_from_local($api) {
		if (!function_exists('install_plugin_install_status')) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		$pluginInfo = install_plugin_install_status($api);
		return $pluginInfo;
	}
	private function check_status_from_wp($slug) {
		if (!function_exists('plugins_api')) {
			include_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		if (false === ($plugin_info = get_transient($this->table_id . 'cache' . $slug))) {
			$plugin_info = plugins_api('plugin_information',
				array(
					'slug' => $slug,
					'fields' => array(
						'downloaded' => false,
						'rating' => false,
						//'contributors' => false,
						'short_description' => false,
						'sections' => false,
						//'requires' => false,
						'ratings' => false,
						'last_updated' => false,
						'added' => false,
						'tags' => false,
						'compatibility' => false,
						'homepage' => false,
						'donate_link' => false,
					),
				)
			);
			set_transient($this->table_id . 'cache' . $slug, $plugin_info, 20 * MINUTE_IN_SECONDS);
		}
		return $plugin_info;
	}
	public function column_id($item) {
		$actions = array();
		/* translators: %s: internal plugin row ID. */
		$actions['activate'] = sprintf(__('<button type="button" class="button button-default mxp-activate" data-id="p_%s" disabled>Activate</button>', 'mxp-dev-tools'), $item['id']);
		/* translators: %s: internal plugin row ID. */
		$actions['update'] = sprintf(__('<button type="button" class="button button-default mxp-update" data-id="p_%s" disabled>Update</button>', 'mxp-dev-tools'), $item['id']);
		/* translators: %s: internal plugin row ID. */
		$actions['install'] = sprintf(__('<button type="button" class="button button-default mxp-install" data-id="p_%s" disabled>Install</button>', 'mxp-dev-tools'), $item['id']);
		return sprintf('%1$s %2$s', $item['id'], $this->row_actions($actions));
	}
	public function column_default($item, $column_name) {
		switch ($column_name) {
		case 'id':
		// case 'name':
		case 'slug':
		case 'description':
		case 'status':
			return $item[$column_name];
		default:
			return esc_html(print_r($item, true));
		}
	}
	private function waiting_info($flag) {
		if ($flag == 'on') {
			ob_start();
			echo __('<div id="mxp_info">Please wait while the list loads. This may take a while because plugin versions are checked in real time.</div>', 'mxp-dev-tools');
			ob_flush();
			flush();
			ob_end_clean();
		} else {
			echo '<style>#mxp_info{display:none;}</style>';
		}
	}
	private function sort_data($a, $b) {
		$valid_columns = array('id', 'name', 'slug', 'status', 'description');
		$orderby = 'id';
		$order = 'asc';
		if (!empty($_GET['orderby'])) {
			$orderby = sanitize_text_field($_GET['orderby']);
			if (!in_array($orderby, $valid_columns, true)) {
				$orderby = 'id';
			}
		}
		if (!empty($_GET['order'])) {
			$order = sanitize_text_field($_GET['order']);
		}
		$result = strnatcmp($a[$orderby] ?? '', $b[$orderby] ?? '');
		if ($order === 'asc') {
			return $result;
		}
		return -$result;
	}

}