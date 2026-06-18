<?php
namespace MxpDevTools;

if (!defined('WPINC')) {
	die;
}

trait PluginReplace {

	public function pluginreplace_page_cb() {
		$this->page_wraper('上傳取代外掛/主題', function () {
			wp_localize_script($this->plugin_slug . '-plugin-replace', 'MxpReplace', array(
				'ajaxurl' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('mxp-ajax-nonce-for-plugin-replace'),
				'max_upload' => wp_max_upload_size(),
			));
			wp_enqueue_script($this->plugin_slug . '-plugin-replace');
			?>
			<div id="mxp-replace-wrap">
				<h3>上傳 ZIP 檔案取代現有外掛或主題</h3>
				<p class="description">上傳修改過的外掛或主題 ZIP 檔，系統會自動比對並取代伺服器上的現有版本。取代前會自動建立備份。</p>
				<table class="form-table">
					<tr>
						<th>類型</th>
						<td>
							<label><input type="radio" name="mxp_replace_type" value="plugin" checked> 外掛</label>&nbsp;&nbsp;
							<label><input type="radio" name="mxp_replace_type" value="theme"> 主題</label>
						</td>
					</tr>
					<tr>
						<th>ZIP 檔案</th>
						<td><input type="file" id="mxp_replace_file" accept=".zip"></td>
					</tr>
				</table>
				<p><button type="button" id="mxp_replace_upload" class="button button-primary" disabled>上傳並檢查</button></p>
				<div id="mxp_replace_result"></div>
			</div>
			<?php
		});
	}

	public function mxp_ajax_upload_replace_package() {
		if (!is_super_admin()) {
			wp_send_json_error(array('msg' => '權限不足'));
		}
		if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'mxp-ajax-nonce-for-plugin-replace')) {
			wp_send_json_error(array('msg' => '驗證失敗，請重新整理後再試'));
		}
		if (!isset($_FILES['package']) || $_FILES['package']['error'] !== UPLOAD_ERR_OK) {
			wp_send_json_error(array('msg' => '檔案上傳失敗'));
		}

		$type = isset($_POST['type']) ? sanitize_text_field($_POST['type']) : 'plugin';
		if (!in_array($type, array('plugin', 'theme'), true)) {
			wp_send_json_error(array('msg' => '無效的類型'));
		}

		// 驗證 ZIP MIME
		$file_type = wp_check_filetype($_FILES['package']['name'], array('zip' => 'application/zip'));
		if (empty($file_type['ext'])) {
			wp_send_json_error(array('msg' => '僅接受 .zip 檔案'));
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		global $wp_filesystem;

		// 解壓到暫存目錄
		$tmp_dir = $this->get_mxpdev_tmp_dir() . DIRECTORY_SEPARATOR . 'replace-' . wp_generate_password(8, false);
		if (!$wp_filesystem->mkdir($tmp_dir)) {
			wp_send_json_error(array('msg' => '無法建立暫存目錄'));
		}

		$unzip_result = unzip_file($_FILES['package']['tmp_name'], $tmp_dir);
		if (is_wp_error($unzip_result)) {
			$wp_filesystem->delete($tmp_dir, true);
			wp_send_json_error(array('msg' => '解壓失敗：' . $unzip_result->get_error_message()));
		}

		// 找到解壓後的根目錄
		$dirs = glob($tmp_dir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
		$files_root = glob($tmp_dir . DIRECTORY_SEPARATOR . '*.php') ?: [];

		$source_dir = $tmp_dir;
		$is_single_file_package = false;
		if (count($dirs) === 1 && empty($files_root)) {
			// 標準資料夾型：ZIP 內有一個子資料夾
			$source_dir = $dirs[0];
		} elseif (empty($dirs) && count($files_root) >= 1) {
			// 單檔外掛型：ZIP 內直接是 PHP 檔案（無子資料夾）
			$is_single_file_package = true;
			$source_dir = $tmp_dir;
		}

		// 解析 header
		$info = $this->_parse_package_header($source_dir, $type);
		if ($info === false) {
			$wp_filesystem->delete($tmp_dir, true);
			wp_send_json_error(array('msg' => $type === 'plugin' ? '找不到有效的外掛 header（Plugin Name）' : '找不到有效的主題 header（Theme Name）'));
		}

		// 比對已安裝
		$match = $this->_find_installed_match($info, $type);

		// 儲存暫存路徑到 transient（5 分鐘有效）
		$session_key = 'mxp_replace_' . get_current_user_id();
		set_transient($session_key, array(
			'tmp_dir' => $tmp_dir,
			'source_dir' => $source_dir,
			'type' => $type,
			'info' => $info,
			'match' => $match,
			'is_single_file_package' => $is_single_file_package,
		), 300);

		wp_send_json_success(array(
			'info' => $info,
			'match' => $match,
		));
	}

	public function mxp_ajax_confirm_replace() {
		if (!is_super_admin()) {
			wp_send_json_error(array('msg' => '權限不足'));
		}
		if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'mxp-ajax-nonce-for-plugin-replace')) {
			wp_send_json_error(array('msg' => '驗證失敗'));
		}

		$session_key = 'mxp_replace_' . get_current_user_id();
		$session = get_transient($session_key);
		if (empty($session)) {
			wp_send_json_error(array('msg' => '作業已逾時，請重新上傳'));
		}
		delete_transient($session_key);

		$type = $session['type'];
		$source_dir = $session['source_dir'];
		$tmp_dir = $session['tmp_dir'];
		$match = $session['match'];
		$info = $session['info'];

		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		global $wp_filesystem;

		if (empty($match['slug'])) {
			$wp_filesystem->delete($tmp_dir, true);
			wp_send_json_error(array('msg' => '找不到對應的已安裝項目'));
		}

		$was_active = $match['is_active'];
		$target_path = $match['path'];
		$is_single = !empty($match['is_single_file']);

		// 外掛：先停用
		if ($type === 'plugin' && $was_active) {
			deactivate_plugins($match['file'], true);
		}

		if ($is_single) {
			// 單檔外掛：取代單一 .php 檔案
			$source_file = $source_dir . DIRECTORY_SEPARATOR . $info['main_file'];
			if (!file_exists($source_file)) {
				// 如果 main_file 在 tmp_dir 根（source_dir = tmp_dir 時）
				$source_file = $tmp_dir . DIRECTORY_SEPARATOR . $info['main_file'];
			}
			if (!file_exists($source_file)) {
				$wp_filesystem->delete($tmp_dir, true);
				if ($was_active) {
					activate_plugin($match['file']);
				}
				wp_send_json_error(array('msg' => '找不到上傳的外掛主檔案'));
			}

			// 備份原檔案
			$backup_path = $target_path . '.bak.' . time();
			if (!$wp_filesystem->copy($target_path, $backup_path, true)) {
				if ($was_active) {
					activate_plugin($match['file']);
				}
				$wp_filesystem->delete($tmp_dir, true);
				wp_send_json_error(array('msg' => '備份原檔案失敗'));
			}

			// 覆蓋
			if (!$wp_filesystem->copy($source_file, $target_path, true)) {
				// rollback
				$wp_filesystem->copy($backup_path, $target_path, true);
				if ($was_active) {
					activate_plugin($match['file']);
				}
				$wp_filesystem->delete($tmp_dir, true);
				wp_send_json_error(array('msg' => '取代失敗，已自動回滾'));
			}

			// 清理
			$wp_filesystem->delete($tmp_dir, true);
			// 保留最新一份備份
			$parent_dir = dirname($target_path);
			$basename = basename($target_path);
			$old_baks = glob($parent_dir . DIRECTORY_SEPARATOR . $basename . '.bak.*') ?: [];
			if (count($old_baks) > 1) {
				sort($old_baks);
				array_pop($old_baks);
				foreach ($old_baks as $old) {
					$wp_filesystem->delete($old, false);
				}
			}
		} else {
			// 資料夾型外掛/主題：取代整個目錄
			$backup_path = $target_path . '.bak.' . time();
			if (!$wp_filesystem->move($target_path, $backup_path)) {
				if ($type === 'plugin' && $was_active) {
					activate_plugin($match['file']);
				}
				$wp_filesystem->delete($tmp_dir, true);
				wp_send_json_error(array('msg' => '備份原目錄失敗'));
			}

			if (!$wp_filesystem->move($source_dir, $target_path)) {
				// rollback
				$wp_filesystem->move($backup_path, $target_path);
				if ($type === 'plugin' && $was_active) {
					activate_plugin($match['file']);
				}
				$wp_filesystem->delete($tmp_dir, true);
				wp_send_json_error(array('msg' => '取代失敗，已自動回滾'));
			}

			// 清理
			$wp_filesystem->delete($tmp_dir, true);
			$parent_dir = dirname($target_path);
			$slug = basename($target_path);
			$old_baks = glob($parent_dir . DIRECTORY_SEPARATOR . $slug . '.bak.*') ?: [];
			if (count($old_baks) > 1) {
				sort($old_baks);
				array_pop($old_baks);
				foreach ($old_baks as $old) {
					$wp_filesystem->delete($old, true);
				}
			}
		}

		wp_send_json_success(array(
			'was_active' => $was_active,
			'name' => $info['name'],
			'version' => $info['version'],
			'type' => $type,
			'file' => $match['file'],
		));
	}

	public function mxp_ajax_replace_set_status() {
		if (!is_super_admin()) {
			wp_send_json_error(array('msg' => '權限不足'));
		}
		if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'mxp-ajax-nonce-for-plugin-replace')) {
			wp_send_json_error(array('msg' => '驗證失敗'));
		}

		$action_type = sanitize_text_field($_POST['action_type'] ?? '');
		$type = sanitize_text_field($_POST['type'] ?? 'plugin');
		$file = sanitize_text_field($_POST['file'] ?? '');

		if ($type === 'plugin') {
			if ($action_type === 'activate') {
				$result = activate_plugin($file);
				if (is_wp_error($result)) {
					wp_send_json_error(array('msg' => '啟用失敗：' . $result->get_error_message()));
				}
				wp_send_json_success(array('msg' => '外掛已啟用'));
			}
			wp_send_json_success(array('msg' => '外掛保持停用狀態'));
		}

		if ($type === 'theme') {
			if ($action_type === 'activate') {
				switch_theme(sanitize_text_field($_POST['slug'] ?? ''));
				wp_send_json_success(array('msg' => '主題已啟用'));
			}
			wp_send_json_success(array('msg' => '主題保持未啟用狀態'));
		}

		wp_send_json_error(array('msg' => '未知的類型'));
	}

	public function mxp_ajax_replace_rollback() {
		if (!is_super_admin()) {
			wp_send_json_error(array('msg' => '權限不足'));
		}
		if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'mxp-ajax-nonce-for-plugin-replace')) {
			wp_send_json_error(array('msg' => '驗證失敗'));
		}

		$type = sanitize_text_field($_POST['type'] ?? 'plugin');
		$slug = sanitize_text_field($_POST['slug'] ?? '');
		if (empty($slug)) {
			wp_send_json_error(array('msg' => '缺少 slug'));
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		global $wp_filesystem;

		$base_dir = $type === 'plugin' ? WP_PLUGIN_DIR : get_theme_root();
		$target_path = $base_dir . DIRECTORY_SEPARATOR . $slug;
		// 判斷是單檔外掛還是資料夾
		$is_single = false;
		if ($type === 'plugin' && !is_dir($target_path) && file_exists($target_path . '.php')) {
			$target_path = $target_path . '.php';
			$is_single = true;
		}

		$baks = glob($target_path . '.bak.*') ?: [];
		if (empty($baks)) {
			// 資料夾型嘗試另一種 pattern
			$baks = glob($base_dir . DIRECTORY_SEPARATOR . $slug . '.bak.*') ?: [];
		}

		if (empty($baks)) {
			wp_send_json_error(array('msg' => '找不到備份'));
		}

		sort($baks);
		$latest_bak = array_pop($baks);

		if ($is_single) {
			// 單檔：直接覆蓋
			if (!$wp_filesystem->copy($latest_bak, $target_path, true)) {
				wp_send_json_error(array('msg' => '回滾失敗'));
			}
			$wp_filesystem->delete($latest_bak, false);
		} else {
			// 資料夾型
			$wp_filesystem->delete($target_path, true);
			if (!$wp_filesystem->move($latest_bak, $target_path)) {
				wp_send_json_error(array('msg' => '回滾失敗'));
			}
		}

		wp_send_json_success(array('msg' => '已回滾到上一個版本'));
	}

	/**
	 * 解析外掛/主題 header
	 */
	private function _parse_package_header($dir, $type) {
		if ($type === 'theme') {
			$style = $dir . DIRECTORY_SEPARATOR . 'style.css';
			if (!file_exists($style)) {
				return false;
			}
			$headers = get_file_data($style, array(
				'name' => 'Theme Name',
				'version' => 'Version',
				'slug' => 'Text Domain',
			));
			if (empty($headers['name'])) {
				return false;
			}
			$headers['slug'] = !empty($headers['slug']) ? $headers['slug'] : basename($dir);
			return $headers;
		}

		// 外掛：遍歷根目錄 PHP 檔找 Plugin Name
		$php_files = glob($dir . DIRECTORY_SEPARATOR . '*.php') ?: [];
		foreach ($php_files as $php_file) {
			$headers = get_file_data($php_file, array(
				'name' => 'Plugin Name',
				'version' => 'Version',
				'slug' => 'Text Domain',
			));
			if (!empty($headers['name'])) {
				$headers['slug'] = !empty($headers['slug']) ? $headers['slug'] : basename($dir);
				$headers['main_file'] = basename($php_file);
				return $headers;
			}
		}
		return false;
	}

	/**
	 * 比對已安裝的外掛/主題
	 */
	private function _find_installed_match($info, $type) {
		$result = array(
			'slug' => '',
			'name' => '',
			'version' => '',
			'is_active' => false,
			'path' => '',
			'file' => '',
			'is_single_file' => false,
		);

		if ($type === 'theme') {
			$theme = wp_get_theme($info['slug']);
			if ($theme->exists()) {
				$result['slug'] = $info['slug'];
				$result['name'] = $theme->get('Name');
				$result['version'] = $theme->get('Version');
				$result['is_active'] = (get_stylesheet() === $info['slug']);
				$result['path'] = $theme->get_stylesheet_directory();
				$result['file'] = $info['slug'];
			}
			return $result;
		}

		// 外掛
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all_plugins = get_plugins();
		$slug = $info['slug'];
		$main_file = isset($info['main_file']) ? $info['main_file'] : '';

		foreach ($all_plugins as $plugin_file => $plugin_data) {
			// WordPress 外掛 file 格式：
			// 資料夾型: "folder-name/main-file.php" → dirname = "folder-name"
			// 單檔型:   "hello.php"                 → dirname = "."
			$plugin_dir = dirname($plugin_file);
			$is_single = ($plugin_dir === '.');

			if ($is_single) {
				$plugin_slug = basename($plugin_file, '.php');
			} else {
				$plugin_slug = $plugin_dir;
			}

			// 比對方式：slug 相符，或單檔外掛的檔名完全相符
			$matched = ($plugin_slug === $slug);
			if (!$matched && $is_single && $main_file !== '' && $plugin_file === $main_file) {
				$matched = true;
			}
			// 額外 fallback：比對 Text Domain
			if (!$matched && !empty($plugin_data['TextDomain']) && $plugin_data['TextDomain'] === $slug) {
				$matched = true;
			}

			if ($matched) {
				$result['slug'] = $slug;
				$result['name'] = $plugin_data['Name'];
				$result['version'] = $plugin_data['Version'];
				$result['is_active'] = is_plugin_active($plugin_file);
				$result['is_single_file'] = $is_single;
				$result['file'] = $plugin_file;
				if ($is_single) {
					// 單檔外掛的路徑是檔案本身
					$result['path'] = WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . $plugin_file;
				} else {
					$result['path'] = WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . $plugin_dir;
				}
				break;
			}
		}
		return $result;
	}
}
