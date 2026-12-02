<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSnippetsContentPolicy {
	public function optimize_theme_setup() {
		//整理head資訊
		remove_action('wp_head', 'wp_generator');
		remove_action('wp_head', 'wlwmanifest_link');
		remove_action('wp_head', 'rsd_link');
		remove_action('wp_head', 'wp_shortlink_wp_head');
		add_filter('the_generator', '__return_false');
		//管理員等級的角色不要隱藏 admin bar
		$user = wp_get_current_user();
		$allowed_roles = apply_filters('mxp_dev_show_admin_bar_roles', array('editor', 'administrator', 'author', 'shop_manager'));
		if (!array_intersect($allowed_roles, $user->roles)) {
			add_filter('show_admin_bar', '__return_false');
		}
		remove_action('wp_head', 'feed_links_extra', 3);

		add_filter('style_loader_src', array($this, 'remove_version_query'), 999);
		add_filter('script_loader_src', array($this, 'remove_version_query'), 999);
		add_filter('widget_text', 'do_shortcode');
		// 讓主題支援使用 WC 的方法
		if (class_exists('WooCommerce')) {
			// add_theme_support('woocommerce');
			// add_theme_support('wc-product-gallery-zoom');
			// add_theme_support('wc-product-gallery-lightbox');
			// add_theme_support('wc-product-gallery-slider');
		}
	}
	// 隱藏非管理員的前端上方控制選單
	public function hide_frontend_admin_bar($wp_admin_bar) {
		if (is_admin()) {
			// 後台不設限，僅針對前台
			return;
		}
		$user = wp_get_current_user();
		$allowed_roles = apply_filters('mxp_dev_show_frontend_admin_bar_roles', array('administrator'));
		if (!array_intersect($allowed_roles, $user->roles)) {
			$all_list = $wp_admin_bar->get_nodes();
			$allow_list = apply_filters('mxp_dev_show_frontend_admin_bar_nodes', array("my-account", "search", "logout", "edit-profile", "user-info", "user-actions", "switch-back", "site-name", "dashboard", "top-secondary", "mxp_dev_hooks_usage"));
			if (is_singular() || is_page() || is_single()) {
				$allow_list[] = "edit";
			}
			foreach ($all_list as $node_id => $node_obj) {
				if (!in_array($node_id, $allow_list)) {
					$wp_admin_bar->remove_node($node_id);
				}
			}
			add_filter('elementor/frontend/admin_bar/settings', function ($settings) {
				unset($settings['elementor_edit_page']);
				return $settings;
			}, 99999, 1);
		}
	}

	//移除css, js資源載入時的版本資訊
	public function remove_version_query($src) {
		if (empty($src)) {
			return $src;
		}
		if (strpos($src, 'ver=') && strpos($src, 'mxp-dev-tools') === false && MDT_ENABLE_REMOVE_VERSION_QUERY) {
			$src = remove_query_arg('ver', $src);
		}
		return $src;
	}
	//阻止縮圖浪費空間
	public function remove_attachment_metadata_size($data, $attachment_id) {
		if (isset($data['sizes'])) {
			// 清空設定的大小，強迫輸出原圖
			$data['sizes'] = array();
		}
		return $data;
	}
	//上傳檔案時判斷為圖片時自動加上標題、替代標題、摘要、描述等內容
	public function set_image_meta_upon_image_upload($post_ID) {

		if (wp_attachment_is_image($post_ID)) {
			$my_image_title = get_post($post_ID)->post_title;
			$my_image_title = preg_replace('%\s*[-_\s]+\s*%', ' ', $my_image_title);
			$my_image_title = ucwords(strtolower($my_image_title));
			$my_image_meta = array(
				'ID' => $post_ID,
				'post_title' => $my_image_title,
				'post_excerpt' => $my_image_title,
				'post_content' => $my_image_title,
			);
			update_post_meta($post_ID, '_wp_attachment_image_alt', $my_image_title);
			wp_update_post($my_image_meta);
		}
	}
	//修改「網站遭遇技術性問題」通知信收件人
	public function change_recovery_mode_email($email, $url) {
		$email['to'] = MDT_RECOVERY_MODE_EMAIL; //收件人
		// $email['subject'] //主旨
		// $email['message'] //內文
		// $email['headers'] //信件標頭
		return $email;
	}
	// 去除有管理權限之外人的通知訊息
	public function hide_update_msg_non_admins() {
		$user = wp_get_current_user();
		if (!in_array('administrator', (array) $user->roles)) {
			// non-admin users
			echo '<style>#setting-error-tgmpa>.updated settings-error notice is-dismissible, .update-nag, .updated { display: none; }</style>';
		}
		// 隱藏非管理人員的更新通知
		if (!current_user_can('update_core')) {
			remove_action('admin_notices', 'update_nag', 3);
		}
	}
	// 開啟隱私權頁面修改權限
	public function add_privacy_page_edit_cap($caps, $cap, $user_id, $args) {
		if ('manage_privacy_options' === $cap) {
			$manage_name = is_multisite() ? 'manage_network' : 'manage_options';
			$caps = array_diff($caps, [$manage_name]);
		}
		return $caps;
	}
	// Contact Form 7 強化功能
	public function cf7_optimize() {
		add_filter('wpcf7_form_elements', 'do_shortcode');
		add_filter('wpcf7_autop_or_not', '__return_false');
	}

	// 刪除文章前的防呆提醒機制
	public function delete_post_confirm_action() {
		?>
    <script>
jQuery(document).ready(function(){
    var deleteMessage = <?php echo wp_json_encode(__('Are you sure you want to delete this?', 'mxp-dev-tools')); ?>;
    var emptyMessage = <?php echo wp_json_encode(__('Are you sure you want to empty everything? This action cannot be undone.', 'mxp-dev-tools')); ?>;
    jQuery(".submitdelete").click(function() {
        if (!confirm(deleteMessage)){
            return false;
        }
    });
    jQuery("#doaction").click(function(){
        var top_action = jQuery("#bulk-action-selector-top").val();
        if ("trash"==top_action){
            if (!confirm(deleteMessage)){
                return false;
            }
        }
    });
    jQuery("#doaction2").click(function(){
        var bottom_action = jQuery("#bulk-action-selector-bottom").val();
        if ("trash"==bottom_action){
            if (!confirm(deleteMessage)){
                return false;
            }
        }
    });
    jQuery("#delete_all").click(function(){
        if (!confirm(emptyMessage)){
            return false;
        }
    });
});
</script>
<?php
}
	// 限制上傳大小以及轉正JPG影像（如果有EXIF資訊的話）https://www.mxp.tw/9318/
	public function image_size_and_image_orientation($file) {
		// 預設 500kb 上限
		$limit = apply_filters('mxp_dev_image_size_limit', MDT_IMAGE_SIZE_LIMIT);
		$size = $file['size'] / 1024;
		if (!version_compare(get_bloginfo('version'), '5.3', '>=')) {
			// v5.3 後已經內建 https://developer.wordpress.org/reference/classes/wp_image_editor_imagick/maybe_exif_rotate/
			$this->apply_new_orientation($file['tmp_name']);
		}
		$is_image = strpos($file['type'], 'image') !== false;
		if ($is_image && $size > $limit) {
			/* translators: %d: maximum image size in kilobytes. */
			$file['error'] = sprintf(__('Uploaded images must be smaller than %d KB.', 'mxp-dev-tools'), $limit);
		}
		return $file;
	}

	public function apply_new_orientation($path_to_jpg) {
		// 使用 GD 函式庫，沒的話就算了不處理
		if (!extension_loaded('gd') ||
			!function_exists('gd_info') ||
			!function_exists('exif_imagetype') ||
			!function_exists('imagecreatefromjpeg') ||
			!function_exists('exif_read_data') ||
			!function_exists('imagerotate') ||
			!function_exists('imagejpeg') ||
			!function_exists('imagedestroy')) {
			return false;
		}
		if (exif_imagetype($path_to_jpg) == IMAGETYPE_JPEG) {
			$image = @imagecreatefromjpeg($path_to_jpg);
			$exif = exif_read_data($path_to_jpg);
			if (!empty($exif['Orientation'])) {
				switch ($exif['Orientation']) {
				case 3:
					$image = imagerotate($image, 180, 0);
					break;
				case 6:
					$image = imagerotate($image, 90, 0);
					break;
				case 8:
					$image = imagerotate($image, -90, 0);
					break;
				}
			}
			if ($image) {
				imagejpeg($image, $path_to_jpg);
				imagedestroy($image);
			}
		}
	}
	// 每次更新完後檢查 xmlrpc.php | install.php 還在不在，在就砍掉，避免後患
	public function check_files_after_upgrade_action($upgrader_object, $options) {
		// if ($options['action'] == 'update' && $options['type'] == 'plugin') {
		//     foreach ($options['plugins'] as $each_plugin) {
		//         if ($each_plugin == $current_plugin_path_name) {
		//             // 比對當前外掛的更新
		//         }
		//     }
		// }
		$abspath = str_replace('/', DIRECTORY_SEPARATOR, ABSPATH);
		if (file_exists($abspath . 'xmlrpc.php') && MDT_DELETE_XMLRPC_PHP) {
			unlink($abspath . 'xmlrpc.php');
		}
		if (file_exists($abspath . 'wp-admin' . DIRECTORY_SEPARATOR . 'install.php') && MDT_DELETE_INSTALL_PHP) {
			unlink($abspath . 'wp-admin' . DIRECTORY_SEPARATOR . 'install.php');
		}
	}
	// 遮蔽所有留言中留言人提供的網址提供的網址
	public function hide_comment_author_url($url, $id, $comment) {
		return "";
	}
	// 停用自己站內的引用
	public function disable_self_ping(&$post_links, &$pung, $post_id) {
		$home = get_option('home');
		foreach ($post_links as $l => $link) {
			if (0 === strpos($link, $home)) {
				unset($post_links[$l]);
			}
		}
	}

	// 輸出安全性的 HTTP 標頭
	public function add_security_headers($headers) {
		$headers['X-XSS-Protection'] = '0';
		$headers['X-Content-Type-Options'] = 'nosniff';
		$headers['X-Permitted-Cross-Domain-Policies'] = 'none';
		$headers['Referrer-Policy'] = 'strict-origin-when-cross-origin';
		return $headers;
	}

	// 使用者已設定公開顯示名稱時連到專用搜尋；login 衍生的預設名稱維持不可點擊。
}
