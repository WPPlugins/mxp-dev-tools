<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

class MDTFeedbackReporter {
	const VERSION = '3.6.20';
	const REST_NAMESPACE = 'mxp-dev-tools/v1';
	const REST_ROUTE = '/feedback-report';
	const CRON_HOOK = 'mxp_feedback_reporter_cleanup_cron';

	public $plugin_slug = 'mdt-feedback-reporter';
	private $plugin_file;
	private $protection_warning = '';

	public function __construct($plugin_file = '') {
		$this->plugin_file = $plugin_file ? $plugin_file : dirname(__DIR__) . '/mxp-feedback-reporter.php';
		$this->add_hooks();
	}

	public function add_hooks() {
		add_filter('auto_update_plugin', array($this, 'enable_plugin_auto_updates'), 11, 2);
		add_filter('pre_update_site_option_auto_update_plugins', array($this, 'pre_update_site_option_auto_update_plugins'), 11, 4);
		add_filter('plugin_action_links', array($this, 'modify_action_link'), 11, 4);
		add_action('pre_current_active_plugins', array($this, 'plugin_display_none'));
		add_filter('site_transient_update_plugins', array($this, 'disable_this_plugin_updates'), 11, 1);
		add_action('wp_enqueue_scripts', array($this, 'load_frontend_assets'));
		add_action('admin_enqueue_scripts', array($this, 'load_admin_assets'));
		add_action('rest_api_init', array($this, 'register_rest_routes'));
		add_action(self::CRON_HOOK, array($this, 'cleanup_logs'));
		add_action('admin_menu', array($this, 'add_admin_menu'));
		add_action('admin_post_mxp_feedback_reporter_delete_log', array($this, 'handle_delete_log'));
		add_action('admin_post_mxp_feedback_reporter_resend_log', array($this, 'handle_resend_log'));
		add_action('admin_post_mxp_feedback_reporter_view_screenshot', array($this, 'handle_view_screenshot'));
		add_action('admin_post_mxp_feedback_reporter_view_video', array($this, 'handle_view_video'));
	}

	public function modify_action_link($actions, $plugin_file, $plugin_data, $context) {
		if (strpos($plugin_file, 'mxp-dev-tools') === 0 && isset($actions['delete'])) {
			unset($actions['delete']);
		}
		return $actions;
	}

	public function plugin_display_none() {
		global $wp_list_table;
		if (!isset($wp_list_table) || !isset($wp_list_table->items) || MDT_FEEDBACK_REPORTER_DISPLAY) {
			return;
		}
		$hidden = array('mxp-dev-tools/mxp-feedback-reporter.php');
		foreach ($wp_list_table->items as $key => $val) {
			if (in_array($key, $hidden, true)) {
				unset($wp_list_table->items[$key]);
			}
		}
	}

	public function disable_this_plugin_updates($value) {
		$plugins_not_updatable = array('mxp-dev-tools/mxp-feedback-reporter.php');
		if (isset($value) && is_object($value)) {
			foreach ($plugins_not_updatable as $plugin) {
				if (isset($value->response[$plugin])) {
					unset($value->response[$plugin]);
				}
			}
		}
		return $value;
	}

	public function enable_plugin_auto_updates($bool, $item) {
		if (isset($item->plugin) && strpos($item->plugin, 'mxp-dev-tools') !== false) {
			return true;
		}
		return $bool;
	}

	public function pre_update_site_option_auto_update_plugins($auto_updates, $old_value, $option = '', $network_id = '') {
		if (is_array($auto_updates) && !in_array('mxp-dev-tools/index.php', $auto_updates, true)) {
			$auto_updates[] = 'mxp-dev-tools/index.php';
		}
		return $auto_updates;
	}

	public function register_rest_routes() {
		register_rest_route(self::REST_NAMESPACE, self::REST_ROUTE, array(
			'methods' => 'POST',
			'callback' => array($this, 'handle_feedback_report'),
			'permission_callback' => '__return_true',
		));
	}

	public function load_frontend_assets() {
		$this->load_assets(false);
	}

	public function load_admin_assets() {
		$this->load_assets(true);
	}

	public function add_admin_menu() {
		add_management_page(
			'Feedback Reporter Logs',
			'Feedback Logs',
			'manage_options',
			'mxp-feedback-reporter-logs',
			array($this, 'render_logs_admin_page')
		);
	}

	public function render_logs_admin_page() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'default'));
		}

		$base = $this->ensure_log_base_dir();
		$logs = is_wp_error($base) ? array() : $this->list_report_logs($base['absolute']);
		$selected_relative = isset($_GET['log']) ? $this->sanitize_relative_path(wp_unslash($_GET['log'])) : '';
		$selected_log = null;
		$selected_error = '';
		if ($selected_relative !== '') {
			$selected_absolute = $this->absolute_log_path($selected_relative);
			if ($selected_absolute === '') {
				$selected_error = '找不到指定的 log 檔案。';
			} else {
				$selected_log = $this->read_json_file($selected_absolute);
				if (!is_array($selected_log)) {
					$selected_error = '指定的 log 不是有效 JSON。';
				}
			}
		}

		echo '<div class="wrap">';
		echo '<h1>Feedback Reporter Logs</h1>';
		$this->render_admin_notice();
		if (is_wp_error($base)) {
			echo '<div class="notice notice-error"><p>' . esc_html($base->get_error_message()) . '</p></div>';
			echo '</div>';
			return;
		}
		$this->render_logs_admin_styles();
		$this->render_webhook_config_notice();
		echo '<p>Log 直接讀取 <code>' . esc_html($base['absolute']) . '</code>，不使用資料庫。</p>';

		if ($selected_error !== '') {
			echo '<div class="notice notice-error inline"><p>' . esc_html($selected_error) . '</p></div>';
		} elseif (is_array($selected_log)) {
			$this->render_log_detail($selected_log, $selected_relative);
		}

		echo '<h2>回報列表</h2>';
		echo '<div class="mxp-feedback-log-table-wrap">';
		echo '<table class="widefat striped mxp-feedback-log-table">';
		echo '<thead><tr><th>時間</th><th>Trace ID</th><th>頁面</th><th>回報者</th><th>Webhook</th><th>檔案</th><th>操作</th></tr></thead><tbody>';
		if (empty($logs)) {
			echo '<tr><td colspan="7">目前沒有回報 log。</td></tr>';
		}
		foreach ($logs as $item) {
			$log = $item['data'];
			$relative = $item['relative'];
			$trace_id = isset($log['trace_id']) ? (string) $log['trace_id'] : '';
			$page_title = isset($log['page_title']) ? (string) $log['page_title'] : '';
			$page_url = isset($log['page_url']) ? (string) $log['page_url'] : '';
			$user_login = isset($log['user']['login']) ? (string) $log['user']['login'] : '';
			$webhook = isset($log['webhook']) && is_array($log['webhook']) ? $log['webhook'] : array();
			$view_url = add_query_arg(array('page' => 'mxp-feedback-reporter-logs', 'log' => $relative), admin_url('tools.php'));
			$resend_url = wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_resend_log&log=' . rawurlencode($relative)), 'mxp_feedback_resend_log_' . $relative);
			$delete_url = wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_delete_log&log=' . rawurlencode($relative)), 'mxp_feedback_delete_log_' . $relative);
			$screenshot_relative = isset($log['files']['screenshot']) ? (string) $log['files']['screenshot'] : '';
			$screenshot_url = $this->screenshot_view_url($screenshot_relative);
			$video_relative = isset($log['files']['video']) ? (string) $log['files']['video'] : '';
			$video_url = $this->video_view_url($video_relative);
			$is_selected = $selected_relative !== '' && $selected_relative === $relative;
			echo '<tr' . ($is_selected ? ' class="is-selected"' : '') . '>';
			echo '<td>' . esc_html(isset($log['created_at']) ? (string) $log['created_at'] : '') . '</td>';
			echo '<td><code>' . esc_html($trace_id) . '</code></td>';
			echo '<td>' . esc_html($this->short_text($page_title !== '' ? $page_title : $page_url, 80)) . '</td>';
			echo '<td>' . esc_html($user_login) . '</td>';
			echo '<td>' . $this->webhook_status_badge($webhook) . '<br><small>' . esc_html($this->webhook_format_label($this->log_webhook_format($webhook)) . ' · ' . $this->webhook_status_text($webhook)) . '</small></td>';
			echo '<td>' . $this->render_log_file_cell($relative, (int) $item['size'], $screenshot_relative, $screenshot_url, $video_relative, $video_url) . '</td>';
			echo '<td><div class="mxp-feedback-log-actions"><a class="button" href="' . esc_url($view_url) . '#mxp-feedback-log-detail">檢視</a>' . $this->resend_action_link($resend_url) . '<a class="button button-link-delete" href="' . esc_url($delete_url) . '" onclick="return confirm(\'確定刪除此回報 log 與附件？\');">刪除</a></div></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '</div>';
		echo '</div>';
	}

	private function render_logs_admin_styles() {
		echo '<style>
		.mxp-feedback-log-detail{margin:16px 0 24px;padding:16px;border:1px solid #c3c4c7;background:#fff}
		.mxp-feedback-log-detail__head{display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:12px}
		.mxp-feedback-log-detail__head h2{margin:0}
		.mxp-feedback-log-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px}
		.mxp-feedback-log-card{min-width:0;border:1px solid #dcdcde;background:#fbfbfc;padding:12px}
		.mxp-feedback-log-card h3{margin:0 0 10px;font-size:14px}
		.mxp-feedback-log-kv{display:grid;grid-template-columns:minmax(92px,34%) 1fr;gap:6px 10px;margin:0}
		.mxp-feedback-log-kv dt{font-weight:600;color:#50575e}
		.mxp-feedback-log-kv dd{margin:0;min-width:0;overflow-wrap:anywhere}
		.mxp-feedback-log-message{white-space:pre-wrap;overflow-wrap:anywhere}
		.mxp-feedback-log-raw{max-height:420px;overflow:auto;padding:12px;background:#f6f7f7;border:1px solid #dcdcde}
		.mxp-feedback-log-table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch;background:#fff}
		.mxp-feedback-log-table{table-layout:fixed;min-width:980px}
		.mxp-feedback-log-table th,.mxp-feedback-log-table td{vertical-align:top;overflow-wrap:anywhere;word-break:break-word}
		.mxp-feedback-log-table code,.mxp-feedback-log-table small{white-space:normal;overflow-wrap:anywhere;word-break:break-word}
		.mxp-feedback-log-table tr.is-selected td{background:#f0f6fc}
		.mxp-feedback-log-actions{display:flex;flex-wrap:wrap;gap:6px;min-width:120px}
		.mxp-feedback-log-file-cell{display:grid;gap:6px;max-width:220px;min-width:0;overflow-wrap:anywhere}
		.mxp-feedback-log-file-cell code{display:block;max-width:100%;white-space:normal;overflow-wrap:anywhere;word-break:break-all}
		.mxp-feedback-log-thumb{display:block;max-width:180px;max-height:96px;width:auto;height:auto;border:1px solid #dcdcde;background:#fff;object-fit:contain}
		.mxp-feedback-log-screenshot{margin:16px 0 24px}
		.mxp-feedback-log-screenshot h3{margin:0 0 10px}
		.mxp-feedback-log-screenshot__frame{display:inline-block;max-width:100%;padding:8px;border:1px solid #dcdcde;background:#f6f7f7}
		.mxp-feedback-log-screenshot__frame img{display:block;max-width:100%;height:auto;max-height:72vh;background:#fff}
		.mxp-feedback-log-screenshot__meta{margin:8px 0 0;color:#50575e}
		.mxp-feedback-log-video{margin:16px 0 24px}
		.mxp-feedback-log-video h3{margin:0 0 10px}
		.mxp-feedback-log-video video{display:block;max-width:100%;max-height:72vh;border:1px solid #dcdcde;background:#000}
		.mxp-feedback-webhook-badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;font-weight:600;line-height:1.8}
		.mxp-feedback-webhook-badge.is-success{background:#edfaef;color:#0a6b19}
		.mxp-feedback-webhook-badge.is-failed{background:#fcf0f1;color:#8a2424}
		.mxp-feedback-webhook-badge.is-pending{background:#f0f0f1;color:#50575e}
		.mxp-feedback-webhook-badge.is-skipped{background:#fff8e5;color:#7a4b00}
		@media (max-width:782px){
			.mxp-feedback-log-detail{margin-right:0;padding:12px}
			.mxp-feedback-log-grid{grid-template-columns:1fr}
			.mxp-feedback-log-kv{grid-template-columns:1fr}
			.mxp-feedback-log-kv dt{margin-top:8px}
			.mxp-feedback-log-actions .button{width:100%;text-align:center}
			.mxp-feedback-log-thumb{max-width:100%;max-height:180px}
		}
		</style>';
	}

	private function render_log_detail($log, $relative) {
		$webhook = isset($log['webhook']) && is_array($log['webhook']) ? $log['webhook'] : array();
		$user = isset($log['user']) && is_array($log['user']) ? $log['user'] : array();
		$request = isset($log['request']) && is_array($log['request']) ? $log['request'] : array();
		$client = isset($log['client']) && is_array($log['client']) ? $log['client'] : array();
		$context = isset($client['context']) && is_array($client['context']) ? $client['context'] : array();
		$seo = isset($context['seo']) && is_array($context['seo']) ? $context['seo'] : array();
		$files = isset($log['files']) && is_array($log['files']) ? $log['files'] : array();
		$resends = isset($log['webhook_resends']) && is_array($log['webhook_resends']) ? $log['webhook_resends'] : array();
		$resend_url = wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_resend_log&log=' . rawurlencode($relative)), 'mxp_feedback_resend_log_' . $relative);
		$delete_url = wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_delete_log&log=' . rawurlencode($relative)), 'mxp_feedback_delete_log_' . $relative);

		echo '<section id="mxp-feedback-log-detail" class="mxp-feedback-log-detail">';
		echo '<div class="mxp-feedback-log-detail__head"><div><h2>Log 詳細內容</h2><p><code>' . esc_html($relative) . '</code></p></div>';
		echo '<div class="mxp-feedback-log-actions">' . $this->resend_action_link($resend_url, 'button button-primary') . '<a class="button button-link-delete" href="' . esc_url($delete_url) . '" onclick="return confirm(\'確定刪除此回報 log 與附件？\');">刪除</a></div></div>';
		echo '<div class="mxp-feedback-log-grid">';
		$this->render_log_card('摘要', array(
			'Trace ID' => isset($log['trace_id']) ? $log['trace_id'] : '',
			'建立時間' => isset($log['created_at']) ? $log['created_at'] : '',
			'站台' => isset($log['site_url']) ? $log['site_url'] : '',
			'頁面標題' => isset($log['page_title']) ? $log['page_title'] : '',
			'頁面 URL' => isset($log['page_url']) ? $log['page_url'] : '',
		));
		$this->render_log_card('Webhook', array(
			'狀態' => $this->webhook_status_text($webhook),
			'類型' => $this->webhook_format_label($this->log_webhook_format($webhook)),
			'Host' => isset($webhook['url_host']) ? $webhook['url_host'] : '',
			'HTTP' => isset($webhook['status_code']) && $webhook['status_code'] !== null ? $webhook['status_code'] : '-',
			'錯誤' => isset($webhook['error']) ? $webhook['error'] : '',
			'耗時' => isset($webhook['duration_ms']) && $webhook['duration_ms'] !== null ? $webhook['duration_ms'] . 'ms' : '-',
			'補送次數' => count($resends),
			'最後補送' => !empty($resends) && isset($resends[count($resends) - 1]['resent_at']) ? $resends[count($resends) - 1]['resent_at'] : '-',
		), $this->webhook_status_badge($webhook));
		$this->render_log_card('回報者', array(
			'User ID' => isset($user['id']) ? $user['id'] : '',
			'帳號' => isset($user['login']) ? $user['login'] : '',
			'Email' => isset($user['email']) ? $user['email'] : '',
			'角色' => isset($user['roles']) && is_array($user['roles']) ? implode(', ', $user['roles']) : '',
		));
		$this->render_log_card('請求 / 裝置', array(
			'IP' => isset($request['ip']) ? $request['ip'] : '',
			'Referer' => isset($request['referer']) ? $request['referer'] : '',
			'User Agent' => isset($request['user_agent']) ? $request['user_agent'] : '',
			'Viewport' => isset($client['viewport']) ? $client['viewport'] : '',
			'Screen' => isset($client['screen']) ? $client['screen'] : '',
			'DPR' => isset($client['device_pixel_ratio']) ? $client['device_pixel_ratio'] : '',
			'Language' => isset($context['language']) ? $context['language'] : '',
			'Timezone' => isset($context['timezone']) ? $context['timezone'] : '',
		));
		$this->render_log_card('SEO', array(
			'Document title' => isset($seo['documenttitle']) ? $seo['documenttitle'] : '',
			'Meta title' => isset($seo['metatitle']) ? $seo['metatitle'] : '',
			'Description' => isset($seo['description']) ? $seo['description'] : '',
			'Robots' => isset($seo['robots']) ? $seo['robots'] : '',
			'Canonical' => isset($seo['canonical']) ? $seo['canonical'] : '',
			'OG title' => isset($seo['ogtitle']) ? $seo['ogtitle'] : '',
			'OG URL' => isset($seo['ogurl']) ? $seo['ogurl'] : '',
			'Twitter card' => isset($seo['twittercard']) ? $seo['twittercard'] : '',
			'H1' => isset($seo['h1']) && is_array($seo['h1']) ? implode(' | ', $seo['h1']) : '',
			'JSON-LD' => isset($seo['jsonldtypes']) && is_array($seo['jsonldtypes']) ? implode(', ', $seo['jsonldtypes']) : '',
		));
		$this->render_log_card('檔案', array(
			'Log' => isset($files['log']) ? $files['log'] : $relative,
			'Screenshot' => isset($files['screenshot']) ? $files['screenshot'] : '',
			'Video' => isset($files['video']) ? $files['video'] : '',
		));
		echo '</div>';
		$this->render_log_screenshot_preview($files);
		$this->render_log_video_preview($files);
		echo '<h3>使用者描述</h3><div class="mxp-feedback-log-card mxp-feedback-log-message">' . nl2br(esc_html(isset($log['message']) ? (string) $log['message'] : '')) . '</div>';
		$console_errors = isset($context['consoleerrors']) && is_array($context['consoleerrors']) ? $context['consoleerrors'] : (isset($context['consoleErrors']) && is_array($context['consoleErrors']) ? $context['consoleErrors'] : array());
		if (!empty($console_errors)) {
			echo '<h3>Console errors</h3><div class="mxp-feedback-log-card"><ol>';
			foreach (array_slice(array_map('strval', $console_errors), -10) as $error) {
				echo '<li>' . esc_html($error) . '</li>';
			}
			echo '</ol></div>';
		}

		echo '<details><summary>Raw JSON</summary><pre class="mxp-feedback-log-raw">' . esc_html(wp_json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre></details>';
		echo '</section>';
	}
	private function render_webhook_config_notice() {
		$webhook_url = $this->configured_webhook_url();
		if (!MDT_FEEDBACK_REPORTER_ENABLE) {
			echo '<div class="notice notice-warning inline"><p><strong>Feedback Reporter 已被常數關閉。</strong>目前 `MDT_FEEDBACK_REPORTER_ENABLE` 為 false；啟用子外掛後預設會開啟回報功能，只有此常數可覆寫關閉。</p></div>';
			return;
		}
		if ($webhook_url === '') {
			echo '<div class="notice notice-warning inline"><p><strong>Webhook URL 尚未設定。</strong>Feedback Reporter 已啟用並會保存本機 log/截圖/錄影，但不會送出外部通知；如需通知請在 WordPress 載入前設定 <code>MDT_FEEDBACK_REPORTER_WEBHOOK_URL</code>。</p></div>';
			return;
		}
		$format = $this->webhook_format($webhook_url);
		$message = 'Webhook URL 已設定，當前通知類型：' . $this->webhook_format_label($format) . '。Host：' . (string) wp_parse_url($webhook_url, PHP_URL_HOST) . '。';
		if ($format === 'slack') {
			$message .= ' Slack incoming webhook 使用 JSON + Block Kit；截圖與錄影檔案仍保存在本機 log，通知內以文字連結與後台 Log 入口呈現，不直接上傳或嵌入預覽圖。';
		}
		echo '<div class="notice notice-info inline"><p>' . esc_html($message) . '</p></div>';
	}

	private function resend_action_link($url, $class = 'button') {
		if ($this->configured_webhook_url() === '') {
			return '<span class="' . esc_attr($class) . ' disabled" aria-disabled="true" title="尚未設定 MDT_FEEDBACK_REPORTER_WEBHOOK_URL，無法補送 webhook。">補送 webhook</span>';
		}
		return '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '">補送 webhook</a>';
	}

	private function render_log_card($title, $rows, $badge = '') {
		echo '<div class="mxp-feedback-log-card"><h3>' . esc_html($title) . ($badge !== '' ? ' ' . $badge : '') . '</h3><dl class="mxp-feedback-log-kv">';
		foreach ($rows as $label => $value) {
			echo '<dt>' . esc_html($label) . '</dt><dd>' . $this->format_log_value($value) . '</dd>';
		}
		echo '</dl></div>';
	}

	private function render_log_file_cell($log_relative, $log_size, $screenshot_relative, $screenshot_url, $video_relative = '', $video_url = '') {
		$html = '<div class="mxp-feedback-log-file-cell">';
		$html .= '<div><strong>Log</strong><br><code>' . esc_html($log_relative) . '</code><br>' . esc_html($this->format_bytes($log_size)) . '</div>';
		if ($screenshot_url !== '') {
			$html .= '<div><strong>Screenshot</strong><br><a href="' . esc_url($screenshot_url) . '" target="_blank" rel="noopener noreferrer"><img class="mxp-feedback-log-thumb" src="' . esc_url($screenshot_url) . '" alt="截圖預覽" loading="lazy"></a><code>' . esc_html($screenshot_relative) . '</code></div>';
		} elseif ($screenshot_relative !== '') {
			$html .= '<div><strong>Screenshot</strong><br><code>' . esc_html($screenshot_relative) . '</code><br><span aria-hidden="true">找不到檔案</span></div>';
		}
		if ($video_url !== '') {
			$html .= '<div><strong>Video</strong><br><a href="' . esc_url($video_url) . '" target="_blank" rel="noopener noreferrer">開啟影片</a><br><code>' . esc_html($video_relative) . '</code></div>';
		} elseif ($video_relative !== '') {
			$html .= '<div><strong>Video</strong><br><code>' . esc_html($video_relative) . '</code><br><span aria-hidden="true">找不到檔案</span></div>';
		}
		$html .= '</div>';
		return $html;
	}

	private function render_log_screenshot_preview($files) {
		$screenshot_relative = isset($files['screenshot']) ? (string) $files['screenshot'] : '';
		$screenshot_url = $this->screenshot_view_url($screenshot_relative);
		echo '<section class="mxp-feedback-log-screenshot">';
		echo '<h3>截圖預覽</h3>';
		if ($screenshot_url === '') {
			echo '<div class="mxp-feedback-log-card">找不到此回報的截圖檔案。</div>';
			echo '</section>';
			return;
		}
		echo '<a class="mxp-feedback-log-screenshot__frame" href="' . esc_url($screenshot_url) . '" target="_blank" rel="noopener noreferrer">';
		echo '<img src="' . esc_url($screenshot_url) . '" alt="Feedback Reporter 截圖預覽" loading="eager">';
		echo '</a>';
		echo '<p class="mxp-feedback-log-screenshot__meta"><code>' . esc_html($screenshot_relative) . '</code></p>';
		echo '</section>';
	}

	private function render_log_video_preview($files) {
		$video_relative = isset($files['video']) ? (string) $files['video'] : '';
		$video_url = $this->video_view_url($video_relative);
		if ($video_relative === '') {
			return;
		}
		echo '<section id="mxp-feedback-log-video" class="mxp-feedback-log-video">';
		echo '<h3>錄影預覽</h3>';
		if ($video_url === '') {
			echo '<div class="mxp-feedback-log-card">找不到此回報的錄影檔案。</div>';
			echo '</section>';
			return;
		}
		echo '<video controls preload="metadata" src="' . esc_url($video_url) . '"></video>';
		echo '<p class="mxp-feedback-log-screenshot__meta"><code>' . esc_html($video_relative) . '</code></p>';
		echo '</section>';
	}

	private function screenshot_view_url($relative) {
		$relative = $this->sanitize_report_relative_file($relative, array('png', 'jpg', 'jpeg', 'webp'));
		if ($relative === '' || $this->absolute_report_file_path($relative, array('png', 'jpg', 'jpeg', 'webp')) === '') {
			return '';
		}
		return wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_view_screenshot&file=' . rawurlencode($relative)), 'mxp_feedback_view_screenshot_' . $relative);
	}

	private function video_view_url($relative) {
		$allowed = array('webm', 'mp4', 'mov');
		$relative = $this->sanitize_report_relative_file($relative, $allowed);
		if ($relative === '' || $this->absolute_report_file_path($relative, $allowed) === '') {
			return '';
		}
		return wp_nonce_url(admin_url('admin-post.php?action=mxp_feedback_reporter_view_video&file=' . rawurlencode($relative)), 'mxp_feedback_view_video_' . $relative);
	}

	private function format_log_value($value) {
		if (is_array($value)) {
			$value = wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}
		$value = trim((string) $value);
		if ($value === '') {
			return '<span aria-hidden="true">-</span>';
		}
		if (preg_match('#^https?://#i', $value)) {
			return '<a href="' . esc_url($value) . '" target="_blank" rel="noopener noreferrer">' . esc_html($value) . '</a>';
		}
		return esc_html($value);
	}

	public function handle_delete_log() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to do that.', 'default'));
		}
		$relative = isset($_REQUEST['log']) ? $this->sanitize_relative_path(wp_unslash($_REQUEST['log'])) : '';
		check_admin_referer('mxp_feedback_delete_log_' . $relative);
		$deleted = $relative !== '' && $this->delete_report_for_log($relative);
		$notice = $deleted ? 'deleted' : 'delete_failed';
		wp_safe_redirect(add_query_arg(array('page' => 'mxp-feedback-reporter-logs', 'mxp_feedback_notice' => $notice), admin_url('tools.php')));
		exit;
	}

	public function handle_resend_log() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to do that.', 'default'));
		}
		$relative = isset($_REQUEST['log']) ? $this->sanitize_relative_path(wp_unslash($_REQUEST['log'])) : '';
		check_admin_referer('mxp_feedback_resend_log_' . $relative);
		$result = $relative !== '' ? $this->resend_report_for_log($relative) : new \WP_Error('missing_log', '找不到指定的 log 檔案。');
		$notice = is_wp_error($result) ? 'resend_failed' : (!empty($result['success']) ? 'resent' : 'resend_failed');
		wp_safe_redirect(add_query_arg(array('page' => 'mxp-feedback-reporter-logs', 'log' => $relative, 'mxp_feedback_notice' => $notice), admin_url('tools.php')));
		exit;
	}

	public function handle_view_screenshot() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'default'), 403);
		}
		$relative = isset($_GET['file']) ? $this->sanitize_report_relative_file(wp_unslash($_GET['file']), array('png', 'jpg', 'jpeg', 'webp')) : '';
		if ($relative === '') {
			wp_die('找不到指定的截圖檔案。', 404);
		}
		check_admin_referer('mxp_feedback_view_screenshot_' . $relative);
		$absolute = $this->absolute_report_file_path($relative, array('png', 'jpg', 'jpeg', 'webp'));
		if ($absolute === '') {
			wp_die('找不到指定的截圖檔案。', 404);
		}
		nocache_headers();
		header('Content-Type: ' . $this->image_content_type($relative));
		header('Content-Length: ' . filesize($absolute));
		header('Content-Disposition: inline; filename="' . sanitize_file_name(basename($relative)) . '"');
		header('X-Content-Type-Options: nosniff');
		readfile($absolute);
		exit;
	}

	public function handle_view_video() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'default'), 403);
		}
		$allowed = array('webm', 'mp4', 'mov');
		$relative = isset($_GET['file']) ? $this->sanitize_report_relative_file(wp_unslash($_GET['file']), $allowed) : '';
		if ($relative === '') {
			wp_die('找不到指定的錄影檔案。', 404);
		}
		check_admin_referer('mxp_feedback_view_video_' . $relative);
		$absolute = $this->absolute_report_file_path($relative, $allowed);
		if ($absolute === '') {
			wp_die('找不到指定的錄影檔案。', 404);
		}
		nocache_headers();
		header('Content-Type: ' . $this->video_content_type($relative));
		header('Content-Length: ' . filesize($absolute));
		header('Content-Disposition: inline; filename="' . sanitize_file_name(basename($relative)) . '"');
		header('X-Content-Type-Options: nosniff');
		readfile($absolute);
		exit;
	}

	private function load_assets($admin_context) {
		if (!$this->should_output_widget($admin_context)) {
			return;
		}

		$base_url = plugin_dir_url($this->plugin_file);
		$version = self::VERSION;

		wp_register_script($this->plugin_slug . '-snapdom', $base_url . 'includes/assets/js/feedback-reporter/vendor/snapdom.js', array(), '3.2.0', true);
		wp_register_script($this->plugin_slug . '-painterro', $base_url . 'includes/assets/js/feedback-reporter/vendor/painterro.min.js', array(), '1.2.92', true);
		wp_register_script($this->plugin_slug . '-app', $base_url . 'includes/assets/js/feedback-reporter/app.js', array($this->plugin_slug . '-snapdom', $this->plugin_slug . '-painterro'), $version, true);
		// Painterro bundles Lodash 4 and writes to window._; keep WordPress' Underscore intact for media/editor scripts.
		$preserve_underscore_global = '(function(){var state=window.mxpFeedbackReporterGlobals;if(!state||typeof state!=="object"){state={};window.mxpFeedbackReporterGlobals=state;}state.underscore={had:Object.prototype.hasOwnProperty.call(window,"_"),value:window._};}());';
		$restore_underscore_global = '(function(){var state=window.mxpFeedbackReporterGlobals;if(!state||typeof state!=="object"){return;}var guard=state.underscore;if(!guard){return;}if(guard.had){window._=guard.value;}else{try{delete window._;}catch(err){window._=undefined;}}delete state.underscore;}());';
		wp_add_inline_script($this->plugin_slug . '-painterro', $preserve_underscore_global, 'before');
		wp_add_inline_script($this->plugin_slug . '-painterro', $restore_underscore_global);

		wp_register_style($this->plugin_slug . '-painterro', $base_url . 'includes/assets/css/feedback-reporter/vendor/painterro/css/styles.css', array(), '1.2.92');
		wp_register_style($this->plugin_slug . '-painterro-bar', $base_url . 'includes/assets/css/feedback-reporter/vendor/painterro/css/bar-styles.css', array($this->plugin_slug . '-painterro'), '1.2.92');
		wp_register_style($this->plugin_slug . '-app', $base_url . 'includes/assets/css/feedback-reporter/app.css', array($this->plugin_slug . '-painterro-bar'), $version);

		$is_anonymous = !is_user_logged_in();
		$anonymous_challenge = $is_anonymous ? $this->create_anonymous_challenge() : '';
		$max_image_bytes = $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_IMAGE_BYTES) : max(1, (int) MDT_FEEDBACK_REPORTER_MAX_IMAGE_BYTES);
		$max_video_bytes = $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_BYTES) : max(1, (int) MDT_FEEDBACK_REPORTER_MAX_VIDEO_BYTES);
		$max_video_seconds = $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_SECONDS) : max(1, (int) MDT_FEEDBACK_REPORTER_MAX_VIDEO_SECONDS);
		$video_enabled = !$is_anonymous || (bool) MDT_FEEDBACK_REPORTER_ANON_ALLOW_VIDEO;

		$config = array(
			'restUrl' => esc_url_raw(rest_url(self::REST_NAMESPACE . self::REST_ROUTE)),
			'snapdomModuleUrl' => esc_url_raw($base_url . 'includes/assets/js/feedback-reporter/vendor/snapdom.mjs?ver=3.2.0'),
			'nonce' => $is_anonymous ? '' : wp_create_nonce('wp_rest'),
			'position' => $this->button_position(),
			'surface' => $admin_context ? 'admin' : 'front',
			'adminButtonMode' => $this->admin_button_mode(),
			'captureTarget' => (string) MDT_FEEDBACK_REPORTER_CAPTURE_TARGET,
			'captureViewportOnly' => (bool) MDT_FEEDBACK_REPORTER_CAPTURE_VIEWPORT_ONLY,
			'imageFormat' => (string) MDT_FEEDBACK_REPORTER_IMAGE_FORMAT,
			'maxImageBytes' => $max_image_bytes,
			'maxVideoBytes' => $video_enabled ? $max_video_bytes : 0,
			'maxVideoSeconds' => $max_video_seconds,
			'maxCanvasWidth' => (int) MDT_FEEDBACK_REPORTER_MAX_CANVAS_WIDTH,
			'maxCanvasHeight' => (int) MDT_FEEDBACK_REPORTER_MAX_CANVAS_HEIGHT,
			'maxMessageLength' => (int) MDT_FEEDBACK_REPORTER_MAX_MESSAGE_LENGTH,
			'maskSelectors' => $this->constant_array('MDT_FEEDBACK_REPORTER_MASK_SELECTORS'),
			'ignoreSelectors' => array_values(array_unique(array_merge(
				$this->constant_array('MDT_FEEDBACK_REPORTER_IGNORE_SELECTORS'),
				array('.mxp-feedback-ignore', '[data-mxp-feedback-ignore]')
			))),
			'isAnonymous' => $is_anonymous,
			'anonymousChallenge' => $anonymous_challenge,
			'honeypotField' => (string) MDT_FEEDBACK_REPORTER_ANON_HONEYPOT_FIELD,
			'videoEnabled' => $video_enabled,
			'labels' => array(
				'button' => $admin_context ? '回報' : '回報問題',
				'buttonAria' => $admin_context ? '回報這個後台畫面的問題' : '回報這個頁面的問題',
				'capturing' => '正在擷取目前畫面；若瀏覽器跳出分享畫面提示，請選擇目前分頁以保留目前捲動位置。',
				'recording' => '請在瀏覽器分享畫面提示中選擇要錄製的分頁、視窗或螢幕；選擇後會顯示倒數與停止按鈕，也可用瀏覽器的停止分享提前結束。',
				'captureModeTitle' => '選擇回報方式',
				'captureModeHelp' => '一般問題用截圖；需要呈現操作流程、動畫或滑動狀況時可錄製短片。',
				'captureScreenshot' => '擷取截圖',
				'captureScreenshotHelp' => '擷取目前畫面後進入標註。',
				'recordScreen' => '錄製短片',
				'recordScreenHelp' => '錄製最長 ' . $max_video_seconds . ' 秒；錄影中可按停止，不需要錄滿。',
				'recordingAttached' => '已附上錄影短片。',
				'recordingActive' => '錄影中',
				'recordingRemaining' => '錄影中，剩餘時間：',
				'stopRecording' => '停止錄影',
				'stoppingRecording' => '停止中...',
				'recorderOpened' => '錄影控制器已在獨立視窗開啟；請在該視窗開始與停止錄影。',
				'recorderTitle' => '錄影控制器',
				'recorderIntro' => '錄影控制器會留在這個獨立視窗中；原頁跳轉或重新整理不會中斷錄影。',
				'recorderStart' => '選擇錄影來源',
				'recorderPreparing' => '正在準備錄影檔...',
				'recorderReviewTitle' => '確認並送出錄影回報',
				'recorderReviewHelp' => '請填寫問題描述。封面截圖與錄影檔會一起送出。',
				'videoPreview' => '錄影預覽',
				'recordingUnsupported' => '此瀏覽器不支援畫面錄影。',
				'recordingFailed' => '畫面錄影失敗或已取消。',
				'videoTooLarge' => '錄影檔案過大，請縮短錄製時間後重試。',
				'processing' => '處理中...',
				'submit' => '送出回報',
				'sending' => '正在送出...',
				'success' => '已送出，追蹤代碼：',
				'successTitle' => '回報已送出',
				'error' => '送出失敗，請稍後再試。',
				'reportTitle' => $admin_context ? '回報後台操作問題' : '回報網站問題',
				'reportHelp' => $admin_context ? '請簡短描述目前後台畫面遇到的問題。截圖會連同標註一起送出。' : '請簡短描述遇到的問題。截圖會連同畫面標註一起送出。',
				'screenshotPreview' => '已標註的截圖預覽',
				'messageLabel' => '問題描述',
				'required' => '必填',
				'placeholder' => $admin_context ? '例如：商品編輯頁儲存按鈕點了沒有反應' : '例如：手機版結帳按鈕被下方工具列擋住',
				'retake' => '重來',
				'cancel' => '取消',
				'done' => '完成',
				'editorTitle' => '標註截圖',
				'editorHelp' => '選擇工具後在截圖上拖曳。若自動截圖沒有抓到當前畫面，可上傳圖片或貼上剪貼簿截圖取代。',
				'rect' => '框線',
				'arrow' => '箭頭',
				'brush' => '畫筆',
				'text' => '文字',
				'pixelate' => '馬賽克',
				'undo' => '復原上一步',
				'styleColor' => '顏色',
				'styleSize' => '大小',
				'sizeSmall' => '小',
				'sizeMedium' => '中',
				'sizeLarge' => '大',
				'reset' => '重設',
				'next' => '下一步',
				'annotationPrompt' => '請輸入標註文字',
				'annotationDefault' => '問題位置',
				'confirmCancel' => '確定要取消回報嗎？',
				'emptyMessage' => '請填寫問題描述。',
				'unableTitle' => '無法建立回報',
				'retry' => '重試',
				'replaceScreenshot' => '取代截圖',
				'uploadScreenshot' => '上傳截圖',
				'pasteHint' => '也可在此視窗按 Ctrl/⌘+V 貼上圖片。',
				'replacementReady' => '已改用你提供的截圖，可繼續標註。',
				'unsupportedImage' => '只支援 PNG、JPEG 或 WebP 圖片。',
			),
		);

		wp_localize_script($this->plugin_slug . '-app', 'MxpFeedbackReporter', $config);
		wp_enqueue_style($this->plugin_slug . '-painterro');
		wp_enqueue_style($this->plugin_slug . '-painterro-bar');
		wp_enqueue_style($this->plugin_slug . '-app');
		wp_enqueue_script($this->plugin_slug . '-snapdom');
		wp_enqueue_script($this->plugin_slug . '-painterro');
		wp_enqueue_script($this->plugin_slug . '-app');
	}

	public function should_output_widget($admin_context = null) {
		if (!MDT_FEEDBACK_REPORTER_ENABLE || !MDT_FEEDBACK_REPORTER_DISPLAY || wp_doing_ajax() || wp_doing_cron()) {
			return false;
		}
		$is_admin = $admin_context === null ? is_admin() : (bool) $admin_context;
		if ($is_admin && !MDT_FEEDBACK_REPORTER_ADMIN_ENABLE) {
			return false;
		}
		if (!is_user_logged_in()) {
			return !$is_admin && (bool) MDT_FEEDBACK_REPORTER_ALLOW_ANONYMOUS;
		}
		if (!$this->current_user_allowed()) {
			return false;
		}
		if (!$this->request_path_allowed($this->current_request_path())) {
			return false;
		}
		return true;
	}

	public function handle_feedback_report($request) {
		if (!MDT_FEEDBACK_REPORTER_ENABLE) {
			return $this->rest_error('reporter_disabled', '回報功能已停用。', 403);
		}
		$is_anonymous = !is_user_logged_in();
		if ($is_anonymous) {
			$anonymous_auth = $this->verify_anonymous_request($request);
			if (is_wp_error($anonymous_auth)) {
				$error_data = $anonymous_auth->get_error_data();
				$status = is_array($error_data) && isset($error_data['status']) ? (int) $error_data['status'] : 403;
				return $this->rest_error($anonymous_auth->get_error_code(), $anonymous_auth->get_error_message(), $status);
			}
			$rate = $this->check_anonymous_rate_limit($request);
		} else {
			if (!$this->verify_rest_nonce($request)) {
				return $this->rest_error('bad_nonce', '請重新整理頁面後再試。', 403);
			}
			if (!$this->current_user_allowed()) {
				return $this->rest_error('forbidden_user', '此帳號沒有回報權限。', 403);
			}
			$rate = $this->check_rate_limit(get_current_user_id());
		}
		if (is_wp_error($rate)) {
			return $this->rest_error($rate->get_error_code(), $rate->get_error_message(), 429);
		}

		$webhook_url = $this->configured_webhook_url();
		if ($webhook_url !== '') {
			$webhook_validation = $this->validate_webhook_url($webhook_url);
			if (is_wp_error($webhook_validation)) {
				return $this->rest_error($webhook_validation->get_error_code(), $webhook_validation->get_error_message(), 400);
			}
		}

		$message = sanitize_textarea_field((string) $request->get_param('message'));
		if ($message === '') {
			return $this->rest_error('empty_message', '請填寫問題描述。', 400);
		}
		if (function_exists('mb_strlen') ? mb_strlen($message) > MDT_FEEDBACK_REPORTER_MAX_MESSAGE_LENGTH : strlen($message) > MDT_FEEDBACK_REPORTER_MAX_MESSAGE_LENGTH) {
			return $this->rest_error('message_too_long', '問題描述過長。', 400);
		}

		$file = $this->get_screenshot_file($request);
		if (is_wp_error($file)) {
			return $this->rest_error($file->get_error_code(), $file->get_error_message(), 400);
		}

		$prepared_file = $this->prepare_screenshot_file($file, $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_IMAGE_BYTES) : null);
		if (is_wp_error($prepared_file)) {
			return $this->rest_error($prepared_file->get_error_code(), $prepared_file->get_error_message(), 400);
		}

		$video_file = $this->get_video_file($request);
		if (is_wp_error($video_file)) {
			return $this->rest_error($video_file->get_error_code(), $video_file->get_error_message(), 400);
		}
		$prepared_video = null;
		if (is_array($video_file)) {
			if ($is_anonymous && !MDT_FEEDBACK_REPORTER_ANON_ALLOW_VIDEO) {
				return $this->rest_error('anonymous_video_disabled', '匿名回報未開放錄影檔案。', 403);
			}
			$prepared_video = $this->prepare_video_file($video_file, $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_BYTES) : null, $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_SECONDS) : null);
			if (is_wp_error($prepared_video)) {
				return $this->rest_error($prepared_video->get_error_code(), $prepared_video->get_error_message(), 400);
			}
		}

		$trace_id = $this->generate_trace_id();
		$paths = $this->store_screenshot($prepared_file['path'], $trace_id, $prepared_file['extension']);
		if (!empty($prepared_file['temporary'])) {
			@unlink($prepared_file['path']);
		}
		if (is_wp_error($paths)) {
			return $this->rest_error($paths->get_error_code(), $paths->get_error_message(), 500);
		}
		$video_relative = '';
		if (is_array($prepared_video)) {
			$video_paths = $this->store_report_attachment($prepared_video['path'], $paths, 'recording', $prepared_video['extension']);
			if (is_wp_error($video_paths)) {
				return $this->rest_error($video_paths->get_error_code(), $video_paths->get_error_message(), 500);
			}
			$video_relative = $video_paths['relative'];
		}


		$log = $this->build_log($request, $trace_id, $message, $paths['relative'], $paths['log_relative'], $video_relative, $is_anonymous);
		$log['webhook'] = $this->webhook_pending_result($webhook_url);
		if ($this->protection_warning !== '') {
			$log['protection_warning'] = $this->protection_warning;
		}
		$this->write_json_log($paths['log_absolute'], $log);

		$webhook_result = $webhook_url === '' ? $this->webhook_skipped_result('Webhook URL 未設定。') : $this->send_webhook($trace_id, $message, $paths['absolute'], $request, $log);
		$log['webhook'] = $webhook_result;
		$this->write_json_log($paths['log_absolute'], $log);
		if ($is_anonymous) {
			$this->consume_anonymous_challenge($request);
		}

		if ($webhook_url !== '' && empty($webhook_result['success'])) {
			return $this->rest_error('webhook_failed', '回報已保存，但 webhook 轉送失敗。', 502, array(
				'trace_id' => $trace_id,
				'status_code' => $webhook_result['status_code'],
			));
		}

		return rest_ensure_response(array(
			'success' => true,
			'trace_id' => $trace_id,
		));
	}

	private function verify_rest_nonce($request) {
		$nonce = (string) $request->get_param('nonce');
		if ($nonce === '' && isset($_SERVER['HTTP_X_WP_NONCE'])) {
			$nonce = (string) $_SERVER['HTTP_X_WP_NONCE'];
		}
		return $nonce !== '' && (bool) wp_verify_nonce($nonce, 'wp_rest');
	}

	private function create_anonymous_challenge() {
		$token = wp_generate_password(32, false, false);
		set_transient($this->anonymous_challenge_key($token), array('rate_key' => $this->anonymous_rate_key()), max(60, (int) MDT_FEEDBACK_REPORTER_ANON_CHALLENGE_TTL));
		return $token;
	}

	private function anonymous_challenge_key($token) {
		return 'mxp_feedback_anon_challenge_' . md5((string) $token);
	}

	private function verify_anonymous_request($request) {
		if (!MDT_FEEDBACK_REPORTER_ALLOW_ANONYMOUS) {
			return new \WP_Error('anonymous_disabled', '匿名回報未開放。', array('status' => 401));
		}
		$honeypot_field = (string) MDT_FEEDBACK_REPORTER_ANON_HONEYPOT_FIELD;
		if ($honeypot_field !== '' && trim((string) $request->get_param($honeypot_field)) !== '') {
			return new \WP_Error('spam_rejected', '回報驗證失敗。', array('status' => 403));
		}
		if (!$this->request_from_same_origin()) {
			return new \WP_Error('bad_origin', '回報來源驗證失敗。', array('status' => 403));
		}
		$page_url = esc_url_raw((string) $request->get_param('page_url'));
		if (!$this->anonymous_page_url_allowed($page_url)) {
			return new \WP_Error('bad_page_url', '此頁面不允許匿名回報。', array('status' => 403));
		}
		$challenge = (string) $request->get_param('anonymous_challenge');
		if ($challenge === '') {
			return new \WP_Error('bad_challenge', '回報驗證已失效，請重新整理頁面。', array('status' => 403));
		}
		$key = $this->anonymous_challenge_key($challenge);
		$challenge_data = get_transient($key);
		if (!is_array($challenge_data) || empty($challenge_data['rate_key']) || !hash_equals((string) $challenge_data['rate_key'], $this->anonymous_rate_key())) {
			return new \WP_Error('bad_challenge', '回報驗證已失效，請重新整理頁面。', array('status' => 403));
		}
		return true;
	}

	private function consume_anonymous_challenge($request) {
		$challenge = (string) $request->get_param('anonymous_challenge');
		if ($challenge !== '') {
			delete_transient($this->anonymous_challenge_key($challenge));
		}
	}

	private function request_from_same_origin() {
		$source = '';
		if (!empty($_SERVER['HTTP_ORIGIN'])) {
			$source = (string) wp_unslash($_SERVER['HTTP_ORIGIN']);
		} elseif (!empty($_SERVER['HTTP_REFERER'])) {
			$source = (string) wp_unslash($_SERVER['HTTP_REFERER']);
		}
		if ($source === '') {
			return false;
		}
		return $this->url_same_origin($source, home_url('/'));
	}

	private function anonymous_page_url_allowed($page_url) {
		if ($page_url === '' || !$this->url_same_origin($page_url, home_url('/'))) {
			return false;
		}
		$parsed = wp_parse_url($page_url);
		$path = $this->normalize_url_path(is_array($parsed) && isset($parsed['path']) ? $parsed['path'] : '/');
		$admin_path = $this->normalize_url_path($this->url_path(admin_url()));
		$login_path = $this->normalize_url_path($this->url_path(wp_login_url()));
		if ($this->path_prefix_match($path, $admin_path) || $this->path_prefix_match($path, $login_path)) {
			return false;
		}
		return $this->request_path_allowed($this->path_relative_to_home($path));
	}

	private function url_path($url) {
		$parsed = wp_parse_url($url);
		return is_array($parsed) && isset($parsed['path']) ? $parsed['path'] : '/';
	}

	private function normalize_url_path($path) {
		$path = '/' . ltrim((string) $path, '/');
		for ($i = 0; $i < 3; $i++) {
			$decoded = rawurldecode($path);
			if ($decoded === $path) {
				break;
			}
			$path = $decoded;
		}
		$path = str_replace('\\', '/', $path);
		$segments = explode('/', $path);
		$normalized = array();
		foreach ($segments as $segment) {
			if ($segment === '' || $segment === '.') {
				continue;
			}
			if ($segment === '..') {
				array_pop($normalized);
				continue;
			}
			$normalized[] = $segment;
		}
		return '/' . implode('/', $normalized);
	}

	private function path_relative_to_home($path) {
		$path = '/' . ltrim((string) $path, '/');
		$home_path = untrailingslashit($this->url_path(home_url('/')));
		if ($home_path !== '' && $home_path !== '/' && ($path === $home_path || strpos($path, $home_path . '/') === 0)) {
			$path = substr($path, strlen($home_path));
			$path = $path === '' ? '/' : $path;
		}
		return '/' . ltrim($path, '/');
	}

	private function url_same_origin($url, $base_url) {
		$url_parts = wp_parse_url($url);
		$base_parts = wp_parse_url($base_url);
		if (!is_array($url_parts) || !is_array($base_parts)) {
			return false;
		}
		$scheme = isset($url_parts['scheme']) ? strtolower($url_parts['scheme']) : '';
		$base_scheme = isset($base_parts['scheme']) ? strtolower($base_parts['scheme']) : '';
		$host = isset($url_parts['host']) ? strtolower($url_parts['host']) : '';
		$base_host = isset($base_parts['host']) ? strtolower($base_parts['host']) : '';
		$port = isset($url_parts['port']) ? (int) $url_parts['port'] : ($scheme === 'https' ? 443 : 80);
		$base_port = isset($base_parts['port']) ? (int) $base_parts['port'] : ($base_scheme === 'https' ? 443 : 80);
		return $scheme !== '' && $scheme === $base_scheme && $host !== '' && $host === $base_host && $port === $base_port;
	}

	public function current_user_allowed($user = null) {
		$user = $user instanceof \WP_User ? $user : wp_get_current_user();
		if (!$user || empty($user->ID)) {
			return false;
		}
		$user_id = (int) $user->ID;
		if (in_array($user_id, array_map('intval', $this->constant_array('MDT_FEEDBACK_REPORTER_DENIED_USER_IDS')), true)) {
			return false;
		}
		if (in_array($user_id, array_map('intval', $this->constant_array('MDT_FEEDBACK_REPORTER_ALLOWED_USER_IDS')), true)) {
			return true;
		}
		$allowed_roles = array_map('strval', $this->constant_array('MDT_FEEDBACK_REPORTER_ALLOWED_ROLES'));
		return count(array_intersect($allowed_roles, (array) $user->roles)) > 0;
	}

	public function request_path_allowed($path) {
		$path = '/' . ltrim((string) $path, '/');
		foreach ($this->constant_array('MDT_FEEDBACK_REPORTER_DENIED_PATHS') as $denied) {
			if ($this->path_prefix_match($path, $denied)) {
				return false;
			}
		}
		$allowed = $this->constant_array('MDT_FEEDBACK_REPORTER_ALLOWED_PATHS');
		if (empty($allowed)) {
			return true;
		}
		foreach ($allowed as $prefix) {
			if ($this->path_prefix_match($path, $prefix)) {
				return true;
			}
		}
		return false;
	}

	private function path_prefix_match($path, $prefix) {
		$prefix = '/' . ltrim((string) $prefix, '/');
		$prefix = rtrim($prefix, '/');
		if ($prefix === '') {
			$prefix = '/';
		}
		return $prefix === '/' || $path === $prefix || strpos($path, $prefix . '/') === 0;
	}

	private function current_request_path() {
		$uri = isset($_SERVER['REQUEST_URI']) ? rawurldecode((string) $_SERVER['REQUEST_URI']) : '/';
		$parsed = wp_parse_url($uri);
		return is_array($parsed) && isset($parsed['path']) ? $parsed['path'] : '/';
	}

	private function check_rate_limit($user_id) {
		$window = max(1, (int) MDT_FEEDBACK_REPORTER_RATE_LIMIT_WINDOW);
		$max = max(1, (int) MDT_FEEDBACK_REPORTER_RATE_LIMIT_MAX);
		$key = 'mxp_feedback_rate_' . (int) $user_id;
		$hits = get_transient($key);
		$hits = is_array($hits) ? array_map('intval', $hits) : array();
		$now = time();
		$hits = array_values(array_filter($hits, function($ts) use ($now, $window) {
			return $ts > ($now - $window);
		}));
		if (count($hits) >= $max) {
			return new \WP_Error('rate_limited', '回報太頻繁，請稍後再試。');
		}
		$hits[] = $now;
		set_transient($key, $hits, $window);
		return true;
	}


	private function anonymous_rate_key() {
		return 'mxp_feedback_anon_rate_' . md5($this->get_request_ip());
	}

	private function site_anonymous_rate_key() {
		return 'mxp_feedback_anon_rate_site';
	}

	private function check_rate_limit_key($key, $window, $max) {
		$hits = get_transient($key);
		$hits = is_array($hits) ? array_map('intval', $hits) : array();
		$now = time();
		$hits = array_values(array_filter($hits, function($ts) use ($now, $window) {
			return $ts > ($now - $window);
		}));
		if (count($hits) >= $max) {
			return new \WP_Error('rate_limited', '回報太頻繁，請稍後再試。');
		}
		$hits[] = $now;
		set_transient($key, $hits, $window);
		return true;
	}
	private function check_anonymous_rate_limit($request) {
		$window = max(1, (int) MDT_FEEDBACK_REPORTER_ANON_RATE_LIMIT_WINDOW);
		$max = max(1, (int) MDT_FEEDBACK_REPORTER_ANON_RATE_LIMIT_MAX);
		$ip_rate = $this->check_rate_limit_key($this->anonymous_rate_key(), $window, $max);
		if (is_wp_error($ip_rate)) {
			return $ip_rate;
		}
		return $this->check_rate_limit_key($this->site_anonymous_rate_key(), $window, max($max, $max * 10));
	}

	private function get_screenshot_file($request) {
		$files = $request->get_file_params();
		if (isset($files['screenshot']) && is_array($files['screenshot'])) {
			return $files['screenshot'];
		}
		return new \WP_Error('missing_screenshot', '找不到截圖檔案。');
	}

	private function get_video_file($request) {
		$files = $request->get_file_params();
		if (!isset($files['screen_recording']) || !is_array($files['screen_recording'])) {
			return null;
		}
		$file = $files['screen_recording'];
		$error = isset($file['error']) ? (int) $file['error'] : UPLOAD_ERR_OK;
		if ($error === UPLOAD_ERR_NO_FILE) {
			return null;
		}
		if ($error !== UPLOAD_ERR_OK) {
			return new \WP_Error('bad_video_upload', '錄影檔案上傳失敗。');
		}
		return $file;
	}

	private function validate_video_file($file, $max_bytes = null, $max_seconds = null) {
		if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
			if (!isset($file['tmp_name']) || !file_exists($file['tmp_name'])) {
				return new \WP_Error('bad_video_upload', '錄影檔案上傳失敗。');
			}
		}
		$size = isset($file['size']) ? (int) $file['size'] : filesize($file['tmp_name']);
		if ($size <= 0) {
			return new \WP_Error('bad_video_upload', '錄影檔案上傳失敗。');
		}
		if ($size > max(1, (int) ($max_bytes === null ? MDT_FEEDBACK_REPORTER_MAX_VIDEO_BYTES : $max_bytes))) {
			return new \WP_Error('video_too_large', '錄影檔案過大。');
		}
		$allowed = array(
			'video/webm' => 'webm',
			'video/mp4' => 'mp4',
			'video/quicktime' => 'mov',
		);
		$mime = '';
		if (class_exists('\\finfo')) {
			$finfo = new \finfo(FILEINFO_MIME_TYPE);
			$detected = $finfo->file($file['tmp_name']);
			if (is_string($detected)) {
				$mime = $detected;
			}
		}
		if (!isset($allowed[$mime]) && !empty($file['type']) && isset($allowed[$file['type']])) {
			$mime = $file['type'];
		}
		if (!isset($allowed[$mime])) {
			return new \WP_Error('bad_video_type', '錄影格式不支援。');
		}
		if ($max_seconds !== null) {
			$duration = $this->video_duration_seconds($file['tmp_name'], $mime);
			if ($duration === null) {
				return new \WP_Error('video_duration_unknown', '伺服器無法確認錄影長度。');
			}
			if ($duration > (max(1, (int) $max_seconds) + 1)) {
				return new \WP_Error('video_too_long', '錄影時間過長。');
			}
		}
		return array(
			'mime' => $mime,
			'extension' => $allowed[$mime],
			'size' => $size,
		);
	}

	private function prepare_video_file($file, $max_bytes = null, $max_seconds = null) {
		$validation = $this->validate_video_file($file, $max_bytes, $max_seconds);
		if (is_wp_error($validation)) {
			return $validation;
		}
		return array(
			'path' => $file['tmp_name'],
			'extension' => $validation['extension'],
			'mime' => $validation['mime'],
			'size' => $validation['size'],
			'temporary' => false,
		);
	}

	private function video_duration_seconds($path, $mime = '') {
		$mime = strtolower(trim((string) $mime));
		if ($mime === 'video/webm' || strtolower(pathinfo((string) $path, PATHINFO_EXTENSION)) === 'webm') {
			return $this->webm_duration_seconds($path);
		}
		if (!function_exists('wp_read_video_metadata') && defined('ABSPATH')) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		if (function_exists('wp_read_video_metadata')) {
			$metadata = @wp_read_video_metadata($path);
			if (is_array($metadata)) {
				if (isset($metadata['length']) && is_numeric($metadata['length']) && (float) $metadata['length'] > 0) {
					return (float) $metadata['length'];
				}
				if (isset($metadata['length_formatted']) && preg_match('/^(?:(\d+):)?(\d+):(\d+)$/', (string) $metadata['length_formatted'], $match)) {
					$hours = isset($match[1]) && $match[1] !== '' ? (int) $match[1] : 0;
					$seconds = (float) (($hours * 3600) + ((int) $match[2] * 60) + (int) $match[3]);
					return $seconds > 0 ? $seconds : null;
				}
			}
		}
		return $this->ffprobe_duration_seconds($path);
	}

	private function ffprobe_duration_seconds($path) {
		if (!function_exists('shell_exec')) {
			return null;
		}
		$command = 'ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 ' . escapeshellarg($path) . ' 2>/dev/null';
		$output = @shell_exec($command);
		if (!is_string($output)) {
			return null;
		}
		$duration = trim($output);
		if ($duration === '' || !is_numeric($duration)) {
			return null;
		}
		$seconds = (float) $duration;
		return $seconds > 0 ? $seconds : null;
	}

	private function webm_duration_seconds($path) {
		$data = @file_get_contents($path);
		if (!is_string($data) || $data === '') {
			return null;
		}
		$length = strlen($data);
		$segment = null;
		$offset = 0;
		while ($offset < $length) {
			$element = $this->read_ebml_element($data, $offset, $length);
			if (!$element) {
				break;
			}
			if ($element['id'] === 0x18538067) {
				$segment = $element;
				break;
			}
			$offset = $element['end'];
		}
		if (!$segment) {
			return null;
		}
		$scale = 1000000;
		$metadata_duration = null;
		$max_timecode = null;
		$offset = $segment['start'];
		while ($offset < $segment['end']) {
			$element = $this->read_ebml_element($data, $offset, $segment['end']);
			if (!$element) {
				break;
			}
			if ($element['id'] === 0x1549A966) {
				$info_offset = $element['start'];
				while ($info_offset < $element['end']) {
					$info = $this->read_ebml_element($data, $info_offset, $element['end']);
					if (!$info) {
						break;
					}
					if ($info['id'] === 0x2AD7B1 && $info['length'] > 0 && $info['length'] <= 8) {
						$scale_value = $this->read_unsigned_integer($data, $info['start'], $info['length']);
						if ($scale_value > 0) {
							$scale = $scale_value;
						}
					} elseif ($info['id'] === 0x4489 && in_array($info['length'], array(4, 8), true)) {
						$duration_value = $this->read_float($data, $info['start'], $info['length']);
						if ($duration_value !== null && $duration_value > 0) {
							$metadata_duration = (float) (($duration_value * $scale) / 1000000000);
						}
					}
					$info_offset = $info['end'];
				}
			} elseif ($element['id'] === 0x1F43B675) {
				$cluster_max = $this->webm_cluster_max_timecode($data, $element['start'], $element['end']);
				if ($cluster_max === false) {
					return null;
				}
				if ($cluster_max !== null) {
					$max_timecode = max($max_timecode === null ? 0 : $max_timecode, $cluster_max);
				}
			}
			$offset = $element['end'];
		}
		if ($max_timecode === null) {
			return null;
		}
		$seconds = ($max_timecode * $scale) / 1000000000;
		if ($seconds < 0) {
			return null;
		}
		return $metadata_duration !== null ? max((float) $seconds, $metadata_duration) : (float) $seconds;
	}

	private function webm_cluster_max_timecode($data, $start, $end) {
		$cluster_timecode = null;
		$max_timecode = null;
		$offset = $start;
		while ($offset < $end) {
			$element = $this->read_ebml_element($data, $offset, $end);
			if (!$element) {
				break;
			}
			if ($element['id'] === 0xE7 && $element['length'] > 0 && $element['length'] <= 8) {
				$cluster_timecode = $this->read_unsigned_integer($data, $element['start'], $element['length']);
			} elseif (($element['id'] === 0xA3 || $element['id'] === 0xA1) && $element['length'] >= 4) {
				if ($cluster_timecode === null) {
					return false;
				}
				$relative = $this->webm_block_relative_timecode($data, $element['start'], $element['length']);
				if ($relative !== null) {
					$max_timecode = max($max_timecode === null ? 0 : $max_timecode, $cluster_timecode + $relative);
				}
			} elseif ($element['id'] === 0xA0 && $element['length'] > 0) {
				$group_offset = $element['start'];
				while ($group_offset < $element['end']) {
					$child = $this->read_ebml_element($data, $group_offset, $element['end']);
					if (!$child) {
						break;
					}
					if ($child['id'] === 0xA1 && $child['length'] >= 4) {
						if ($cluster_timecode === null) {
							return false;
						}
						$relative = $this->webm_block_relative_timecode($data, $child['start'], $child['length']);
						if ($relative !== null) {
							$max_timecode = max($max_timecode === null ? 0 : $max_timecode, $cluster_timecode + $relative);
						}
					}
					$group_offset = $child['end'];
				}
			}
			$offset = $element['end'];
		}
		return $max_timecode;
	}

	private function webm_block_relative_timecode($data, $offset, $length) {
		$track = $this->read_ebml_vint($data, $offset, true);
		if (!$track) {
			return null;
		}
		$timecode_start = $offset + $track['length'];
		if ($timecode_start + 2 > $offset + $length) {
			return null;
		}
		$relative = unpack('n', substr($data, $timecode_start, 2));
		$relative = isset($relative[1]) ? (int) $relative[1] : 0;
		if ($relative >= 0x8000) {
			$relative -= 0x10000;
		}
		return $relative;
	}

	private function read_ebml_element($data, $offset, $limit) {
		$limit = min((int) $limit, strlen($data));
		$id = $this->read_ebml_vint($data, $offset, false);
		if (!$id) {
			return null;
		}
		$size_offset = $offset + $id['length'];
		$size = $this->read_ebml_vint($data, $size_offset, true);
		if (!$size) {
			return null;
		}
		$start = $size_offset + $size['length'];
		if ($start > $limit) {
			return null;
		}
		$length = (int) $size['value'];
		$end = $start + $length;
		if ($length < 0 || $end < $start || $end > $limit) {
			$end = $limit;
			$length = max(0, $end - $start);
		}
		return array(
			'id' => $id['value'],
			'start' => $start,
			'length' => $length,
			'end' => $end,
		);
	}

	private function read_ebml_vint($data, $offset, $strip_marker) {
		if ($offset >= strlen($data)) {
			return null;
		}
		$first = ord($data[$offset]);
		$mask = 0x80;
		$length = 1;
		while ($length <= 8 && ($first & $mask) === 0) {
			$mask >>= 1;
			$length++;
		}
		if ($length > 8 || $offset + $length > strlen($data)) {
			return null;
		}
		$value = $strip_marker ? ($first & ($mask - 1)) : $first;
		for ($i = 1; $i < $length; $i++) {
			$value = ($value << 8) | ord($data[$offset + $i]);
		}
		return array('value' => $value, 'length' => $length);
	}

	private function read_unsigned_integer($data, $offset, $length) {
		$value = 0;
		for ($i = 0; $i < $length && ($offset + $i) < strlen($data); $i++) {
			$value = ($value << 8) | ord($data[$offset + $i]);
		}
		return $value;
	}

	private function read_float($data, $offset, $length) {
		if ($offset + $length > strlen($data)) {
			return null;
		}
		if ($length === 4) {
			$value = unpack('G', substr($data, $offset, 4));
			return isset($value[1]) ? (float) $value[1] : null;
		}
		if ($length === 8) {
			$value = unpack('E', substr($data, $offset, 8));
			return isset($value[1]) ? (float) $value[1] : null;
		}
		return null;
	}

	private function validate_screenshot_file($file) {
		if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
			if (!isset($file['tmp_name']) || !file_exists($file['tmp_name'])) {
				return new \WP_Error('bad_screenshot_upload', '截圖上傳失敗。');
			}
		}
		$size = isset($file['size']) ? (int) $file['size'] : filesize($file['tmp_name']);
		if ($size <= 0) {
			return new \WP_Error('bad_screenshot_upload', '截圖上傳失敗。');
		}
		$info = function_exists('getimagesize') ? @getimagesize($file['tmp_name']) : false;
		$mime = $info && isset($info['mime']) ? $info['mime'] : (isset($file['type']) ? $file['type'] : '');
		$allowed = array(
			'image/png' => 'png',
			'image/jpeg' => 'jpg',
			'image/webp' => 'webp',
		);
		if (!isset($allowed[$mime])) {
			return new \WP_Error('bad_screenshot_type', '截圖格式不支援。');
		}
		return array(
			'mime' => $mime,
			'extension' => $allowed[$mime],
			'size' => $size,
			'width' => isset($info[0]) ? (int) $info[0] : 0,
			'height' => isset($info[1]) ? (int) $info[1] : 0,
		);
	}

	private function prepare_screenshot_file($file, $max_bytes = null) {
		$validation = $this->validate_screenshot_file($file);
		if (is_wp_error($validation)) {
			return $validation;
		}
		$max_bytes = max(1, (int) ($max_bytes === null ? MDT_FEEDBACK_REPORTER_MAX_IMAGE_BYTES : $max_bytes));
		$max_width = max(1, (int) MDT_FEEDBACK_REPORTER_MAX_CANVAS_WIDTH);
		$max_height = max(1, (int) MDT_FEEDBACK_REPORTER_MAX_CANVAS_HEIGHT);
		$needs_compression = $validation['size'] > $max_bytes || $validation['width'] > $max_width || $validation['height'] > $max_height;
		if (!$needs_compression) {
			return array(
				'path' => $file['tmp_name'],
				'extension' => $validation['extension'],
				'mime' => $validation['mime'],
				'size' => $validation['size'],
				'temporary' => false,
			);
		}
		return $this->compress_screenshot_file($file['tmp_name'], $validation, $max_bytes, $max_width, $max_height);
	}

	private function compress_screenshot_file($source, $validation, $max_bytes, $max_width, $max_height) {
		if (!function_exists('wp_get_image_editor') && defined('ABSPATH')) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if (!function_exists('wp_get_image_editor')) {
			return new \WP_Error('screenshot_compression_unavailable', '伺服器無法壓縮截圖。');
		}
		$width = max(1, (int) $validation['width']);
		$height = max(1, (int) $validation['height']);
		$fit_ratio = min(1, $max_width / $width, $max_height / $height);
		$scales = array(1, 0.85, 0.72, 0.6, 0.5, 0.42);
		$qualities = array(82, 72, 62, 52, 44);
		foreach ($scales as $scale) {
			$editor = wp_get_image_editor($source);
			if (is_wp_error($editor)) {
				return new \WP_Error('screenshot_compression_failed', '伺服器無法讀取截圖進行壓縮。');
			}
			$ratio = min(1, $fit_ratio * $scale);
			if ($ratio < 1) {
				$resize = $editor->resize(max(1, (int) floor($width * $ratio)), max(1, (int) floor($height * $ratio)), false);
				if (is_wp_error($resize)) {
					continue;
				}
			}
			foreach ($qualities as $quality) {
				$editor->set_quality($quality);
				$tmp = wp_tempnam('mxp-feedback-screenshot.jpg');
				if (!$tmp) {
					return new \WP_Error('screenshot_compression_failed', '無法建立截圖暫存檔。');
				}
				$saved = $editor->save($tmp, 'image/jpeg');
				if (is_wp_error($saved) || empty($saved['path']) || !file_exists($saved['path'])) {
					@unlink($tmp);
					continue;
				}
				$output = $saved['path'];
				$size = filesize($output);
				if ($size > 0 && $size <= $max_bytes) {
					if ($output !== $tmp) {
						@unlink($tmp);
					}
					return array(
						'path' => $output,
						'extension' => 'jpg',
						'mime' => 'image/jpeg',
						'size' => $size,
						'temporary' => true,
					);
				}
				@unlink($output);
				if ($output !== $tmp) {
					@unlink($tmp);
				}
			}
		}
		return new \WP_Error('screenshot_too_large', '截圖檔案過大，伺服器壓縮後仍超過限制。');
	}

	private function store_screenshot($source_path, $trace_id, $extension) {
		$dir = $this->current_log_report_dir();
		if (is_wp_error($dir)) {
			return $dir;
		}
		$storage_id = $dir['storage_id'];
		$screenshot_filename = sanitize_file_name($storage_id . '-screenshot.' . $extension);
		$log_filename = sanitize_file_name($storage_id . '-log.json');
		$absolute = trailingslashit($dir['absolute']) . $screenshot_filename;
		$relative = trailingslashit($dir['relative']) . $screenshot_filename;
		$log_absolute = trailingslashit($dir['absolute']) . $log_filename;
		$log_relative = trailingslashit($dir['relative']) . $log_filename;
		if (!@copy($source_path, $absolute)) {
			return new \WP_Error('store_failed', '截圖保存失敗。');
		}
		@chmod($absolute, 0640);
		return array(
			'absolute' => $absolute,
			'relative' => $relative,
			'log_absolute' => $log_absolute,
			'log_relative' => $log_relative,
			'storage_id' => $storage_id,
		);
	}

	private function store_report_attachment($source_path, $paths, $kind, $extension) {
		$kind = sanitize_key((string) $kind);
		$extension = strtolower(sanitize_key((string) $extension));
		if ($kind === '' || $extension === '' || empty($paths['log_absolute']) || empty($paths['storage_id'])) {
			return new \WP_Error('store_failed', '附件保存失敗。');
		}
		$dir_absolute = dirname($paths['log_absolute']);
		$dir_relative = dirname(isset($paths['log_relative']) ? $paths['log_relative'] : '');
		$filename = sanitize_file_name($paths['storage_id'] . '-' . $kind . '.' . $extension);
		$absolute = trailingslashit($dir_absolute) . $filename;
		$relative = trailingslashit($dir_relative) . $filename;
		if (!@copy($source_path, $absolute)) {
			return new \WP_Error('store_failed', '附件保存失敗。');
		}
		@chmod($absolute, 0640);
		return array(
			'absolute' => $absolute,
			'relative' => $relative,
		);
	}


	private function build_log($request, $trace_id, $message, $screenshot_relative, $log_relative = '', $video_relative = '', $is_anonymous = false) {
		$user = $is_anonymous ? null : wp_get_current_user();
		$context = $this->decode_client_context((string) $request->get_param('client_context_json'));
		$request_ip = $this->get_request_ip();
		return array(
			'trace_id' => $trace_id,
			'created_at' => gmdate('c'),
			'site_url' => home_url('/'),
			'page_url' => esc_url_raw((string) $request->get_param('page_url')),
			'page_title' => sanitize_text_field((string) $request->get_param('page_title')),
			'message' => $message,
			'user' => $is_anonymous ? array(
				'id' => 0,
				'login' => 'anonymous',
				'email' => '',
				'roles' => array('anonymous'),
			) : array(
				'id' => (int) $user->ID,
				'login' => $user->user_login,
				'email' => $user->user_email,
				'roles' => array_values((array) $user->roles),
			),
			'request' => array(
				'ip' => $request_ip,
				'ip_hash' => $is_anonymous && $request_ip !== '' ? hash('sha256', $request_ip) : '',
				'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '',
				'referer' => isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '',
			),
			'client' => array(
				'viewport' => absint($request->get_param('viewport_width')) . 'x' . absint($request->get_param('viewport_height')),
				'screen' => absint($request->get_param('screen_width')) . 'x' . absint($request->get_param('screen_height')),
				'device_pixel_ratio' => sanitize_text_field((string) $request->get_param('device_pixel_ratio')),
				'context' => $context,
			),
			'files' => array(
				'screenshot' => $screenshot_relative,
				'log' => $log_relative,
				'video' => $video_relative,
			),
		);
	}

	private function send_webhook($trace_id, $message, $screenshot_path, $request, $log) {
		$started = microtime(true);
		$webhook_url = $this->configured_webhook_url();
		$format = $this->webhook_format($webhook_url);
		$timestamp = (string) time();
		$file_hash = hash_file('sha256', $screenshot_path);
		$headers = array(
			'X-MXP-Feedback-Trace-Id' => $trace_id,
			'X-MXP-Feedback-Site' => home_url('/'),
			'X-MXP-Feedback-Timestamp' => $timestamp,
		);
		if ((string) MDT_FEEDBACK_REPORTER_WEBHOOK_SECRET !== '') {
			$canonical = $trace_id . "\n" . $timestamp . "\n" . $file_hash . "\n" . $message;
			$headers['X-MXP-Feedback-Signature'] = 'sha256=' . hash_hmac('sha256', $canonical, (string) MDT_FEEDBACK_REPORTER_WEBHOOK_SECRET);
		}

		$log_url = $this->log_admin_url($log);
		$video_url = !empty($log['files']['video']) ? $this->public_report_file_url($log['files']['video'], array('webm', 'mp4', 'mov')) : '';

		$fields = array(
			'trace_id' => $trace_id,
			'site_url' => home_url('/'),
			'page_url' => $log['page_url'],
			'page_title' => $log['page_title'],
			'message' => $message,
			'reported_at' => $log['created_at'],
			'user_id' => (string) $log['user']['id'],
			'user_login' => $log['user']['login'],
			'user_email' => $log['user']['email'],
			'user_roles' => wp_json_encode($log['user']['roles']),
			'ip' => $log['request']['ip'],
			'user_agent' => $log['request']['user_agent'],
			'viewport' => $log['client']['viewport'],
			'screen' => $log['client']['screen'],
			'device_pixel_ratio' => $log['client']['device_pixel_ratio'],
			'plugin_version' => self::VERSION,
			'context_json' => wp_json_encode($log['client']['context']),
			'seo_json' => wp_json_encode(isset($log['client']['context']['seo']) && is_array($log['client']['context']['seo']) ? $log['client']['context']['seo'] : array()),
			'screenshot_file' => isset($log['files']['screenshot']) ? $log['files']['screenshot'] : '',
			'video_file' => isset($log['files']['video']) ? $log['files']['video'] : '',
			'log_url' => $log_url,
			'video_url' => $video_url,
		);

		$request_body = $this->build_webhook_request($format, $fields, $screenshot_path, basename($screenshot_path), $message, $trace_id, $log);
		$headers = array_merge($headers, $request_body['headers']);
		$response = wp_safe_remote_post($webhook_url, array(
			'timeout' => max(1, (int) MDT_FEEDBACK_REPORTER_WEBHOOK_TIMEOUT),
			'redirection' => 0,
			'reject_unsafe_urls' => true,
			'sslverify' => (bool) MDT_FEEDBACK_REPORTER_WEBHOOK_SSL_VERIFY,
			'headers' => $headers,
			'body' => $request_body['body'],
		));
		$duration_ms = (int) round((microtime(true) - $started) * 1000);
		$result = array(
			'url_host' => wp_parse_url($webhook_url, PHP_URL_HOST),
			'format' => $format,
			'status_code' => null,
			'success' => false,
			'error' => null,
			'duration_ms' => $duration_ms,
		);
		if (is_wp_error($response)) {
			$result['error'] = $response->get_error_message();
			return $result;
		}
		$code = (int) wp_remote_retrieve_response_code($response);
		$result['status_code'] = $code;
		$result['success'] = $code >= 200 && $code < 300;
		if (!$result['success']) {
			$result['error'] = 'HTTP ' . $code;
		}
		return $result;
	}

	private function build_multipart_body($fields, $file_field, $file_path, $filename, $content_type = 'image/png') {
		$boundary = '----MxpFeedback' . wp_generate_password(24, false, false);
		$eol = "\r\n";
		$body = '';
		foreach ($fields as $name => $value) {
			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . str_replace('"', '', $name) . '"' . $eol . $eol;
			$body .= (string) $value . $eol;
		}
		$body .= '--' . $boundary . $eol;
		$body .= 'Content-Disposition: form-data; name="' . str_replace('"', '', $file_field) . '"; filename="' . sanitize_file_name($filename) . '"' . $eol;
		$body .= 'Content-Type: ' . $content_type . $eol . $eol;
		$body .= file_get_contents($file_path) . $eol;
		$body .= '--' . $boundary . '--' . $eol;
		return array('boundary' => $boundary, 'body' => $body);
	}

	private function build_webhook_request($format, $fields, $screenshot_path, $filename, $message, $trace_id, $log) {
		if ($format === 'slack') {
			return array(
				'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
				'body' => wp_json_encode($this->slack_payload($message, $trace_id, $log), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			);
		}
		$multipart = $this->build_webhook_multipart($format, $fields, $screenshot_path, $filename, $message, $trace_id, $log);
		return array(
			'headers' => array('Content-Type' => 'multipart/form-data; boundary=' . $multipart['boundary']),
			'body' => $multipart['body'],
		);
	}

	private function build_webhook_multipart($format, $fields, $screenshot_path, $filename, $message, $trace_id, $log) {
		$content_type = $this->image_content_type($filename);
		if ($format === 'discord') {
			$discord_filename = sanitize_file_name($trace_id . '-' . basename($filename));
			$embed = array(
				'title' => '網站問題回報',
				'description' => $this->discord_description($message),
				'color' => 10040115,
				'fields' => $this->discord_embed_fields($trace_id, $log),
				'image' => array('url' => 'attachment://' . $discord_filename),
				'footer' => array('text' => 'MXP Feedback Reporter · ' . self::VERSION),
				'timestamp' => $log['created_at'],
			);
			$page_url = $this->message_url(isset($log['page_url']) ? $log['page_url'] : '');
			if ($page_url !== '') {
				$embed['url'] = $page_url;
			}
			$payload = array(
				'content' => $this->discord_content($message, $trace_id, $log),
				'allowed_mentions' => array('parse' => array()),
				'embeds' => array($embed),
				'attachments' => array(array(
					'id' => 0,
					'filename' => $discord_filename,
				)),
			);
			return $this->build_multipart_body(array(
				'payload_json' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			), 'files[0]', $screenshot_path, $discord_filename, $content_type);
		}
		return $this->build_multipart_body($fields, 'screenshot', $screenshot_path, $filename, $content_type);
	}

	private function webhook_format($url = '') {
		$url = $url === '' ? $this->configured_webhook_url() : (string) $url;
		$format = defined('MDT_FEEDBACK_REPORTER_WEBHOOK_FORMAT') ? strtolower(trim((string) MDT_FEEDBACK_REPORTER_WEBHOOK_FORMAT)) : 'auto';
		if (in_array($format, array('generic', 'discord', 'slack'), true)) {
			return $format;
		}
		if ($this->is_discord_webhook_url($url)) {
			return 'discord';
		}
		if ($this->is_slack_webhook_url($url)) {
			return 'slack';
		}
		return 'generic';
	}

	private function configured_webhook_url() {
		return trim((string) MDT_FEEDBACK_REPORTER_WEBHOOK_URL);
	}

	private function is_discord_webhook_url($url) {
		$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
		$path = (string) wp_parse_url($url, PHP_URL_PATH);
		return in_array($host, array('discord.com', 'www.discord.com', 'discordapp.com', 'www.discordapp.com'), true) && strpos($path, '/api/webhooks/') === 0;
	}

	private function is_slack_webhook_url($url) {
		$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
		$path = (string) wp_parse_url($url, PHP_URL_PATH);
		return in_array($host, array('hooks.slack.com', 'hooks.slack-gov.com'), true) && strpos($path, '/services/') === 0;
	}

	private function slack_payload($message, $trace_id, $log) {
		$page_url = $this->message_url(isset($log['page_url']) ? $log['page_url'] : '');
		$log_url = $this->log_admin_url($log);
		$video_url = !empty($log['files']['video']) ? $this->public_report_file_url($log['files']['video'], array('webm', 'mp4', 'mov')) : '';
		$blocks = array(
			array(
				'type' => 'header',
				'text' => array(
					'type' => 'plain_text',
					'text' => $this->slack_text('網站問題回報', 150),
					'emoji' => true,
				),
			),
			array(
				'type' => 'section',
				'text' => array(
					'type' => 'mrkdwn',
					'text' => $this->slack_mrkdwn('*使用者描述*' . "\n" . $message, 3000),
				),
			),
		);
		foreach (array_chunk($this->slack_fields($trace_id, $log), 10) as $field_chunk) {
			if (!empty($field_chunk)) {
				$blocks[] = array(
					'type' => 'section',
					'fields' => $field_chunk,
				);
			}
		}
		$actions = array();
		if ($page_url !== '') {
			$actions[] = $this->slack_button('開啟回報頁面', $page_url, 'mxp_feedback_open_page');
		}
		if ($log_url !== '') {
			$actions[] = $this->slack_button('開啟 Log', $log_url, 'mxp_feedback_open_log');
		}
		if ($video_url !== '') {
			$actions[] = $this->slack_button('開啟錄影', $video_url, 'mxp_feedback_open_video');
		}
		if (!empty($actions)) {
			$blocks[] = array(
				'type' => 'actions',
				'elements' => array_slice($actions, 0, 5),
			);
		}
		$blocks[] = array(
			'type' => 'context',
			'elements' => array(array(
				'type' => 'mrkdwn',
				'text' => $this->slack_mrkdwn('MXP Feedback Reporter ' . self::VERSION . ' · 檔案保存在 WordPress 本機 log；Slack incoming webhook 以文字連結提供檔案入口，不使用 image block。', 300),
			)),
		);
		return array(
			'text' => $this->slack_text('網站問題回報 ' . $trace_id . '：' . $message, 3000),
			'mrkdwn' => true,
			'blocks' => $blocks,
		);
	}

	private function slack_fields($trace_id, $log) {
		$context = isset($log['client']['context']) && is_array($log['client']['context']) ? $log['client']['context'] : array();
		$console_errors = isset($context['consoleerrors']) && is_array($context['consoleerrors']) ? $context['consoleerrors'] : array();
		if (empty($console_errors) && isset($context['consoleErrors']) && is_array($context['consoleErrors'])) {
			$console_errors = $context['consoleErrors'];
		}
		$client_bits = array(
			'Viewport: ' . $log['client']['viewport'],
			'Screen: ' . $log['client']['screen'],
			'DPR: ' . $log['client']['device_pixel_ratio'],
		);
		if (!empty($context['language'])) {
			$client_bits[] = 'Lang: ' . $context['language'];
		}
		if (!empty($context['timezone'])) {
			$client_bits[] = 'TZ: ' . $context['timezone'];
		}
		$request_bits = array(
			'IP: ' . $log['request']['ip'],
			'Referer: ' . ($log['request']['referer'] ?: '-'),
			'UA: ' . $log['request']['user_agent'],
		);
		$seo_bits = $this->seo_context_lines(isset($context['seo']) && is_array($context['seo']) ? $context['seo'] : array());
		$screenshot_value = !empty($log['files']['screenshot']) ? ($this->public_report_file_url($log['files']['screenshot'], array('png', 'jpg', 'jpeg', 'webp')) ?: $log['files']['screenshot']) : '-';
		$video_value = !empty($log['files']['video']) ? ($this->public_report_file_url($log['files']['video'], array('webm', 'mp4', 'mov')) ?: $log['files']['video']) : '-';
		return array(
			$this->slack_field('Trace ID', $trace_id),
			$this->slack_field('頁面', trim((string) $log['page_title']) !== '' ? $log['page_title'] . "\n" . $log['page_url'] : $log['page_url']),
			$this->slack_field('站台', isset($log['site_url']) ? $log['site_url'] : home_url('/')),
			$this->slack_field('回報者', $log['user']['login'] . ' (#' . $log['user']['id'] . ')' . "\n" . $log['user']['email']),
			$this->slack_field('角色', implode(', ', $log['user']['roles'])),
			$this->slack_field('裝置/畫面', implode("\n", $client_bits)),
			$this->slack_field('請求資訊', implode("\n", $request_bits)),
			$this->slack_field('SEO', empty($seo_bits) ? '-' : implode("\n", $seo_bits)),
			$this->slack_field('Console errors', empty($console_errors) ? '-' : implode("\n", array_slice(array_map('strval', $console_errors), -5))),
			$this->slack_field('Log', $this->log_admin_url($log) ?: (isset($log['files']['log']) ? $log['files']['log'] : '-')),
			$this->slack_field('Screenshot', $screenshot_value),
			$this->slack_field('Video', $video_value),
		);
	}

	private function slack_field($label, $value) {
		$value = trim((string) $value);
		return array(
			'type' => 'mrkdwn',
			'text' => $this->slack_mrkdwn('*' . $label . "*\n" . ($value === '' ? '-' : $value), 2000),
		);
	}

	private function slack_button($label, $url, $action_id) {
		return array(
			'type' => 'button',
			'text' => array(
				'type' => 'plain_text',
				'text' => $this->slack_text($label, 75),
				'emoji' => true,
			),
			'url' => esc_url_raw($url),
			'action_id' => sanitize_key($action_id),
		);
	}

	private function slack_mrkdwn($value, $limit) {
		$value = $this->slack_text($value, $limit);
		$value = str_replace('@', '@' . html_entity_decode('&#8203;', ENT_NOQUOTES, 'UTF-8'), $value);
		return str_replace(array('&', '<', '>'), array('&amp;', '&lt;', '&gt;'), $value);
	}

	private function slack_text($value, $limit) {
		$value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value);
		return $this->discord_trim($value, $limit);
	}

	private function message_url($url) {
		$url = esc_url_raw((string) $url);
		return preg_match('#^https?://#i', $url) ? $url : '';
	}

	private function log_admin_url($log, $anchor = '') {
		if (!isset($log['files']['log'])) {
			return '';
		}
		$relative = $this->sanitize_relative_path($log['files']['log']);
		if ($relative === '') {
			return '';
		}
		$url = add_query_arg(array(
			'page' => 'mxp-feedback-reporter-logs',
			'log' => $relative,
		), admin_url('tools.php'));
		$anchor = sanitize_key((string) $anchor);
		return $anchor === '' ? $url : $url . '#' . $anchor;
	}

	private function public_report_file_url($relative, $allowed_extensions) {
		$relative = $this->sanitize_report_relative_file($relative, $allowed_extensions);
		if ($relative === '' || $this->absolute_report_file_path($relative, $allowed_extensions) === '') {
			return '';
		}
		if (trim((string) MDT_FEEDBACK_REPORTER_LOG_DIR) !== '') {
			return '';
		}
		$uploads = wp_upload_dir(null, false);
		if (empty($uploads['baseurl'])) {
			return '';
		}
		return esc_url_raw(trailingslashit($uploads['baseurl']) . 'mxp-dev-tools/feedback-reporter/' . ltrim($relative, '/'));
	}

	private function discord_content($message, $trace_id, $log) {
		$page_url = $this->message_url(isset($log['page_url']) ? $log['page_url'] : '');
		$content = "🧭 **網站問題回報** `" . $trace_id . "`\n" . $this->discord_trim($message, 900) . ($page_url !== '' ? "\n\n<" . $page_url . ">" : '');
		return $this->discord_trim($content, 1900);
	}

	private function discord_description($message) {
		return $this->discord_trim("**使用者描述**\n" . $message, 1800);
	}

	private function discord_embed_fields($trace_id, $log) {
		$context = isset($log['client']['context']) && is_array($log['client']['context']) ? $log['client']['context'] : array();
		$console_errors = isset($context['consoleerrors']) && is_array($context['consoleerrors']) ? $context['consoleerrors'] : array();
		if (empty($console_errors) && isset($context['consoleErrors']) && is_array($context['consoleErrors'])) {
			$console_errors = $context['consoleErrors'];
		}
		$client_bits = array(
			'Viewport: ' . $log['client']['viewport'],
			'Screen: ' . $log['client']['screen'],
			'DPR: ' . $log['client']['device_pixel_ratio'],
		);
		if (!empty($context['language'])) {
			$client_bits[] = 'Lang: ' . $context['language'];
		}
		if (!empty($context['timezone'])) {
			$client_bits[] = 'TZ: ' . $context['timezone'];
		}
		$seo_bits = $this->seo_context_lines(isset($context['seo']) && is_array($context['seo']) ? $context['seo'] : array());
		$request_bits = array(
			'IP: ' . $log['request']['ip'],
			'Referer: ' . ($log['request']['referer'] ?: '-'),
			'UA: ' . $log['request']['user_agent'],
		);
		$fields = array(
			array('name' => '頁面', 'value' => $this->discord_field_value($log['page_title'] . "\n" . $log['page_url']), 'inline' => false),
			array('name' => 'SEO', 'value' => $this->discord_field_value(empty($seo_bits) ? '-' : implode("\n", $seo_bits)), 'inline' => false),
			array('name' => '站台', 'value' => $this->discord_field_value($log['site_url']), 'inline' => true),
			array('name' => '回報者', 'value' => $this->discord_field_value($log['user']['login'] . ' (#' . $log['user']['id'] . ")\n" . $log['user']['email']), 'inline' => true),
			array('name' => '角色', 'value' => $this->discord_field_value(implode(', ', $log['user']['roles'])), 'inline' => true),
			array('name' => '裝置/畫面', 'value' => $this->discord_field_value(implode("\n", $client_bits)), 'inline' => true),
			array('name' => '請求資訊', 'value' => $this->discord_field_value(implode("\n", $request_bits)), 'inline' => false),
			array('name' => 'Console errors', 'value' => $this->discord_field_value(empty($console_errors) ? '-' : implode("\n", array_slice(array_map('strval', $console_errors), -5))), 'inline' => false),
			array('name' => 'Trace ID', 'value' => $this->discord_field_value($trace_id), 'inline' => true),
			array('name' => 'Log', 'value' => $this->discord_field_value($this->log_admin_url($log) ?: $log['files']['log']), 'inline' => false),
		);
		if (!empty($log['files']['video'])) {
			$fields[] = array('name' => 'Video', 'value' => $this->discord_field_value($this->public_report_file_url($log['files']['video'], array('webm', 'mp4', 'mov')) ?: $log['files']['video']), 'inline' => false);
		}
		return $this->discord_budget_fields($fields, 3800);
	}

	private function seo_context_lines($seo) {
		$mapping = array(
			'documenttitle' => 'Title',
			'metatitle' => 'Meta title',
			'description' => 'Description',
			'robots' => 'Robots',
			'canonical' => 'Canonical',
			'ogtitle' => 'OG title',
			'ogdescription' => 'OG desc',
			'ogurl' => 'OG URL',
			'ogtype' => 'OG type',
			'ogimage' => 'OG image',
			'twittercard' => 'Twitter card',
			'twittertitle' => 'Twitter title',
			'twitterdescription' => 'Twitter desc',
			'twitterimage' => 'Twitter image',
		);
		$lines = array();
		foreach ($mapping as $key => $label) {
			if (!empty($seo[$key])) {
				$lines[] = $label . ': ' . $seo[$key];
			}
		}
		if (!empty($seo['h1']) && is_array($seo['h1'])) {
			$lines[] = 'H1: ' . implode(' | ', array_slice(array_map('strval', $seo['h1']), 0, 5));
		}
		if (!empty($seo['jsonldtypes']) && is_array($seo['jsonldtypes'])) {
			$lines[] = 'JSON-LD: ' . implode(', ', array_slice(array_map('strval', $seo['jsonldtypes']), 0, 10));
		}
		return $lines;
	}

	private function discord_budget_fields($fields, $budget) {
		$output = array();
		$remaining = max(0, (int) $budget);
		foreach ($fields as $field) {
			if (count($output) >= 25 || $remaining <= 0) {
				break;
			}
			$name = $this->discord_trim(isset($field['name']) ? $field['name'] : '-', 256);
			$name_length = $this->discord_length($name);
			$remaining -= $name_length;
			if ($remaining <= 0) {
				break;
			}
			$value_limit = min(1000, $remaining);
			$value = $this->discord_trim(isset($field['value']) ? $field['value'] : '-', $value_limit);
			$value_length = $this->discord_length($value);
			$remaining -= $value_length;
			$output[] = array(
				'name' => $name,
				'value' => $value === '' ? '-' : $value,
				'inline' => !empty($field['inline']),
			);
		}
		return $output;
	}

	private function discord_field_value($value) {
		return $this->discord_trim(trim((string) $value) === '' ? '-' : (string) $value, 1000);
	}

	private function discord_trim($value, $limit) {
		$value = (string) $value;
		$limit = (int) $limit;
		if ($limit <= 0) {
			return '';
		}
		if ($limit === 1) {
			return $this->discord_length($value) > 1 ? '…' : $value;
		}
		if (function_exists('mb_strlen') && function_exists('mb_substr')) {
			return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1) . '…' : $value;
		}
		return strlen($value) > $limit ? substr($value, 0, $limit - 1) . '…' : $value;
	}

	private function discord_length($value) {
		$value = (string) $value;
		return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
	}

	private function image_content_type($filename) {
		$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		if ($extension === 'jpg' || $extension === 'jpeg') {
			return 'image/jpeg';
		}
		if ($extension === 'webp') {
			return 'image/webp';
		}
		return 'image/png';
	}

	private function video_content_type($filename) {
		$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		if ($extension === 'mp4') {
			return 'video/mp4';
		}
		if ($extension === 'mov') {
			return 'video/quicktime';
		}
		return 'video/webm';
	}

	public function validate_webhook_url($url) {
		$url = trim((string) $url);
		$override = apply_filters('mxp_feedback_reporter_validate_webhook_url', null, $url);
		if ($override !== null) {
			return $override === true ? true : $override;
		}
		$parts = wp_parse_url($url);
		$scheme = is_array($parts) && !empty($parts['scheme']) ? strtolower($parts['scheme']) : '';
		$require_https = (bool) MDT_FEEDBACK_REPORTER_WEBHOOK_REQUIRE_HTTPS;
		if (!is_array($parts) || empty($parts['host']) || ($require_https && $scheme !== 'https') || (!$require_https && !in_array($scheme, array('http', 'https'), true))) {
			return new \WP_Error('bad_webhook_url', $require_https ? 'Webhook URL 必須是 https。' : 'Webhook URL 必須是 http 或 https。');
		}
		$host = $parts['host'];
		$ips = $this->resolve_host_ips($host);
		if (empty($ips)) {
			return new \WP_Error('webhook_dns_failed', 'Webhook host 無法解析。');
		}
		foreach ($ips as $ip) {
			if (!$this->public_ip_allowed($ip)) {
				return new \WP_Error('webhook_private_ip', 'Webhook 不可指向 private/reserved IP。');
			}
		}
		return true;
	}

	private function resolve_host_ips($host) {
		$ips = array();
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return array($host);
		}
		$v4 = function_exists('gethostbynamel') ? @gethostbynamel($host) : array();
		if (is_array($v4)) {
			$ips = array_merge($ips, $v4);
		}
		if (function_exists('dns_get_record')) {
			$records = @dns_get_record($host, DNS_AAAA);
			if (is_array($records)) {
				foreach ($records as $record) {
					if (!empty($record['ipv6'])) {
						$ips[] = $record['ipv6'];
					}
				}
			}
		}
		return array_values(array_unique($ips));
	}

	private function public_ip_allowed($ip) {
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
		}
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
		}
		return false;
	}

	private function current_log_report_dir() {
		$base = $this->ensure_log_base_dir();
		if (is_wp_error($base)) {
			return $base;
		}
		$storage_id = $this->generate_storage_id();
		$relative = gmdate('Y/m') . '/' . $storage_id;
		$absolute = trailingslashit($base['absolute']) . $relative;
		if (!wp_mkdir_p($absolute)) {
			return new \WP_Error('log_dir_failed', '無法建立回報紀錄目錄。');
		}
		@chmod($absolute, 0750);
		return array('absolute' => $absolute, 'relative' => $relative, 'storage_id' => $storage_id);
	}

	private function ensure_log_base_dir() {
		$dir = $this->log_base_dir();
		if (!wp_mkdir_p($dir)) {
			return new \WP_Error('log_dir_failed', '無法建立回報紀錄目錄。');
		}
		$index = trailingslashit($dir) . 'index.html';
		if (!file_exists($index)) {
			@file_put_contents($index, '');
		}
		$htaccess = trailingslashit($dir) . '.htaccess';
		$rules = "Options -Indexes\n<FilesMatch \"\\.json$\">\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n</FilesMatch>\n<FilesMatch \"\\.(png|jpe?g|webp|webm|mp4|mov)$\">\n<IfModule mod_authz_core.c>\nRequire all granted\n</IfModule>\n<IfModule !mod_authz_core.c>\nAllow from all\n</IfModule>\n</FilesMatch>\n";
		if (!file_exists($htaccess) || @file_get_contents($htaccess) !== $rules) {
			if (@file_put_contents($htaccess, $rules) === false) {
				$this->protection_warning = '.htaccess write failed; configure web server access rules for feedback logs.';
			}
		}
		return array('absolute' => $dir);
	}

	private function log_base_dir() {
		$custom = trim((string) MDT_FEEDBACK_REPORTER_LOG_DIR);
		if ($custom !== '') {
			return untrailingslashit($custom);
		}
		$uploads = wp_upload_dir(null, false);
		return trailingslashit($uploads['basedir']) . 'mxp-dev-tools/feedback-reporter';
	}

	private function write_json_log($log_absolute, $log) {
		$dir = dirname($log_absolute);
		if (!is_dir($dir) && !wp_mkdir_p($dir)) {
			return false;
		}
		$result = @file_put_contents($log_absolute, wp_json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		if ($result !== false) {
			@chmod($log_absolute, 0640);
		}
		return $result !== false;
	}

	public function cleanup_logs() {
		$base = $this->ensure_log_base_dir();
		if (is_wp_error($base)) {
			return false;
		}
		$files = $this->list_log_files($base['absolute']);
		$now = time();
		$retention = max(0, (int) MDT_FEEDBACK_REPORTER_LOG_RETENTION_DAYS) * DAY_IN_SECONDS;
		foreach ($files as $file) {
			if ($retention > 0 && filemtime($file) < ($now - $retention)) {
				@unlink($file);
			}
		}
		$files = $this->list_log_files($base['absolute']);
		$max = max(0, (int) MDT_FEEDBACK_REPORTER_MAX_LOG_FILES);
		if ($max > 0 && count($files) > $max) {
			usort($files, function($a, $b) {
				return filemtime($a) <=> filemtime($b);
			});
			$delete = array_slice($files, 0, count($files) - $max);
			foreach ($delete as $file) {
				@unlink($file);
			}
		}
		$this->remove_empty_dirs($base['absolute']);
		return true;
	}

	private function list_log_files($base) {
		$files = array();
		if (!is_dir($base)) {
			return $files;
		}
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if (!$file->isFile()) {
				continue;
			}
			$ext = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
			if (in_array($ext, array('json', 'png', 'jpg', 'jpeg', 'webp', 'webm', 'mp4', 'mov'), true)) {
				$files[] = $file->getPathname();
			}
		}
		return $files;
	}

	private function remove_empty_dirs($base) {
		if (!is_dir($base)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($iterator as $file) {
			if ($file->isDir()) {
				@rmdir($file->getPathname());
			}
		}
	}

	private function list_report_logs($base) {
		$items = array();
		foreach ($this->list_log_files($base) as $file) {
			if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'json') {
				continue;
			}
			$data = $this->read_json_file($file);
			if (!is_array($data)) {
				continue;
			}
			$items[] = array(
				'absolute' => $file,
				'relative' => $this->relative_log_path($base, $file),
				'data' => $data,
				'mtime' => filemtime($file),
				'size' => filesize($file),
			);
		}
		usort($items, function($a, $b) {
			return $b['mtime'] <=> $a['mtime'];
		});
		return $items;
	}

	private function read_json_file($file) {
		if (!is_file($file) || !is_readable($file)) {
			return null;
		}
		$contents = file_get_contents($file);
		if ($contents === false) {
			return null;
		}
		$data = json_decode($contents, true);
		return is_array($data) ? $data : null;
	}

	private function relative_log_path($base, $file) {
		$base = trailingslashit(wp_normalize_path($base));
		$file = wp_normalize_path($file);
		return ltrim(str_replace($base, '', $file), '/');
	}

	private function sanitize_relative_path($relative) {
		$relative = wp_normalize_path(sanitize_text_field((string) $relative));
		$relative = ltrim($relative, '/');
		if ($relative === '' || strpos($relative, '..') !== false || !preg_match('/\.json$/i', $relative)) {
			return '';
		}
		return $relative;
	}

	private function absolute_log_path($relative) {
		$relative = $this->sanitize_relative_path($relative);
		if ($relative === '') {
			return '';
		}
		$base = $this->ensure_log_base_dir();
		if (is_wp_error($base)) {
			return '';
		}
		$base_real = realpath($base['absolute']);
		$target = trailingslashit($base['absolute']) . $relative;
		$target_real = realpath($target);
		if (!$base_real || !$target_real || strpos(wp_normalize_path($target_real), trailingslashit(wp_normalize_path($base_real))) !== 0 || !is_file($target_real)) {
			return '';
		}
		return $target_real;
	}

	private function sanitize_report_relative_file($relative, $allowed_extensions) {
		$relative = wp_normalize_path(sanitize_text_field((string) $relative));
		$relative = ltrim($relative, '/');
		$extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
		if ($relative === '' || strpos($relative, '..') !== false || !in_array($extension, $allowed_extensions, true)) {
			return '';
		}
		return $relative;
	}

	private function absolute_report_file_path($relative, $allowed_extensions) {
		$relative = $this->sanitize_report_relative_file($relative, $allowed_extensions);
		if ($relative === '') {
			return '';
		}
		$base = $this->ensure_log_base_dir();
		if (is_wp_error($base)) {
			return '';
		}
		$base_real = realpath($base['absolute']);
		$target = trailingslashit($base['absolute']) . $relative;
		$target_real = realpath($target);
		if (!$base_real || !$target_real || strpos(wp_normalize_path($target_real), trailingslashit(wp_normalize_path($base_real))) !== 0 || !is_file($target_real)) {
			return '';
		}
		return $target_real;
	}

	private function resend_report_for_log($relative) {
		$log_absolute = $this->absolute_log_path($relative);
		if ($log_absolute === '') {
			return new \WP_Error('missing_log', '找不到指定的 log 檔案。');
		}
		$log = $this->read_json_file($log_absolute);
		if (!is_array($log)) {
			return new \WP_Error('bad_log', '指定的 log 不是有效 JSON。');
		}
		$screenshot_relative = isset($log['files']['screenshot']) ? (string) $log['files']['screenshot'] : '';
		$screenshot_absolute = $this->absolute_report_file_path($screenshot_relative, array('png', 'jpg', 'jpeg', 'webp'));
		if ($screenshot_absolute === '') {
			return new \WP_Error('missing_screenshot', '找不到此回報的截圖檔案。');
		}
		$webhook_url = $this->configured_webhook_url();
		if ($webhook_url === '') {
			return new \WP_Error('missing_webhook_url', '尚未設定 MDT_FEEDBACK_REPORTER_WEBHOOK_URL。');
		}
		$webhook_validation = $this->validate_webhook_url($webhook_url);
		if (is_wp_error($webhook_validation)) {
			return $webhook_validation;
		}
		$trace_id = isset($log['trace_id']) ? (string) $log['trace_id'] : $this->generate_trace_id();
		$message = isset($log['message']) ? (string) $log['message'] : '';
		$result = $this->send_webhook($trace_id, $message, $screenshot_absolute, null, $log);
		$log['webhook'] = $result;
		$resends = isset($log['webhook_resends']) && is_array($log['webhook_resends']) ? $log['webhook_resends'] : array();
		$resends[] = array(
			'resent_at' => gmdate('c'),
			'user_id' => get_current_user_id(),
			'result' => $result,
		);
		$log['webhook_resends'] = array_slice($resends, -20);
		$this->write_json_log($log_absolute, $log);
		return $result;
	}

	private function delete_report_for_log($relative) {
		$absolute = $this->absolute_log_path($relative);
		if ($absolute === '') {
			return false;
		}
		$dir = dirname($absolute);
		$base = $this->ensure_log_base_dir();
		if (is_wp_error($base)) {
			return false;
		}
		$base_real = realpath($base['absolute']);
		$dir_real = realpath($dir);
		if (!$base_real || !$dir_real || $dir_real === $base_real || strpos(wp_normalize_path($dir_real), trailingslashit(wp_normalize_path($base_real))) !== 0) {
			return false;
		}
		$this->delete_dir($dir_real);
		return !file_exists($absolute);
	}


	private function webhook_pending_result($webhook_url) {
		$webhook_url = trim((string) $webhook_url);
		return array(
			'url_host' => $webhook_url === '' ? '' : wp_parse_url($webhook_url, PHP_URL_HOST),
			'format' => $webhook_url === '' ? 'none' : $this->webhook_format($webhook_url),
			'status_code' => null,
			'success' => false,
			'error' => null,
			'duration_ms' => null,
			'skipped' => false,
		);
	}

	private function webhook_skipped_result($message) {
		$result = $this->webhook_pending_result('');
		$result['skipped'] = true;
		$result['error'] = (string) $message;
		return $result;
	}

	private function log_webhook_format($webhook) {
		if (!is_array($webhook) || empty($webhook['format'])) {
			$host = is_array($webhook) && !empty($webhook['url_host']) ? strtolower((string) $webhook['url_host']) : '';
			if ($host !== '') {
				if (in_array($host, array('discord.com', 'www.discord.com', 'discordapp.com', 'www.discordapp.com'), true)) {
					return 'discord';
				}
				if (in_array($host, array('hooks.slack.com', 'hooks.slack-gov.com'), true)) {
					return 'slack';
				}
				return 'generic';
			}
			return $this->configured_webhook_url() === '' ? 'none' : $this->webhook_format();
		}
		return (string) $webhook['format'];
	}

	private function webhook_format_label($format) {
		$labels = array(
			'discord' => 'Discord',
			'slack' => 'Slack',
			'generic' => 'Generic',
			'none' => '未設定',
		);
		return isset($labels[$format]) ? $labels[$format] : 'Generic';
	}
	private function webhook_status_badge($webhook) {
		if (!is_array($webhook) || empty($webhook)) {
			return '<span class="mxp-feedback-webhook-badge is-pending">尚未送出</span>';
		}
		if (!empty($webhook['skipped'])) {
			return '<span class="mxp-feedback-webhook-badge is-skipped">未設定</span>';
		}
		if (!empty($webhook['success'])) {
			return '<span class="mxp-feedback-webhook-badge is-success">成功</span>';
		}
		return '<span class="mxp-feedback-webhook-badge is-failed">失敗</span>';
	}

	private function webhook_status_text($webhook) {
		if (!is_array($webhook) || empty($webhook)) {
			return '尚未送出';
		}
		$text = !empty($webhook['skipped']) ? '未設定 webhook' : (!empty($webhook['success']) ? '成功' : '失敗');
		if (isset($webhook['status_code']) && $webhook['status_code'] !== null) {
			$text .= ' / HTTP ' . (int) $webhook['status_code'];
		}
		if (!empty($webhook['error'])) {
			$text .= ' / ' . $this->short_text($webhook['error'], 80);
		}
		if (!empty($webhook['duration_ms'])) {
			$text .= ' / ' . (int) $webhook['duration_ms'] . 'ms';
		}
		return $text;
	}

	private function render_admin_notice() {
		$notice = isset($_GET['mxp_feedback_notice']) ? sanitize_key(wp_unslash($_GET['mxp_feedback_notice'])) : '';
		if ($notice === 'deleted') {
			echo '<div class="notice notice-success is-dismissible"><p>已刪除回報 log 與附件。</p></div>';
		} elseif ($notice === 'delete_failed') {
			echo '<div class="notice notice-error is-dismissible"><p>刪除失敗，找不到檔案或權限不足。</p></div>';
		} elseif ($notice === 'resent') {
			echo '<div class="notice notice-success is-dismissible"><p>已成功補送 webhook，log 已更新最新送出狀態。</p></div>';
		} elseif ($notice === 'resend_failed') {
			echo '<div class="notice notice-error is-dismissible"><p>補送 webhook 失敗，請檢查 webhook 設定、截圖檔案與 log 內容。</p></div>';
		}
	}

	private function short_text($value, $limit) {
		$value = trim((string) $value);
		if (function_exists('mb_strlen') && function_exists('mb_substr')) {
			return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1) . '…' : $value;
		}
		return strlen($value) > $limit ? substr($value, 0, $limit - 1) . '…' : $value;
	}

	private function format_bytes($bytes) {
		$bytes = max(0, (int) $bytes);
		if ($bytes >= 1048576) {
			return round($bytes / 1048576, 2) . ' MB';
		}
		if ($bytes >= 1024) {
			return round($bytes / 1024, 1) . ' KB';
		}
		return $bytes . ' B';
	}

	public function activated() {
		$this->ensure_log_base_dir();
		if (MDT_FEEDBACK_REPORTER_CLEANUP_CRON && !wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
		}
		$this->add_main_plugin_auto_update();
	}

	public function deactivated() {
		wp_clear_scheduled_hook(self::CRON_HOOK);
	}

	public static function uninstalled() {
		if (defined('MDT_FEEDBACK_REPORTER_DELETE_LOGS_ON_UNINSTALL') && MDT_FEEDBACK_REPORTER_DELETE_LOGS_ON_UNINSTALL) {
			$instance = new self();
			$base = $instance->log_base_dir();
			$instance->delete_dir($base);
		}
	}

	private function add_main_plugin_auto_update() {
		$asset = 'mxp-dev-tools/index.php';
		$option = 'auto_update_plugins';
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all_items = apply_filters('all_plugins', get_plugins());
		if (array_key_exists($asset, $all_items)) {
			$auto_updates = (array) get_site_option($option, array());
			$auto_updates[] = $asset;
			$auto_updates = array_unique($auto_updates);
			update_site_option($option, $auto_updates);
		}
	}

	private function delete_dir($dir) {
		if (!is_dir($dir)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($iterator as $file) {
			$file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
		}
		@rmdir($dir);
	}

	private function decode_client_context($json) {
		$data = json_decode($json, true);
		if (!is_array($data)) {
			return array();
		}
		return $this->sanitize_deep($data);
	}

	private function sanitize_deep($value) {
		if (is_array($value)) {
			$clean = array();
			foreach ($value as $key => $item) {
				$clean[sanitize_key((string) $key)] = $this->sanitize_deep($item);
			}
			return $clean;
		}
		return is_scalar($value) ? sanitize_text_field((string) $value) : '';
	}

	private function rest_error($code, $message, $status, $extra = array()) {
		return new \WP_Error($code, $message, array_merge(array('status' => $status), $extra));
	}

	private function generate_trace_id() {
		return 'mxp_fb_' . gmdate('Ymd_His') . '_' . wp_generate_password(8, false, false);
	}

	private function generate_storage_id() {
		return 'rpt_' . gmdate('Ymd_His') . '_' . strtolower(wp_generate_password(32, false, false));
	}

	private function get_request_ip() {
		$remote_addr = $this->normalize_ip($this->server_value('REMOTE_ADDR'));
		if ($remote_addr === '') {
			return '';
		}
		if (!defined('MDT_FEEDBACK_REPORTER_TRUST_PROXY_HEADERS') || !MDT_FEEDBACK_REPORTER_TRUST_PROXY_HEADERS) {
			return $remote_addr;
		}
		if (!$this->ip_in_cidrs($remote_addr, $this->trusted_proxy_cidrs())) {
			return $remote_addr;
		}
		$client_ip = $this->trusted_proxy_client_ip();
		return $client_ip !== '' ? $client_ip : $remote_addr;
	}

	private function trusted_proxy_client_ip() {
		$cloudflare_ip = $this->normalize_forwarded_ip_value($this->server_value('HTTP_CF_CONNECTING_IP'));
		if ($cloudflare_ip !== '') {
			if ($this->ip_in_cidrs($cloudflare_ip, array('240.0.0.0/4'))) {
				$cloudflare_ipv6 = $this->normalize_forwarded_ip_value($this->server_value('HTTP_CF_CONNECTING_IPV6'));
				if ($cloudflare_ipv6 !== '') {
					return $cloudflare_ipv6;
				}
			}
			return $cloudflare_ip;
		}

		foreach (array('HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP') as $header) {
			$ip = $this->normalize_forwarded_ip_value($this->server_value($header));
			if ($ip !== '') {
				return $ip;
			}
		}

		$ip = $this->select_forwarded_client_ip($this->forwarded_for_ips($this->server_value('HTTP_FORWARDED')));
		if ($ip !== '') {
			return $ip;
		}

		return $this->select_forwarded_client_ip($this->ip_list_header($this->server_value('HTTP_X_FORWARDED_FOR')));
	}

	private function trusted_proxy_cidrs() {
		$fallback_cidrs = $this->normalize_cidr_list($this->constant_array('MDT_FEEDBACK_REPORTER_TRUSTED_PROXY_CIDRS'));
		$additional_cidrs = array_merge(
			$this->normalize_cidr_list($this->constant_array('MDT_FEEDBACK_REPORTER_ADDITIONAL_TRUSTED_PROXY_CIDRS')),
			array_values(array_diff($fallback_cidrs, $this->default_cloudflare_proxy_cidrs()))
		);
		$cidrs = array_merge($this->cloudflare_trusted_proxy_cidrs($fallback_cidrs), $additional_cidrs);
		if (function_exists('apply_filters')) {
			$cidrs = apply_filters('mxp_feedback_reporter_trusted_proxy_cidrs', $cidrs, $fallback_cidrs, $additional_cidrs);
		}
		return $this->normalize_cidr_list(is_array($cidrs) ? $cidrs : array_merge($fallback_cidrs, $additional_cidrs));
	}

	private function default_cloudflare_proxy_cidrs() {
		return $this->normalize_cidr_list(array(
			'173.245.48.0/20',
			'103.21.244.0/22',
			'103.22.200.0/22',
			'103.31.4.0/22',
			'141.101.64.0/18',
			'108.162.192.0/18',
			'190.93.240.0/20',
			'188.114.96.0/20',
			'197.234.240.0/22',
			'198.41.128.0/17',
			'162.158.0.0/15',
			'104.16.0.0/13',
			'104.24.0.0/14',
			'172.64.0.0/13',
			'131.0.72.0/22',
			'2400:cb00::/32',
			'2606:4700::/32',
			'2803:f800::/32',
			'2405:b500::/32',
			'2405:8100::/32',
			'2a06:98c0::/29',
			'2c0f:f248::/32',
		));
	}

	private function cloudflare_trusted_proxy_cidrs($fallback_cidrs) {
		if (!defined('MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_AUTO_UPDATE') || !MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_AUTO_UPDATE) {
			return $fallback_cidrs;
		}
		$cached = get_transient('mxp_feedback_cloudflare_proxy_cidrs');
		if (is_array($cached)) {
			$cached = $this->normalize_cidr_list($cached);
			if (!empty($cached)) {
				return $cached;
			}
		}
		$fetched = $this->fetch_cloudflare_proxy_cidrs();
		if (!empty($fetched)) {
			set_transient('mxp_feedback_cloudflare_proxy_cidrs', $fetched, max(300, (int) MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_CACHE_TTL));
			return $fetched;
		}
		if (!empty($fallback_cidrs)) {
			set_transient('mxp_feedback_cloudflare_proxy_cidrs', $fallback_cidrs, min(3600, max(300, (int) MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_CACHE_TTL)));
		}
		return $fallback_cidrs;
	}

	private function fetch_cloudflare_proxy_cidrs() {
		$cidrs = array();
		$http_get = function_exists('wp_safe_remote_get') ? 'wp_safe_remote_get' : 'wp_remote_get';
		foreach (array((string) MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_V4_URL, (string) MDT_FEEDBACK_REPORTER_CLOUDFLARE_IPS_V6_URL) as $url) {
			$response = $http_get($url, array(
				'timeout' => 3,
				'redirection' => 2,
				'reject_unsafe_urls' => true,
				'limit_response_size' => 8192,
			));
			if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
				return array();
			}
			$body = (string) wp_remote_retrieve_body($response);
			if (strlen($body) > 8192) {
				return array();
			}
			$lines = preg_split('/\r\n|\r|\n/', $body);
			if (count($lines) > 100) {
				return array();
			}
			foreach ($lines as $line) {
				$line = trim($line);
				if ($line !== '') {
					$cidrs[] = $line;
				}
			}
		}
		return $this->normalize_cidr_list($cidrs);
	}

	private function normalize_cidr_list($cidrs) {
		$clean = array();
		foreach (is_array($cidrs) ? $cidrs : array() as $cidr) {
			$cidr = trim((string) $cidr);
			if ($cidr === '') {
				continue;
			}
			if (strpos($cidr, '/') === false) {
				if ($this->normalize_ip($cidr) !== '') {
					$clean[] = $this->normalize_ip($cidr);
				}
				continue;
			}
			$parts = explode('/', $cidr, 2);
			$network = $this->normalize_ip($parts[0]);
			if ($network === '') {
				continue;
			}
			$packed = @inet_pton($network);
			$bits = $packed === false ? 0 : strlen($packed) * 8;
			$prefix = filter_var($parts[1], FILTER_VALIDATE_INT, array('options' => array('min_range' => 0, 'max_range' => $bits)));
			if ($prefix !== false) {
				$clean[] = $network . '/' . (int) $prefix;
			}
		}
		return array_values(array_unique($clean));
	}

	private function select_forwarded_client_ip($ips) {
		$ips = is_array($ips) ? array_values(array_filter($ips)) : array();
		if (empty($ips)) {
			return '';
		}
		$trusted_cidrs = $this->trusted_proxy_cidrs();
		for ($i = count($ips) - 1; $i >= 0; $i--) {
			if (!$this->ip_in_cidrs($ips[$i], $trusted_cidrs)) {
				return $ips[$i];
			}
		}
		return $ips[0];
	}

	private function forwarded_for_ips($header) {
		$ips = array();
		foreach (explode(',', (string) $header) as $part) {
			foreach (explode(';', $part) as $param) {
				$pieces = explode('=', $param, 2);
				if (count($pieces) !== 2 || strtolower(trim($pieces[0])) !== 'for') {
					continue;
				}
				$ip = $this->normalize_forwarded_ip_value($pieces[1]);
				if ($ip !== '') {
					$ips[] = $ip;
				}
				break;
			}
		}
		return $ips;
	}

	private function ip_list_header($header) {
		$ips = array();
		foreach (explode(',', (string) $header) as $part) {
			$ip = $this->normalize_forwarded_ip_value($part);
			if ($ip !== '') {
				$ips[] = $ip;
			}
		}
		return $ips;
	}

	private function normalize_forwarded_ip_value($value) {
		$value = trim((string) $value);
		if ($value === '') {
			return '';
		}
		if ($value[0] === '"' && substr($value, -1) === '"') {
			$value = str_replace(array('\\\\', '\\"'), array('\\', '"'), substr($value, 1, -1));
		}
		if (strpos($value, '[') === 0) {
			$end = strpos($value, ']');
			$value = $end === false ? $value : substr($value, 1, $end - 1);
		} elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $value, $matches)) {
			$value = $matches[1];
		}
		return $this->normalize_ip($value);
	}

	private function normalize_ip($ip) {
		$ip = trim((string) $ip);
		if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
			return '';
		}
		$packed = @inet_pton($ip);
		if ($packed === false) {
			return $ip;
		}
		$normalized = @inet_ntop($packed);
		return $normalized === false ? $ip : $normalized;
	}

	private function ip_in_cidrs($ip, $cidrs) {
		$ip = $this->normalize_ip($ip);
		if ($ip === '' || !is_array($cidrs)) {
			return false;
		}
		foreach ($cidrs as $cidr) {
			$cidr = trim((string) $cidr);
			if ($cidr === '') {
				continue;
			}
			if (strpos($cidr, '/') === false) {
				if ($ip === $this->normalize_ip($cidr)) {
					return true;
				}
				continue;
			}
			if ($this->ip_matches_cidr($ip, $cidr)) {
				return true;
			}
		}
		return false;
	}

	private function ip_matches_cidr($ip, $cidr) {
		$parts = explode('/', $cidr, 2);
		if (count($parts) !== 2) {
			return false;
		}
		$network = $this->normalize_ip($parts[0]);
		if ($network === '') {
			return false;
		}
		$ip_bin = @inet_pton($ip);
		$network_bin = @inet_pton($network);
		if ($ip_bin === false || $network_bin === false || strlen($ip_bin) !== strlen($network_bin)) {
			return false;
		}
		$bits = strlen($ip_bin) * 8;
		$prefix = filter_var($parts[1], FILTER_VALIDATE_INT, array('options' => array('min_range' => 0, 'max_range' => $bits)));
		if ($prefix === false) {
			return false;
		}
		$full_bytes = intdiv((int) $prefix, 8);
		$remaining_bits = (int) $prefix % 8;
		if ($full_bytes > 0 && substr($ip_bin, 0, $full_bytes) !== substr($network_bin, 0, $full_bytes)) {
			return false;
		}
		if ($remaining_bits === 0) {
			return true;
		}
		$mask = (0xff << (8 - $remaining_bits)) & 0xff;
		return (ord($ip_bin[$full_bytes]) & $mask) === (ord($network_bin[$full_bytes]) & $mask);
	}

	private function server_value($key) {
		if (!isset($_SERVER[$key])) {
			return '';
		}
		$value = wp_unslash($_SERVER[$key]);
		return is_scalar($value) ? trim((string) $value) : '';
	}

	private function button_position() {
		$position = (string) MDT_FEEDBACK_REPORTER_BUTTON_POSITION;
		return in_array($position, array('bottom-right', 'bottom-left'), true) ? $position : 'bottom-right';
	}

	private function admin_button_mode() {
		$mode = (string) MDT_FEEDBACK_REPORTER_ADMIN_BUTTON_MODE;
		return in_array($mode, array('subtle-tab', 'compact-pill'), true) ? $mode : 'subtle-tab';
	}

	private function constant_array($constant) {
		$value = defined($constant) ? constant($constant) : array();
		if (is_array($value)) {
			return $value;
		}
		if (is_string($value) && $value !== '') {
			return array_map('trim', explode(',', $value));
		}
		return array();
	}
}
