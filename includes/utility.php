<?php
namespace MxpDevTools;

if (!defined('WPINC')) {
    die;
}

trait Utility {
    public function get_wp_all_contants() {
        // $wp_constants 變數資料量太大，放另一個檔案存
        include dirname(__FILE__) . '/wp_constants.php';
        $output  = array();
        $pre_set = array();
        foreach ($wp_constants as $category) {
            $category_name = $category['title'];
            foreach ($category['constants'] as $constant) {
                if ((defined($constant['name'])) && (!empty(constant($constant['name'])))) {
                    $constant_name                 = $constant['name'];
                    $pre_set[]                     = $constant_name;
                    $constant_default_value        = $constant['value'];
                    $constant_current_value        = constant($constant_name);
                    $constant_current_output_value = '';
                    $constant_description          = $constant['description'];
                    switch (gettype($constant_current_value)) {
                    case 'array':
                    case 'object':
                        $constant_current_output_value = '<pre>' . var_export($constant_current_value, true) . '</pre>';
                        break;
                    case 'boolean':
                        $constant_current_output_value = true === $constant_current_value ? 'true' : 'false';
                        break;
                    case 'NULL':
                        $constant_current_output_value = 'NULL';
                        break;
                    default:
                        $constant_current_output_value = $constant_current_value . '';
                        break;
                    }

                    if ($constant_default_value != $constant_current_value) {
                        $output[] = array(__('Category', 'mxp-dev-tools') => $category_name, __('Constant Name', 'mxp-dev-tools') => $constant_name, __('Description', 'mxp-dev-tools') => $constant_description, __('Default Value', 'mxp-dev-tools') => $constant_default_value, __('Current Value', 'mxp-dev-tools') => '<font color="red">' . $constant_current_output_value . '</font>');
                    } else {
                        $output[] = array(__('Category', 'mxp-dev-tools') => $category_name, __('Constant Name', 'mxp-dev-tools') => $constant_name, __('Description', 'mxp-dev-tools') => $constant_description, __('Default Value', 'mxp-dev-tools') => $constant_default_value, __('Current Value', 'mxp-dev-tools') => $constant_current_output_value);
                    }

                }

            }

        }
        $all_constants  = get_defined_constants(true);
        $user_constants = $all_constants['user'];
        foreach ($user_constants as $constant_name => $value) {
            if (!in_array($constant_name, $pre_set, true)) {
                $category_name                 = __('Theme/Plugin', 'mxp-dev-tools');
                $constant_current_value        = constant($constant_name);
                $constant_current_output_value = '';
                $constant_description          = __('Custom Constant', 'mxp-dev-tools');
                $constant_default_value        = '';
                switch (gettype($constant_current_value)) {
                case 'array':
                case 'object':
                    $constant_current_output_value = '<pre>' . var_export($constant_current_value, true) . '</pre>';
                    break;
                case 'boolean':
                    $constant_current_output_value = true === $constant_current_value ? 'true' : 'false';
                    break;
                case 'NULL':
                    $constant_current_output_value = 'NULL';
                    break;
                default:
                    $constant_current_output_value = $constant_current_value . '';
                    break;
                }
                $output[] = array(__('Category', 'mxp-dev-tools') => $category_name, __('Constant Name', 'mxp-dev-tools') => $constant_name, __('Description', 'mxp-dev-tools') => $constant_description, __('Default Value', 'mxp-dev-tools') => $constant_default_value, __('Current Value', 'mxp-dev-tools') => $constant_current_output_value);
            }
        }
        return $output;
    }

    public function get_filename_dir_path($file_name) {
        if (empty($file_name) || !function_exists('get_included_files')) {
            return array();
        }
        $includedFiles = get_included_files();
        // 在被引入的檔案清單中尋找目標檔案
        $file_paths = array();
        foreach ($includedFiles as $file) {
            if (strtolower(basename($file)) === strtolower($file_name)) {
                $file_paths[] = $file;
            }
        }
        return $file_paths;
    }

    // 參考： https://gist.github.com/krisanalfa/8315091
    public function phpinfo_print_r($my_array) {
        if (is_array($my_array)) {
            echo "<table border=1 cellspacing=0 cellpadding=3 width=100%>";
            echo __('<tr><td colspan=2 style="background-color:#333333;"><strong><font color=white>Settings</font></strong></td></tr>', 'mxp-dev-tools');
            foreach ($my_array as $k => $v) {
                echo '<tr><td valign="top" style="width:40px;background-color:#F0F0F0;">';
                echo '<strong>' . $k . "</strong></td><td>";
                $this->phpinfo_print_r($v);
                echo "</td></tr>";
            }
            echo "</table>";
            return;
        }
        echo $my_array;
    }

    public function get_recently_mod_files($day_from = '', $day_to = '') {
        $recently_mod_files = array(
            'scan_errors'        => array(),
            'dot_files'           => array(),
            'core_files'          => array(),
            'uploads_files'       => array(),
            'uncategorized_files' => array(),
            'theme_files'         => array(),
            'plugin_files'        => array(),
        );
        $day_from = strtotime($day_from);
        $day_to   = strtotime($day_to);
        if ($day_from == '' || $day_to == '' || $day_from == false || $day_to == false) {
            return $recently_mod_files;
        }
        // 如果前後時間選錯，直接排序過
        if ($day_to < $day_from) {
            $tmp      = $day_to;
            $day_to   = $day_from;
            $day_from = $tmp;
        }
        // 如果選到同一天，就抓前一天到當天
        if ($day_to == $day_from) {
            $day_from -= DAY_IN_SECONDS;
        }
        // 結束日抓完整的一日來看
        $day_to += DAY_IN_SECONDS;
        $theme_root      = str_replace('/', DIRECTORY_SEPARATOR, get_theme_root());
        $plugin_root     = str_replace('/', DIRECTORY_SEPARATOR, WP_PLUGIN_DIR);
        $uploads_root    = str_replace('/', DIRECTORY_SEPARATOR, wp_get_upload_dir()['basedir']);
        $abspath         = str_replace('/', DIRECTORY_SEPARATOR, ABSPATH);
        $wp_content_dir  = str_replace('/', DIRECTORY_SEPARATOR, WP_CONTENT_DIR);
        $scan_errors     = array();
        foreach ($this->walk_recently_mod_files($abspath, $scan_errors) as $file) {
            $entry = $file->getPathname();
            try {
                $mtime = $file->getMTime();
            } catch (\Throwable $exception) {
                $this->add_recently_mod_scan_error($scan_errors, $entry, $exception->getMessage(), $abspath);
                continue;
            }
            $path_parts = pathinfo($entry);
            //先記錄所有隱藏檔案
            if (strpos($path_parts['basename'], '.') === 0) {
                if ('.DS_Store' === $path_parts['basename']) {
                    @unlink($entry);
                    continue;
                }
                $recently_mod_files['dot_files'][] = array('full_path' => $entry, 'relative_path' => str_replace(ABSPATH, '', $entry), 'name' => $path_parts['basename'], 'mod_time' => $mtime);
                continue;
            }
            // 判斷是否是核心檔案， WP_CONTENT_DIR 之外的都算
            if (strpos($entry, $wp_content_dir) === 0) {
                // 一天內修改的檔案
                if ($mtime >= $day_from && $mtime <= $day_to) {
                    // 非系統檔案
                    if (strpos($entry, $theme_root) === 0) {
                        // 主題檔案
                        $recently_mod_files['theme_files'][] = array('full_path' => $entry, 'relative_path' => str_replace($theme_root . DIRECTORY_SEPARATOR, '', $entry), 'name' => $path_parts['basename'], 'mod_time' => $mtime);
                        continue;
                    }
                    if (strpos($entry, $plugin_root) === 0) {
                        // 外掛檔案
                        $recently_mod_files['plugin_files'][] = array('full_path' => $entry, 'relative_path' => str_replace($plugin_root . DIRECTORY_SEPARATOR, '', $entry), 'name' => $path_parts['basename'], 'mod_time' => $mtime);
                        continue;
                    }
                    if (strpos($entry, $uploads_root) === 0) {
                        // 上傳檔案
                        $recently_mod_files['uploads_files'][] = array('full_path' => $entry, 'relative_path' => str_replace($uploads_root . DIRECTORY_SEPARATOR, '', $entry), 'name' => $path_parts['basename'], 'mod_time' => $mtime);
                        continue;
                    }
                    // 其他未分類檔案
                    $recently_mod_files['uncategorized_files'][] = array('full_path' => $entry, 'relative_path' => str_replace($wp_content_dir . DIRECTORY_SEPARATOR, '', $entry), 'name' => $path_parts['basename'], 'mod_time' => $mtime);
                }
            } else {
                // 算系統檔案（預設紀錄一天內修改的檔案）
                if ($mtime >= $day_from && $mtime <= $day_to) {
                    $recently_mod_files['core_files'][] = array('full_path' => $entry, 'relative_path' => str_replace($abspath, '', $entry), 'name' => $path_parts['basename'], 'mod_time' => $mtime);
                    continue;
                }
            }
        }
        $recently_mod_files['scan_errors'] = array_values($scan_errors);
        return $recently_mod_files;
    }

    private function walk_recently_mod_files($root, &$scan_errors) {
        $directories = array($root);
        while (!empty($directories)) {
            $directory = array_pop($directories);
            if (!is_dir($directory)) {
                $this->add_recently_mod_scan_error($scan_errors, $directory, __('The path does not exist or is not a directory.', 'mxp-dev-tools'), $root);
                continue;
            }
            if (!is_readable($directory)) {
                $this->add_recently_mod_scan_error($scan_errors, $directory, __('The PHP user does not have permission to read this directory.', 'mxp-dev-tools'), $root);
                continue;
            }
            try {
                $iterator = new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS);
                foreach ($iterator as $file) {
                    $entry = $file->getPathname();
                    try {
                        if ($file->isDir()) {
                            if (!$file->isLink()) {
                                if (is_readable($entry)) {
                                    $directories[] = $entry;
                                } else {
                                    $this->add_recently_mod_scan_error($scan_errors, $entry, __('The PHP user does not have permission to read this directory.', 'mxp-dev-tools'), $root);
                                }
                            }
                            continue;
                        }
                        if (!is_readable($entry)) {
                            $this->add_recently_mod_scan_error($scan_errors, $entry, __('The PHP user does not have permission to read this file.', 'mxp-dev-tools'), $root);
                            continue;
                        }
                        yield $file;
                    } catch (\Throwable $exception) {
                        $this->add_recently_mod_scan_error($scan_errors, $entry, $exception->getMessage(), $root);
                    }
                }
            } catch (\Throwable $exception) {
                $this->add_recently_mod_scan_error($scan_errors, $directory, $exception->getMessage(), $root);
            }
        }
    }

    private function add_recently_mod_scan_error(&$scan_errors, $path, $reason, $root) {
        $path = str_replace('/', DIRECTORY_SEPARATOR, (string) $path);
        if ($path === '') {
            return;
        }
        $relative_path = strpos($path, $root) === 0 ? ltrim(substr($path, strlen($root)), DIRECTORY_SEPARATOR) : $path;
        $scan_errors[$path] = array(
            'full_path' => $path,
            'relative_path' => $relative_path === '' ? '.' : $relative_path,
            'name' => basename($path),
            'reason' => is_string($reason) && $reason !== '' ? $reason : __('Unable to read this path.', 'mxp-dev-tools'),
        );
    }

    public function page_wraper($title, $cb) {
        MDTAdminView::page($title, $cb, array(
            'id' => 'mxp',
            'title_html' => true,
        ));
    }

    public function build_table($array) {
        return MDTAdminView::table($array);
    }

        /**
     * 送出 JSON 回應後斷開 HTTP 連線，繼續背景執行
     * 支援：PHP-FPM (nginx/apache)、Apache mod_php、LiteSpeed、IIS FastCGI
     *
     * @param array $response_data 要回傳給前端的 JSON 資料
     */
    public function disconnect_and_continue($response_data) {
        ignore_user_abort(true);
        $body = json_encode($response_data);

        // 1. 清空所有既存的 output buffer（避免干擾 Content-Length）
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // 2. 送出 headers 告知客戶端回應已完整
        header("HTTP/1.1 200 OK");
        header("Connection: close");
        header("Content-Type: application/json");
        header("Content-Length: " . strlen($body));

        // 3. 用 ob 包裹輸出確保 SAPI 層能正確計算並 flush
        ob_start();
        echo $body;
        ob_end_flush();
        // 確保 PHP 內部 buffer 也送出
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();

        // 4. 通知 SAPI 層結束回應（PHP 繼續背景執行）
        //    - PHP-FPM (nginx / apache proxy): fastcgi_finish_request
        //    - LiteSpeed: litespeed_finish_request
        //    - Apache mod_php / IIS: 無對應函式，靠 Connection:close + Content-Length 讓瀏覽器斷開
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }

        // 5. 釋放 session lock（避免同使用者的後續請求被阻塞）
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /**
     * 將檔案移動到可下載目錄，回傳下載連結和大小
     *
     * @param string $source_path 來源檔案完整路徑
     * @param string $file_name   下載檔名（不含 salt）
     * @return array|false  成功回傳 ['download_link'=>..., 'filesize'=>...]，失敗回傳 false
     */
    public function create_download_symlink($source_path, $file_name) {
        if (!file_exists($source_path)) {
            return false;
        }
        $salt = wp_generate_password(12, false);
        $new_file_name = $salt . '-' . $file_name;
        $mxpdev_folder = str_replace('/', DIRECTORY_SEPARATOR, '/uploads/MXPDEV/');
        $wp_content_dir = str_replace('/', DIRECTORY_SEPARATOR, WP_CONTENT_DIR);
        $download_dir = $wp_content_dir . $mxpdev_folder . $new_file_name;
        if (!file_exists($wp_content_dir . $mxpdev_folder) && !is_dir($wp_content_dir . $mxpdev_folder)) {
            mkdir($wp_content_dir . $mxpdev_folder, 0755, true);
        }
        $index_file = $wp_content_dir . $mxpdev_folder . 'index.html';
        if (!file_exists($index_file)) {
            touch($index_file);
        }
        if (is_link($download_dir)) {
            unlink($download_dir);
        }
        $filesize = round(filesize($source_path) / 1024 / 1024, 1);
        // rename 可能因跨分區失敗，fallback 到 copy+unlink
        if (@rename($source_path, $download_dir)) {
            // OK
        } else if (copy($source_path, $download_dir)) {
            unlink($source_path);
        } else {
            return false;
        }
        $upload_dir = wp_upload_dir();
        return array(
            'download_link' => $upload_dir['baseurl'] . '/MXPDEV/' . $new_file_name,
            'filesize' => $filesize,
        );
    }

    /**
     * 取得外掛暫存目錄路徑（自動建立）
     */
    public function get_mxpdev_tmp_dir() {
        $tmp_dir = rtrim(get_temp_dir(), DIRECTORY_SEPARATOR);
        if ((defined('MDT_TMP_DIR') && MDT_TMP_DIR != 'TMP') || !is_writable($tmp_dir)) {
            $tmp_dir = ABSPATH . DIRECTORY_SEPARATOR . "wp-content" . DIRECTORY_SEPARATOR . "uploads" . DIRECTORY_SEPARATOR . "MXPDEV";
            if (!file_exists($tmp_dir) && !is_dir($tmp_dir)) {
                mkdir($tmp_dir, 0755, true);
            }
        }
        return $tmp_dir;
    }

}