<?php
/**
 * Main plugin database administration pages.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('WPINC')) {
	die;
}

trait MxpDevToolsDatabasePages {
	public function wpdboptimizemethods_page_cb() {
		$this->page_wraper(__('WordPress Database Optimization', 'mxp-dev-tools'), function () {
			wp_localize_script($this->plugin_slug . '-db-optimize', 'MXP', array(
				'ajaxurl' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('mxp-ajax-nonce-for-db-optimize'),
			));
			wp_enqueue_script($this->plugin_slug . '-db-optimize');
			global $wpdb;
			$big_options = $wpdb->get_results("SELECT option_name AS `Option Name`, LENGTH(option_value) AS `Size` FROM {$wpdb->options} WHERE autoload='yes' ORDER BY length(option_value) DESC LIMIT 25", ARRAY_A);
			foreach ($big_options as $key => $option) {
				$option['Size'] = round($option['Size'] / 1024, 2) . ' KB';
				$option[__('Actions', 'mxp-dev-tools')] = '<button type="button" class="autoload_off_btn button button-secondary" data-option_name="' . esc_attr($option['Option Name']) . __('">Disable Autoload</button>', 'mxp-dev-tools');
				$big_options[$key] = $option;
			}
			echo __('<h3>Top 25 Resource-Intensive Database Records</h3>', 'mxp-dev-tools');
			echo $this->build_table($big_options);
			echo __('<h3>Clean Up Unused Theme and Plugin Settings</h3>', 'mxp-dev-tools');
			echo __('<p>Many plugins and themes leave records in the options table after installation, activation, and testing. If they are not removed, they can accumulate and slow down the site.</p>', 'mxp-dev-tools');
			echo __('<button id="go_clean_options" data-step="1" type="button" class="button button-primary">Get Cleanup List</button></br>', 'mxp-dev-tools');
			echo '<div id="go_clean_options_result"></div></br>';
			echo __('<h3>Remove Duplicate Post Meta</h3>', 'mxp-dev-tools');
			echo __('<button id="go_clean_postmeta" data-step="1" type="button" class="button button-primary">Get Cleanup List</button></br>', 'mxp-dev-tools');
			echo '<div id="go_clean_postmeta_result"></div></br>';
			echo __('<h3>Remove Duplicate User Meta</h3>', 'mxp-dev-tools');
			echo __('<button id="go_clean_usermeta" data-step="1" type="button" class="button button-primary">Get Cleanup List</button></br>', 'mxp-dev-tools');
			echo '<div id="go_clean_usermeta_result"></div></br>';
			echo __('<h3>Remove Orphaned Post/Comment Meta</h3>', 'mxp-dev-tools');
			echo __('<p>When content is deleted manually or by a plugin, its related meta data may remain and accumulate as database clutter.</p>', 'mxp-dev-tools');
			$orphan_postmeta_count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} wp ON wp.ID = pm.post_id WHERE wp.ID IS NULL");
			$orphan_commentmeta_count = $wpdb->get_var("SELECT COUNT(*) as row_count FROM {$wpdb->commentmeta} WHERE comment_id NOT IN (SELECT comment_id FROM {$wpdb->comments})");
			echo __('<p><button id="go_clean_orphan_postmeta" type="button" class="button button-primary">Delete ', 'mxp-dev-tools') . $orphan_postmeta_count . __(' orphaned Post Meta records</button></p>', 'mxp-dev-tools');
			echo __('<p><button id="go_clean_orphan_commentmeta" type="button" class="button button-primary">Delete ', 'mxp-dev-tools') . $orphan_commentmeta_count . __(' orphaned Comment Meta records</button></p>', 'mxp-dev-tools');
			echo '<div id="go_clean_orphan_result"></div></br>';
			echo __('<h3>Reset Metabox Positions for All Users</h3>', 'mxp-dev-tools');
			$user_metabox_count = $wpdb->get_var("SELECT COUNT(umeta_id) FROM {$wpdb->base_prefix}usermeta WHERE meta_key LIKE 'meta-box-order_%'");
			echo __('<p><button id="go_reset_user_metabox" type="button" class="button button-primary">Delete ', 'mxp-dev-tools') . $user_metabox_count . __(' records</button></p>', 'mxp-dev-tools');
			echo __('<h3>Create Database Indexes</h3>', 'mxp-dev-tools');
			echo __('Install and use these plugins together: <a href="https://tw.wordpress.org/plugins/index-wp-mysql-for-speed/" target="_blank">Index WP MySQL For Speed</a> and <a href="https://tw.wordpress.org/plugins/index-wp-users-for-speed/" target="_blank">Index WP Users For Speed</a>.', 'mxp-dev-tools');
			echo __('<h3>Optimize User Role Database Reads</h3>', 'mxp-dev-tools');
			echo __('Install this plugin: <a href="https://github.com/humanmade/roles-to-taxonomy" target="_blank">Roles to Taxonomy</a> — It improves performance by using the Taxonomy system to read and write default user roles.', 'mxp-dev-tools');
			echo __('<h3>Fix Database Collation</h3>', 'mxp-dev-tools');
			echo __('Install this plugin: <a href="https://tw.wordpress.org/plugins/database-collation-fix/" target="_blank">Database Collation Fix</a> — It fixes compatibility issues during database conversion when plugins create tables with the default character set instead of specifying one.', 'mxp-dev-tools');
			echo __('<h3>Reset User Roles and Capabilities</h3>', 'mxp-dev-tools');
			echo __('Install this plugin: <a href="https://tw.wordpress.org/plugins/reset-roles-and-capabilities/" target="_blank">Reset Roles and Capabilities</a> — It resets user roles and capabilities when installed and activated.', 'mxp-dev-tools');
			echo __('<h3>Reinstall WordPress</h3>', 'mxp-dev-tools');
			echo __('<p>Sometimes starting over is the best optimization. <font color="red">Warning: This action cannot be undone. Proceed with caution!</font></p>', 'mxp-dev-tools');
			echo __('<p><button id="go_reset_wp" type="button" class="button button-primary">Reset Site</button></p>', 'mxp-dev-tools');

		});
	}

	public function dbreplacemethods_page_cb() {
		$this->page_wraper(__('Database Search and Replace', 'mxp-dev-tools'), function () {
			global $wpdb;
			echo __('Current database:', 'mxp-dev-tools');
			$dbs = $wpdb->get_results("SHOW DATABASES", ARRAY_A);
			$current_db = $wpdb->dbname;
			if (isset($_GET['dbname']) && $_GET['dbname'] != '') {
				$current_db = sanitize_text_field($_GET['dbname']);
			}
			wp_localize_script($this->plugin_slug . '-db-search-replace', 'MXP', array(
				'ajaxurl' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('mxp-ajax-nonce-for-db-search-replace-' . $current_db),
			));
			wp_enqueue_script($this->plugin_slug . '-db-search-replace');
			echo '<select id="select_dbname">';
			$check_db_exists = false;
			foreach ($dbs as $db) {
				if ($db['Database'] != 'information_schema') {
					echo '<option value="' . esc_attr($db['Database']) . '" ' . selected($current_db, $db['Database']) . '>' . esc_html($db['Database']) . '</option>';
					if ($db['Database'] == $current_db) {
						$check_db_exists = true;
					}
				}
			}
			if (!$check_db_exists) {
				$current_db = $wpdb->dbname;
			}
			echo '</select></br>';
			$tables = $wpdb->get_results("SHOW FULL TABLES FROM `{$current_db}`", ARRAY_A);
			echo __('1. Select the tables to search and replace:</br>', 'mxp-dev-tools');
			$tables_arr = array();
			$tables_arr[] = array(__('Select', 'mxp-dev-tools') => '<input type="checkbox" id="check_all" class="check_all" name="check_all" value="ALL">', __('Table', 'mxp-dev-tools') => __('All Tables', 'mxp-dev-tools'), __('Result', 'mxp-dev-tools') => '');
			echo '<fieldset>';
			foreach ($tables as $key => $table) {
				$table_name = $table['Tables_in_' . $current_db];
				$table_type = $table['Table_type'];
				if ($table_type != 'BASE TABLE') {
					continue;
				}
				// $break_line = '</br>';
				// echo '<label><input type="checkbox" class="select_tables" name="table[]" value="' . esc_attr($table_name) . '">' . esc_html($table_name) . '<span id="' . $table_name . '"></span></label>' . $break_line;
				$tables_arr[] = array(__('Select', 'mxp-dev-tools') => '<input type="checkbox" class="select_tables" name="table[]" value="' . esc_attr($table_name) . '">', __('Table', 'mxp-dev-tools') => esc_html($table_name), __('Result', 'mxp-dev-tools') => '<div class="table_result" id="' . esc_attr($table_name) . '"></div>');
			}
			echo $this->build_table($tables_arr);
			echo '</fieldset>';
			echo __('2. Enter the search strings (one matching pair per line; spaces before or after line breaks are treated as search or replacement characters):', 'mxp-dev-tools');
			echo '<fieldset>';
			$demo = 'http://www.mxp.tw' . PHP_EOL . 'http:\/\/www.mxp.tw' . PHP_EOL . 'mxp.tw';
			echo '<textarea id="replace_from" rows="5" cols="50">' . $demo . '</textarea>';
			echo '</fieldset>';
			echo __('3. Enter the replacement strings (one matching pair per line; spaces before or after line breaks are treated as search or replacement characters):', 'mxp-dev-tools');
			echo '<fieldset>';
			$host = esc_html($_SERVER['HTTP_HOST']);
			$demo2 = 'https://' . $host . PHP_EOL . 'https:\/\/' . $host . PHP_EOL . $host;
			echo '<textarea id="replace_to" rows="5" cols="50">' . $demo2 . '</textarea>';
			echo '</fieldset>';
			echo '<fieldset>';
			echo __('4. Preview the number of affected records', 'mxp-dev-tools');
			echo __('</br><button type="button" class="button button-secondary" id="replace_preview">Preview</button></br>', 'mxp-dev-tools');
			echo '<div id="preview_result"></div>';
			echo '</fieldset>';
			echo '<fieldset>';
			echo __('5. Confirm and run the replacement', 'mxp-dev-tools');
			echo __('</br><button type="button" class="button button-primary" id="go_replace">Replace</button></br>', 'mxp-dev-tools');
			echo '<div id="replace_result"></div>';
			echo '</fieldset>';
		});
		// echo $this->build_table($tables);

	}

	public function dbopmethods_page_cb() {
		$this->page_wraper(__('Browse and Export Databases', 'mxp-dev-tools'), function () {
			global $wpdb;
			$table = $wpdb->options;
			$column = 'option_name';
			$key_column = 'option_id';
			$value_column = 'option_value';

			if (is_multisite()) {
				$table = $wpdb->sitemeta;
				$column = 'meta_key';
				$key_column = 'meta_id';
				$value_column = 'meta_value';
			}
			$option_prefix = 'mxp_dev_zipfile_';
			$step_0_option_name = 'mxp_dev_packfile_step0';
			$key = $option_prefix . '%';

			$sql = '
            SELECT COUNT(*)
            FROM ' . $table . '
            WHERE ' . $column . ' LIKE %s
            ORDER BY ' . $key_column . ' ASC
            ';
			$total_batch_count = $wpdb->get_var($wpdb->prepare($sql, $key));
			$mysqldump_option_prefix = 'mxp_dev_mysqldump_file_';
			$key = $mysqldump_option_prefix . '%';
			$sql = '
            SELECT *
            FROM ' . $table . '
            WHERE ' . $column . ' LIKE %s
            ORDER BY ' . $key_column . ' ASC
            ';
			$total_mysqldump_count = $wpdb->get_results($wpdb->prepare($sql, $key), ARRAY_A);
			$key = $step_0_option_name . '%';
			$sql = '
            SELECT COUNT(*)
            FROM ' . $table . '
            WHERE ' . $column . ' LIKE %s
            ORDER BY ' . $key_column . ' ASC
            ';
			$total_packing_count = $wpdb->get_var($wpdb->prepare($sql, $key));

			wp_localize_script($this->plugin_slug . '-db-optimize', 'MXP', array(
				'ajaxurl' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('mxp-ajax-nonce-for-db-optimize'),
				'background_process' => $total_packing_count,
				'mysqldump_process' => $total_mysqldump_count,
			));
			wp_enqueue_script($this->plugin_slug . '-db-optimize');
			$dump_db = array();
			foreach ($total_mysqldump_count as $key => $mydump) {
				$total_mysqldump_ops = get_site_option($mydump[$column], '');
				if ($total_mysqldump_ops != '') {
					$db = $total_mysqldump_ops['db'];
					if (!isset($dump_db[$db])) {
						$dump_db[$db] = array();
					}
					$dump_db[$db]['status'] = $total_mysqldump_ops['status'];
					$dump_db[$db]['filename'] = $total_mysqldump_ops['filename'];
					$dump_db[$db]['filepath'] = $total_mysqldump_ops['filepath'];
				}
			}
			if (isset($_GET['database']) && $_GET['database'] != '') {
				$database_name = sanitize_text_field($_GET['database']);
				$tbs = $wpdb->get_results(
					$wpdb->prepare("SELECT TABLE_NAME AS Table_Name, ENGINE AS Engine, TABLE_TYPE AS Table_Type, TABLE_ROWS AS Table_Rows, CREATE_TIME AS Create_Time, TABLE_COLLATION AS Collation, TABLE_COMMENT AS Comment FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s", $database_name), ARRAY_A);
				$wp_tbs = array_values($wpdb->tables());
				$dropdown_list = array(__('All Tables', 'mxp-dev-tools') => '');
				foreach ($tbs as $key => $tabls_info) {
					$sql_dump_link = admin_url('admin-ajax.php?action=mxp_ajax_mysqldump&database=' . $database_name . '&table=' . $tbs[$key]['Table_Name']);
					$sql_dump_link = add_query_arg('_wpnonce', wp_create_nonce('mxp-mysqldump-' . $database_name . '-' . $tbs[$key]['Table_Name']), $sql_dump_link);
					$download_link = '<a target="_blank" href="' . esc_url($sql_dump_link) . __('" class="mxp_mysqldump_link button">Export</a>', 'mxp-dev-tools');
					$tbs[$key][__('Actions', 'mxp-dev-tools')] = $download_link;
					$dropdown_list[$tbs[$key]['Table_Name']] = $sql_dump_link;
					if (in_array($tbs[$key]['Table_Name'], $wp_tbs)) {
						$tbs[$key]['Table_Name'] = '<strong><font color="blue">' . $tbs[$key]['Table_Name'] . '</font></strong>';
					}
				}
				$sql_dump_link = admin_url('admin-ajax.php?action=mxp_ajax_mysqldump&database=' . $database_name . '&table=ALL');
				$sql_dump_link = add_query_arg('_wpnonce', wp_create_nonce('mxp-mysqldump-' . $database_name . '-ALL'), $sql_dump_link);
				$dropdown_list[__('All Tables', 'mxp-dev-tools')] = $sql_dump_link;
				$table = $this->build_table($tbs);
				echo '<a href="' . esc_url(admin_url("admin.php?page=mxp-db-op-methods")) . __('">Back</a></br><hr></br>', 'mxp-dev-tools');
				echo '<select id="mxp_dump_select">';
				foreach ($dropdown_list as $table_name => $link) {
					echo '<option value="' . esc_attr($link) . '">' . esc_html($table_name) . '</option>';
				}
				echo '</select>';
				echo __('<button type="button" class="button" id="mxp_dump_btn">Export</button></br>', 'mxp-dev-tools');
				echo '<script>jQuery("#mxp_dump_btn").click(function(){window.open(jQuery("#mxp_dump_select").val(), "_blank").focus();});</script>';
				echo $table;
			} else {
				$dbs = $wpdb->get_results("SHOW DATABASES;", ARRAY_A);
				$colls_set = array();
				$colls = $wpdb->get_results("SHOW COLLATION", ARRAY_A);
				foreach ($colls as $colls_index => $row) {
					if ($row["Default"]) {
						$colls_set[$row["Charset"]][-1] = $row["Collation"];
					} else {
						$colls_set[$row["Charset"]][] = $row["Collation"];
					}
				}
				ksort($colls_set);
				foreach ($colls_set as $key => $val) {
					asort($colls_set[$key]);
				}
				$filter_dbs = [];
				foreach ($dbs as $key => $db) {
					$database_name = $db['Database'];
					if ($database_name != 'information_schema') {
						$collection = $wpdb->get_results(
							"SHOW CREATE DATABASE {$database_name}"
							, ARRAY_A);
						$col = '';
						$collection = $collection[0]['Create Database'];
						if (preg_match('~ COLLATE ([^ ]+)~', $collection, $match)) {
							$col = $match[1];
						} elseif (preg_match('~ CHARACTER SET ([^ ]+)~', $collection, $match)) {
							// default collation
							$col = $colls_set[$match[1]][-1];
						}
						$mod_database_name = $database_name;
						if ($database_name == $wpdb->dbname) {
							$mod_database_name = '<strong><font color="blue">
                        ' . $database_name . '</font></strong>';
						}
						if (isset($dump_db[$database_name])) {
							$filter_dbs[] = array('DB Name' => $mod_database_name, 'Collation' => esc_html($col), __('Actions', 'mxp-dev-tools') => '<a class="button" href="' . esc_url(admin_url("admin.php?page=mxp-db-op-methods&database=" . $database_name)) . __('">View Tables</a>', 'mxp-dev-tools'), __('Export Database', 'mxp-dev-tools') => '<button type="button" class="mxp_mysqldump  button" data-database="' . $database_name . '" data-step="2" data-dump_file_name="' . $dump_db[$database_name]['filename'] . '" data-dump_file_path="' . $dump_db[$database_name]['filepath'] . __('">Download</button>', 'mxp-dev-tools'));
						} else {
							$filter_dbs[] = array('DB Name' => $mod_database_name, 'Collation' => esc_html($col), __('Actions', 'mxp-dev-tools') => '<a class="button" href="' . esc_url(admin_url("admin.php?page=mxp-db-op-methods&database=" . $database_name)) . __('">View Tables</a>', 'mxp-dev-tools'), __('Export Database', 'mxp-dev-tools') => '<button type="button" class="mxp_mysqldump  button" data-database="' . $database_name . __('" data-step="1">Run</button>', 'mxp-dev-tools'));
						}
					}
				}
				$db_server_info = $wpdb->get_results("SHOW VARIABLES like '%version%'", ARRAY_A);
				$table = $this->build_table($filter_dbs);
				$table2 = $this->build_table($db_server_info);
				echo $table;
				echo '</br>';
				echo $table2;
				echo '</br>';
				$wp_content_dir = str_replace('/', DIRECTORY_SEPARATOR, WP_CONTENT_DIR . '/' . 'index.php');
				$wp_content_upload_dir = str_replace('/', DIRECTORY_SEPARATOR, WP_CONTENT_DIR . '/uploads/');
				$wp_mu_plugins_dir = str_replace('/', DIRECTORY_SEPARATOR, WP_CONTENT_DIR . '/mu-plugins/index.php');
				$mxp_download_wp_content_with_uploads = admin_url('admin-ajax.php?action=mxp_current_plugin_download&path=' . base64_encode($wp_content_dir) . '&type=folder&context=wp-content');
				$mxp_download_wp_content_with_uploads = add_query_arg('_wpnonce', wp_create_nonce('mxp-download-current-plugins-' . base64_encode($wp_content_dir)), $mxp_download_wp_content_with_uploads);
				$mxp_download_wp_content_without_uploads = admin_url('admin-ajax.php?action=mxp_current_plugin_download&path=' . base64_encode($wp_content_dir) . '&type=folder&context=wp-content&exclude_path=' . base64_encode($wp_content_upload_dir));
				$mxp_download_wp_content_without_uploads = add_query_arg('_wpnonce', wp_create_nonce('mxp-download-current-plugins-' . base64_encode($wp_content_dir)), $mxp_download_wp_content_without_uploads);

				$mxp_download_mu_plugins = admin_url('admin-ajax.php?action=mxp_current_plugin_download&path=' . base64_encode($wp_mu_plugins_dir) . '&type=folder&context=mu-plugins');
				$mxp_download_mu_plugins = add_query_arg('_wpnonce', wp_create_nonce('mxp-download-current-plugins-' . base64_encode($wp_mu_plugins_dir)), $mxp_download_mu_plugins);
				$check_mu_plugins = '';
				$mu_plugins_dir = str_replace('/', DIRECTORY_SEPARATOR, WP_CONTENT_DIR . '/mu-plugins/');
				if (!file_exists($mu_plugins_dir)) {
					$check_mu_plugins = 'disabled';
					$mxp_download_mu_plugins = '#';
				}
				$abspath = str_replace('/', DIRECTORY_SEPARATOR, ABSPATH);
				$wp_config_dir_path = $abspath . 'wp-config.php';
				if (!file_exists($wp_config_dir_path)) {
					$file = $this->get_filename_dir_path('wp-config.php');
					if (count($file) > 0) {
						$wp_config_dir_path = $file[0];
					}
				}
				$mxp_download_wp_config = admin_url('admin-ajax.php?action=mxp_current_plugin_download&path=' . base64_encode($wp_config_dir_path) . '&type=file&context=wp-config');
				$mxp_download_wp_config = add_query_arg('_wpnonce', wp_create_nonce('mxp-download-current-plugins-' . base64_encode($wp_config_dir_path)), $mxp_download_wp_config);

				$download_link = '<ul><li>
                <button type="button" class="button pack_wp_content" data-path="' . base64_encode($wp_content_dir) . '" data-nonce="' . wp_create_nonce('mxp-download-current-plugins-' . base64_encode($wp_content_dir)) . __('" data-exclude_path="" >Package the wp-content Directory (Including uploads)</button></li><li>
                <button type="button" class="button pack_wp_content_batch_mode" data-path="', 'mxp-dev-tools') . base64_encode($wp_content_dir) . '" data-nonce="' . wp_create_nonce('mxp-download-current-plugins-' . base64_encode($wp_content_dir)) . __('" data-exclude_path="" >Package the wp-content Directory in Batches (Including uploads)</button></li><li>
                <button type="button" class="button pack_wp_content" data-path="', 'mxp-dev-tools') . base64_encode($wp_content_dir) . '" data-nonce="' . wp_create_nonce('mxp-download-current-plugins-' . base64_encode($wp_content_dir)) . '" data-exclude_path="' . base64_encode($wp_content_upload_dir) . __('">Package the wp-content Directory (Excluding uploads)</button></li><li>
                <button type="button" class="button pack_wp_content_batch_mode" data-path="', 'mxp-dev-tools') . base64_encode($wp_content_dir) . '" data-nonce="' . wp_create_nonce('mxp-download-current-plugins-' . base64_encode($wp_content_dir)) . '" data-exclude_path="' . base64_encode($wp_content_upload_dir) . __('">Package the wp-content Directory in Batches (Excluding uploads)</button></li><li>
                <button type="button" class="button cleanup_mxpdev">Clear Plugin Cache Directory and Settings</button></li><li>
                <a target="_blank" href="', 'mxp-dev-tools') . $mxp_download_mu_plugins . '" ' . $check_mu_plugins . __(' class="button ">Package the mu-plugins Directory</a></li><li>
                <a target="_blank" href="', 'mxp-dev-tools') . $mxp_download_wp_config . __('" class="button ">Package the wp-config.php File</a></li></ul>', 'mxp-dev-tools');
				echo $download_link;
			}
		});
	}
}
