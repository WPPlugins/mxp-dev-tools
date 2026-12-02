<?php
namespace MxpDevTools;

if (!defined('WPINC')) {
    die;
}

trait PluginsList {

    public function modify_action_link($actions, $plugin_file, $plugin_data, $context) {
        if (strpos($plugin_file, 'mxp-dev-tools') === 0 && isset($actions['delete'])) {
            unset($actions['delete']);
            return $actions;
        } else {
            return $actions;
        }
    }

    public function mxp_add_plugin_download_link($actions, $plugin_file, $plugin_data, $context) {
        if (!is_super_admin()) {
            return $actions;
        }
        $new_actions = array();
        if (strpos($plugin_file, '/') !== false) {
            $type = 'folder';
        } else {
            $type = 'file';
        }
        $path = '';
        switch ($context) {
        case 'mustuse':
            $path = str_replace('/', DIRECTORY_SEPARATOR, WPMU_PLUGIN_DIR . '/' . $plugin_file);
            break;
        case 'dropins':
            $path = str_replace('/', DIRECTORY_SEPARATOR, WP_CONTENT_DIR . '/' . $plugin_file);
            break;
        case 'all':
        case 'active':
        case 'active':
        case 'inactive':
        case 'recently_activated':
        case 'auto-update-disabled':
        case 'upgrade':
        default:
            $path = str_replace('/', DIRECTORY_SEPARATOR, WP_PLUGIN_DIR . '/' . $plugin_file);
            break;
        }
        if ($path != '') {
            $mxp_download_action_link = admin_url('admin-ajax.php?action=mxp_current_plugin_download&path=' . base64_encode($path) . '&type=' . $type . '&context=' . $context);
            $mxp_download_action_link = add_query_arg('_wpnonce', wp_create_nonce('mxp-download-current-plugins-' . base64_encode($path)), $mxp_download_action_link);
            $download_link            = '<a target="_blank" href="' . esc_url($mxp_download_action_link) . __('" class="mxp_plugin_download_link">Package Plugin</a>', 'mxp-dev-tools');

            $new_actions['mxp-donwload-current-plugin'] = $download_link;
        }
        return array_merge($new_actions, $actions);
    }

    public function mxp_ajax_install_plugin() {
        $nonce = sanitize_text_field(isset($_POST['nonce']) == true ? $_POST['nonce'] : "");
        if (!wp_verify_nonce($nonce, 'mxp-ajax-nonce-for-plugin-list') && !wp_verify_nonce($nonce, 'mxp-ajax-nonce-for-themeforest-list')) {
            wp_send_json_error(array('errorCode' => 'invalid_nonce', 'errorMessage' => __('Invalid request source. Refresh the page and try again.', 'mxp-dev-tools')));
        }
        $activated = sanitize_text_field(isset($_POST['activated']) == true ? $_POST['activated'] : "");
        $file      = sanitize_text_field(isset($_POST['file']) == true ? $_POST['file'] : "");
        $dlink     = isset($_POST['dlink']) == true ? esc_url_raw($_POST['dlink']) : "";
        $slug      = sanitize_text_field(isset($_POST['slug']) == true ? $_POST['slug'] : "");
        $update    = sanitize_text_field(isset($_POST['update']) == true ? $_POST['update'] : "");
        $version   = sanitize_text_field(isset($_POST['version']) == true ? $_POST['version'] : "");
        $name      = sanitize_text_field(isset($_POST['name']) == true ? $_POST['name'] : "");
        if ($activated == "" || $dlink == "" || $slug == "" || $version == "" || $name == "") {
            wp_send_json_error(array('errorCode' => 'missing_params', 'errorMessage' => __('Invalid request data. Required fields are missing.', 'mxp-dev-tools')));
        }
        if (empty($update) && ($activated === 'true' || $file != 'false')) {
            wp_send_json_error(array('errorCode' => 'already_installed', 'errorMessage' => __('This plugin is already installed.', 'mxp-dev-tools')));
        }
        if (!wp_is_file_mod_allowed('mxp_ajax_install_plugin')) {
            wp_send_json_error(array('errorCode' => 'file_mod_disallowed', 'errorMessage' => __('File operations are disabled (the current user is not on the allowlist).', 'mxp-dev-tools')));
        }
        include_once ABSPATH . 'wp-admin/includes/file.php';
        include_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        $skin = new \WP_Ajax_Upgrader_Skin();
        $args = array();
        if (!empty($update)) {
            $args = array('overwrite_package' => true);
        }
        $upgrader = new \Plugin_Upgrader($skin);
        $result   = $upgrader->install($dlink, $args);
        $status   = array('messages' => $skin->get_upgrade_messages());

        // 硬錯誤：安裝流程本身失敗
        if (is_wp_error($result)) {
            $status['errorCode']    = $result->get_error_code();
            $status['errorMessage'] = $result->get_error_message();
            wp_send_json_error($status);
        } elseif (is_wp_error($skin->result)) {
            $status['errorCode']    = $skin->result->get_error_code();
            $status['errorMessage'] = $skin->result->get_error_message();
            wp_send_json_error($status);
        } elseif (is_null($result)) {
            global $wp_filesystem;
            $status['errorCode']    = 'unable_to_connect_to_filesystem';
            $status['errorMessage'] = __('Unable to connect to the filesystem. Please confirm your credentials.');
            if ($wp_filesystem instanceof \WP_Filesystem_Base && is_wp_error($wp_filesystem->errors) && $wp_filesystem->errors->get_error_code()) {
                $status['errorMessage'] = esc_html($wp_filesystem->errors->get_error_message());
            }
            wp_send_json_error($status);
        }

        // 走到這裡 = 外掛安裝/更新本身成功（$result === true）
        // skin->get_errors() 可能包含語言包等附帶操作的非致命錯誤
        if ($skin->get_errors()->get_error_code()) {
            $status['warning'] = $skin->get_error_messages();
        }

        if (!function_exists('install_plugin_install_status')) {
            require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        }
        $pluginInfo     = install_plugin_install_status(array('name' => $name, 'slug' => $slug, 'version' => $version));
        $status['info'] = json_encode($pluginInfo);
        wp_send_json_success($status);
    }

    public function mxp_ajax_install_plugin_from_url() {
        if (!wp_is_file_mod_allowed('mxp_ajax_install_plugin_from_url')) {
            wp_send_json_error(array('errorCode' => 'file_mod_disallowed', 'errorMessage' => __('File operations are disabled (the current user is not on the allowlist).', 'mxp-dev-tools')));
        }
        $nonce = sanitize_text_field(isset($_POST['nonce']) == true ? $_POST['nonce'] : "");
        if (!wp_verify_nonce($nonce, 'mxp-ajax-nonce-for-search-plugins')) {
            wp_send_json_error(array('errorCode' => 'invalid_nonce', 'errorMessage' => __('Invalid request source. Refresh the page and try again.', 'mxp-dev-tools')));
        }

        $dlink = isset($_POST['dlink']) == true ? esc_url_raw($_POST['dlink']) : "";
        if ($dlink == "") {
            wp_send_json_error(array('errorCode' => 'missing_dlink', 'errorMessage' => __('No download link was provided.', 'mxp-dev-tools')));
        }
        $slug = sanitize_text_field(isset($_POST['slug']) == true ? $_POST['slug'] : "");
        $name = sanitize_text_field(isset($_POST['name']) == true ? $_POST['name'] : "");
        if ($slug == "" || $name == "") {
            wp_send_json_error(array('errorCode' => 'missing_params', 'errorMessage' => __('Invalid plugin data. Missing slug or name.', 'mxp-dev-tools')));
        }
        include_once ABSPATH . 'wp-admin/includes/file.php';
        include_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        $skin     = new \WP_Ajax_Upgrader_Skin();
        $upgrader = new \Plugin_Upgrader($skin);
        $result   = $upgrader->install($dlink);
        $status   = array('messages' => $skin->get_upgrade_messages());

        if (is_wp_error($result)) {
            $status['errorCode']    = $result->get_error_code();
            $status['errorMessage'] = $result->get_error_message();
            wp_send_json_error($status);
        } elseif (is_wp_error($skin->result)) {
            $status['errorCode']    = $skin->result->get_error_code();
            $status['errorMessage'] = $skin->result->get_error_message();
            wp_send_json_error($status);
        } elseif (is_null($result)) {
            global $wp_filesystem;
            $status['errorCode']    = 'unable_to_connect_to_filesystem';
            $status['errorMessage'] = __('Unable to connect to the filesystem. Please confirm your credentials.');
            if ($wp_filesystem instanceof \WP_Filesystem_Base && is_wp_error($wp_filesystem->errors) && $wp_filesystem->errors->get_error_code()) {
                $status['errorMessage'] = esc_html($wp_filesystem->errors->get_error_message());
            }
            wp_send_json_error($status);
        }

        // 安裝成功，附帶 warning（語言包等非致命錯誤）
        if ($skin->get_errors()->get_error_code()) {
            $status['warning'] = $skin->get_error_messages();
        }

        if (!function_exists('install_plugin_install_status')) {
            require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        }
        $pluginInfo     = install_plugin_install_status(array('name' => $name, 'slug' => $slug, 'version' => '0.1'));
        $status['info'] = $pluginInfo;
        if (isset($_POST['active']) && $_POST['active'] == 1) {
            $activate_result = activate_plugin($pluginInfo['file']);
            if (is_wp_error($activate_result)) {
                $status['warning'] = trim(($status['warning'] ?? '') . __(' Plugin installed, but activation failed: ', 'mxp-dev-tools') . wp_strip_all_tags($activate_result->get_error_message()));
            }
        }
        wp_send_json_success($status);
    }

    public function mxp_ajax_activate_plugin() {
        $nonce = sanitize_text_field(isset($_POST['nonce']) == true ? $_POST['nonce'] : "");
        if (!wp_verify_nonce($nonce, 'mxp-ajax-nonce-for-plugin-list') && !wp_verify_nonce($nonce, 'mxp-ajax-nonce-for-themeforest-list')) {
            wp_send_json_error(array('activated' => false, 'errorCode' => 'invalid_nonce', 'errorMessage' => __('Invalid request source. Refresh the page and try again.', 'mxp-dev-tools')));
        }
        $name = sanitize_text_field(isset($_POST['name']) == true ? $_POST['name'] : "");
        $file = isset($_POST['file']) ? sanitize_text_field($_POST['file']) : $this->get_plugin_file($name);
        if (empty($file)) {
            /* translators: %s: plugin name. */
            wp_send_json_error(array('activated' => false, 'errorCode' => 'plugin_not_found', 'errorMessage' => sprintf(__('Plugin file not found; cannot activate (name: %s).', 'mxp-dev-tools'), $name)));
        }
        $activate_result = activate_plugin($file);
        if (is_wp_error($activate_result)) {
            wp_send_json_error(array('activated' => false, 'errorCode' => $activate_result->get_error_code(), 'errorMessage' => wp_strip_all_tags($activate_result->get_error_message())));
        }
        if (is_plugin_active($file)) {
            wp_send_json_success(array('activated' => true));
        } else {
            wp_send_json_error(array('activated' => false, 'errorCode' => 'activation_failed', 'errorMessage' => __('Plugin activation failed (file: ', 'mxp-dev-tools') . $file . __('), possibly due to a fatal error or dependency issue.', 'mxp-dev-tools')));
        }
    }

    public function mxp_ajax_install_theme() {
        if (!wp_is_file_mod_allowed('mxp_ajax_install_theme')) {
            wp_send_json_error(array('errorCode' => 'file_mod_disallowed', 'errorMessage' => __('File operations are disabled (the current user is not on the allowlist).', 'mxp-dev-tools')));
        }
        $nonce = sanitize_text_field(isset($_POST['nonce']) == true ? $_POST['nonce'] : "");
        $dlink = isset($_POST['dlink']) == true ? esc_url_raw($_POST['dlink']) : "";
        if (!wp_verify_nonce($nonce, 'mxp-ajax-nonce-for-themeforest-list') || $dlink == "") {
            wp_send_json_error(array('errorCode' => 'invalid_request', 'errorMessage' => __('Invalid request (nonce verification failed or the download link is missing).', 'mxp-dev-tools')));
        }
        include_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        $skin     = new \WP_Ajax_Upgrader_Skin();
        $upgrader = new \Theme_Upgrader($skin);
        $result   = $upgrader->install($dlink);
        $status   = array('messages' => $skin->get_upgrade_messages());

        if (is_wp_error($result)) {
            $status['errorCode']    = $result->get_error_code();
            $status['errorMessage'] = $result->get_error_message();
            wp_send_json_error($status);
        } elseif (is_wp_error($skin->result)) {
            $status['errorCode']    = $skin->result->get_error_code();
            $status['errorMessage'] = $skin->result->get_error_message();
            wp_send_json_error($status);
        } elseif (is_null($result)) {
            global $wp_filesystem;
            $status['errorCode']    = 'unable_to_connect_to_filesystem';
            $status['errorMessage'] = __('Unable to connect to the filesystem. Please confirm your credentials.');
            if ($wp_filesystem instanceof \WP_Filesystem_Base && is_wp_error($wp_filesystem->errors) && $wp_filesystem->errors->get_error_code()) {
                $status['errorMessage'] = esc_html($wp_filesystem->errors->get_error_message());
            }
            wp_send_json_error($status);
        }

        // 安裝成功，附帶 warning（語言包等非致命錯誤）
        if ($skin->get_errors()->get_error_code()) {
            $status['warning'] = $skin->get_error_messages();
        }

        wp_send_json_success($status);
    }

    public function mxp_ajax_current_plugin_download_action() {
        $check_zip_module = (class_exists('ZipArchive') && method_exists('ZipArchive', 'open')) ? true : false;
        if (!$check_zip_module) {
            die(__('The PHP ZIP module is not installed or enabled, so ZipArchive cannot create the archive.', 'mxp-dev-tools'));
        }
        if (!is_super_admin()) {
            exit(__('Only site super admins can use this feature.', 'mxp-dev-tools'));
        }
        $path         = sanitize_text_field($_GET['path'] ?? '');
        $type         = sanitize_text_field($_GET['type'] ?? '');
        $context      = sanitize_text_field($_GET['context'] ?? '');
        $exclude_path = isset($_GET['exclude_path']) ? sanitize_text_field($_GET['exclude_path']) : '';
        if (empty($path) || empty($type) || !in_array($type, array('file', 'folder'), true) || empty($context) || !wp_verify_nonce($_GET['_wpnonce'] ?? '', 'mxp-download-current-plugins-' . $path)) {
            exit(__('Request verification failed. Please try again.', 'mxp-dev-tools'));
        }
        $path = base64_decode($path, true);
        if ($path == false) {
            exit(__('Path validation request failed. Please try again.', 'mxp-dev-tools'));
        }
        // 限制路徑必須在 ABSPATH 或其父目錄內（wp-config.php 可能在上一層）
        $check_path = $type == 'file' ? $path : dirname($path);
        $real = realpath($check_path);
        $abspath_real = realpath(ABSPATH);
        $abspath_parent = dirname($abspath_real);
        if ($real === false || (strpos($real, $abspath_real) !== 0 && strpos($real, $abspath_parent) !== 0)) {
            exit(__('Path is outside the allowed range.', 'mxp-dev-tools'));
        }
        if (!empty($exclude_path)) {
            $exclude_path = base64_decode($exclude_path, true);
            if ($exclude_path == false) {
                exit(__('Exclusion path validation request failed. Please try again.', 'mxp-dev-tools'));
            }
        }
        $zip           = new \ZipArchive();
        $zip_file_name = '';
        $zip_file_path = '';
        if ($type == 'file') {
            if (!file_exists($path)) {
                exit($path . __(' file does not exist.', 'mxp-dev-tools'));
            }
            $zip_file_name = basename($path) . '.zip';
            $tmp_dir       = $this->get_mxpdev_tmp_dir();
            $zip_file_path = $tmp_dir . DIRECTORY_SEPARATOR . $zip_file_name;
            $zip->open($zip_file_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            if (!$zip) {
                exit(__('ZIP archiver error', 'mxp-dev-tools'));
            }
            $zip->addFromString(basename($path), file_get_contents($path));
        } else {
            if (!file_exists(dirname($path))) {
                exit(dirname($path) . __(' path does not exist.', 'mxp-dev-tools'));
            }
            $split_path    = explode(DIRECTORY_SEPARATOR, $path);
            $zip_file_name = $split_path[count($split_path) - 2] . '.zip';
            $relative_path = realpath(dirname($path) . '/..'); //for support php5.3 up | dirname($path, 2) php7.0 up;
            $tmp_dir       = $this->get_mxpdev_tmp_dir();
            $zip_file_path = $tmp_dir . DIRECTORY_SEPARATOR . $zip_file_name;
            $zip->open($zip_file_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            if (!$zip) {
                exit(__('ZIP archiver error', 'mxp-dev-tools'));
            }
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(dirname($path)),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($files as $name => $file) {
                if (!$file->isDir()) {
                    $file_path = $file->getRealPath();
                    $add_flag  = true;
                    if ($exclude_path != '' && strpos($file_path, $exclude_path) !== false) {
                        $add_flag = false;
                    }
                    $zip_relative_path = str_replace($relative_path . DIRECTORY_SEPARATOR, '', $file_path);
                    if ($add_flag) {
                        $zip->addFile($file_path, str_replace(DIRECTORY_SEPARATOR, '/', $zip_relative_path));
                    }
                }
            }
        }
        $zip->close();
        if ($zip_file_path != '' && file_exists($zip_file_path)) {
            ob_clean();
            header('Content-Description: File Transfer');
            // header('Content-Type: application/octet-stream');
            header('Content-type: application/zip');
            header('Content-Disposition: attachment; filename="' . $zip_file_name . '"');
            header('Expires: 0');
            header('Cache-Control: no-cache');
            header('Pragma: public');
            header('Content-Length: ' . filesize($zip_file_path));
            header('Set-Cookie:fileLoading=true');
            header("Pragma: no-cache");
            // readfile($zip_file_path);
            readfile($zip_file_path);
            unlink($zip_file_path);
            exit;
        }
    }

    public function get_plugin_file($plugin_name) {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        foreach ($plugins as $plugin_file => $plugin_info) {
            if ($plugin_info['Name'] == $plugin_name) {
                return $plugin_file;
            }
        }
        return null;
    }

    public function themeforest_page_cb() {

        $this->page_wraper(__('Themeforest <a href="https://goo.gl/Oh9cK5" target="_blank">License Code</a>', 'mxp-dev-tools'), function () {
            echo __('<form name="themeforest" method="get"><input type="hidden" name="page" value="mxp-themeforest-list"><input type="text" name="code" value="" size="40"/><input type="submit" value="Submit" class="button action"/></form>', 'mxp-dev-tools');
        });

        echo '<div class="wrap mxp-themeforest-results">';

        if (isset($_GET['code']) && !empty($_GET['code'])) {
            $auth_code = sanitize_text_field($_GET['code']);
            $response  = '';
            $mxp_flag  = false;
            if (strpos($auth_code, 'MXP_') === 0) {
                $mxp_flag = true;
                $response = wp_remote_get('https://api.undo.im/wp-json/mxp_knockers/v1/app/list-purchases', array(
                    'headers' => array('Authorization' => 'Bearer ' . $auth_code),
                ));
            } else {
                $response = wp_remote_get($this->themeforest_api_base_url . '/market/buyer/list-purchases', array(
                    'headers' => array('Authorization' => 'Bearer ' . $auth_code),
                ));
            }
            if (is_array($response) && !is_wp_error($response) && $response['response']['code'] == 200) {
                $resp = json_decode($response['body'], true);
                if ($resp && !isset($resp['error']) && $resp['count'] != '0') {
                    $datas   = $resp['results'];
                    $themes  = [];
                    $plugins = [];
                    $others  = [];
                    for ($i = 0; $i < count($datas); ++$i) {
                        $dlinks = array();
                        if (!$mxp_flag) {
                            $dobj = wp_remote_get($this->themeforest_api_base_url . '/market/buyer/download?item_id=' . $datas[$i]['item']['id'], array(
                                'headers' => array('Authorization' => 'Bearer ' . $auth_code),
                            ));
                            if (is_array($dobj) && !is_wp_error($dobj) && $dobj['response']['code'] == 200) {
                                $dlinks = json_decode($dobj['body'], true);
                                if (!$dlinks) {
                                    echo __('<br/>An error occurred. Send the following error details to im@mxp.tw:<br/><br/><pre>', 'mxp-dev-tools') . esc_html(print_r($dobj, true)) . '</pre>';
                                    wp_die();
                                }
                            } else {
                                echo __('<br/>An error occurred. Send the following error details to im@mxp.tw:<br/><br/><pre>', 'mxp-dev-tools') . esc_html(print_r($dobj, true)) . '</pre>';
                                wp_die();
                            }
                        } else {
                            $dlinks['wordpress_plugin'] = $datas[$i]['item']['wordpress_plugin_metadata']['dlink'];
                        }
                        if (isset($datas[$i]['item']['wordpress_theme_metadata'])) {
                            $tid                                                    = $datas[$i]['item']['id'];
                            $datas[$i]['item']['wordpress_theme_metadata']['id']    = esc_attr($tid);
                            $datas[$i]['item']['wordpress_theme_metadata']['dlink'] = esc_url($dlinks['wordpress_theme']);
                            $datas[$i]['item']['wordpress_theme_metadata']['code']  = $datas[$i]['code'];
                            $themes[]                                               = $datas[$i]['item']['wordpress_theme_metadata'];
                        } else if (isset($datas[$i]['item']['wordpress_plugin_metadata'])) {
                            $tid                                                     = $datas[$i]['item']['id'];
                            $datas[$i]['item']['wordpress_plugin_metadata']['id']    = esc_attr($tid);
                            $datas[$i]['item']['wordpress_plugin_metadata']['dlink'] = esc_url($dlinks['wordpress_plugin']);
                            $datas[$i]['item']['wordpress_plugin_metadata']['code']  = $datas[$i]['code'];
                            $plugins[]                                               = $datas[$i]['item']['wordpress_plugin_metadata'];

                        } else {
                            $datas[$i]['item']['dlink'] = esc_url($dlinks['download_url']);
                            $datas[$i]['item']['code']  = $datas[$i]['code'];
                            $others[]                   = $datas[$i]['item'];
                        }
                    } //end for-loop
                    echo __('<h1>Themes</h1><br/><table style="text-align:center;"><tr><th>Actions</th><th>Name</th><th>Version</th><th>Purchase Code</th></tr>', 'mxp-dev-tools');
                    for ($i = 0; $i < count($themes); ++$i) {
                        echo "<tr><td><button class='install_theme button' data-dlink='{$themes[$i]['dlink']}' data-id='{$themes[$i]['id']}'>" . esc_html__('Download & Install', 'mxp-dev-tools') . "</button><button style='display:none;' class='activate_theme button' data-id='{$themes[$i]['id']}'>" . esc_html__('Open Themes to Activate', 'mxp-dev-tools') . "</button></td><td>" . esc_html($themes[$i]['theme_name']) . "</td><td>" . esc_html($themes[$i]['version']) . "</td><td>" . esc_html($themes[$i]['code']) . "</td>";
                    }
                    echo '</table>';
                    echo __('<h1>Plugins</h1><br/><table style="text-align:center;"><tr><th>Actions</th><th>Name</th><th>Version</th><th>Purchase Code</th></tr>', 'mxp-dev-tools');
                    for ($i = 0; $i < count($plugins); ++$i) {
                        $pname = esc_attr($plugins[$i]['plugin_name']);
                        echo "<tr><td><button class='install_plugin button' data-name='{$pname}' data-dlink='{$plugins[$i]['dlink']}' data-id='{$plugins[$i]['id']}'>" . esc_html__('Download & Install', 'mxp-dev-tools') . "</button><button style='display:none;' class='activate_plugin button' data-name='{$pname}' data-dlink='{$plugins[$i]['dlink']}' data-id='{$plugins[$i]['id']}'>" . esc_html__('Activate', 'mxp-dev-tools') . "</button></td><td>" . esc_html($plugins[$i]['plugin_name']) . "</td><td>" . esc_html($plugins[$i]['version']) . "</td><td>" . esc_html($plugins[$i]['code']) . "</td>";
                    }
                    echo '</table>';
                    echo __('<h1>Other (Uncategorized)</h1><br/><table style="text-align:center;"><tr><th>Actions</th><th>Name</th><th>Version</th><th>Purchase Code</th></tr>', 'mxp-dev-tools');
                    for ($i = 0; $i < count($others); ++$i) {
                        $oname = esc_html($others[$i]['name']);
                        echo "<tr><td><button class='install_other button' data-dlink='{$others[$i]['dlink']}' data-id='{$others[$i]['id']}'>" . esc_html__('Download for Manual Installation', 'mxp-dev-tools') . "</button></td><td>{$oname}</td><td>NONE</td><td>" . $others[$i]['code'] . "</td>";
                    }
                    echo '</table>';
                    wp_localize_script($this->plugin_slug . '-themeforest-list', 'Mxp_AJAX', array(
                        'ajaxurl'   => admin_url('admin-ajax.php'),
                        'themesurl' => admin_url('themes.php'),
                        'nonce'     => wp_create_nonce('mxp-ajax-nonce-for-themeforest-list'),
                    ));
                    wp_enqueue_script($this->plugin_slug . '-themeforest-list');
                } else {
                    echo __('<br/>If you have purchased items, send the following error details to im@mxp.tw:<br/><br/><pre>', 'mxp-dev-tools') . esc_html(print_r($response, true)) . '</pre>';
                    wp_die();
                }
            } else {
                echo __('<br/>If the license code is valid and you have purchased items, send the following error details to im@mxp.tw:<br/><br/><pre>', 'mxp-dev-tools') . esc_html(print_r($response, true)) . '</pre>';
                wp_die();
            }
        } else {
            echo __('<p>Please enter a license key!</p>', 'mxp-dev-tools');
        }
        echo '</div>';
    }
}