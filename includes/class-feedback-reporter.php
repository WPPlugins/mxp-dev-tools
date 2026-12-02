<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

class MDTFeedbackReporter {
	use MDTFeedbackAdmin;
	use MDTFeedbackMedia;
	use MDTFeedbackWebhook;
	use MDTFeedbackStorage;
	use MDTFeedbackRequest;
	use MDTFeedbackRest;

    const VERSION = MDTPackage::VERSION;
	const REST_NAMESPACE = MDTFeedbackProtocol::REST_NAMESPACE;
	const REST_ROUTE = MDTFeedbackProtocol::REPORT_ROUTE;
	const POW_REST_ROUTE = MDTFeedbackProtocol::POW_CHALLENGE_ROUTE;
	const CRON_HOOK = 'mxp_feedback_reporter_cleanup_cron';

	public $plugin_slug = 'mdt-feedback-reporter';
	private $plugin_file;
	private $pow;
	private $protection_warning = '';
	private $rest_permission_callback = '__return_true';

	public function __construct($plugin_file = '') {
		$this->plugin_file = $plugin_file ? $plugin_file : dirname(__DIR__) . '/mxp-feedback-reporter.php';
		$this->pow = new MDTFeedbackReporterPow();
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

	public function load_frontend_assets() {
		$this->load_assets(false);
	}

	public function load_admin_assets() {
		if (MDTAdminScreenRegistry::is_current_page('mxp-feedback-reporter-logs')) {
			enqueue_mxp_dev_tools_admin_table_styles($this->plugin_file);
			wp_enqueue_style(
				$this->plugin_slug . '-admin',
				plugin_dir_url($this->plugin_file) . 'includes/assets/css/feedback-reporter/admin.css',
				array('mxp-dev-tools-admin-tables'),
				self::VERSION
			);
		}
		$this->load_assets(true);
	}

	public function add_admin_menu() {
		MDTAdminScreenRegistry::instance()->register('feedback', array(
			'parent' => 'tools.php',
			'page_title' => 'Feedback Reporter Logs',
			'menu_title' => 'Feedback Logs',
			'capability' => 'manage_options',
			'slug' => 'mxp-feedback-reporter-logs',
			'callback' => array($this, 'render_logs_admin_page'),
			'category' => 'feedback',
			'risk' => 'change',
		));
	}

	private function load_assets($admin_context) {
		if (!$this->should_output_widget($admin_context)) {
			return;
		}

		$base_url = plugin_dir_url($this->plugin_file);
		$version = self::VERSION;

		wp_register_script($this->plugin_slug . '-snapdom', $base_url . 'includes/assets/js/feedback-reporter/vendor/snapdom.js', array(), '3.8.3', true);
		wp_register_script($this->plugin_slug . '-painterro', $base_url . 'includes/assets/js/feedback-reporter/vendor/painterro.min.js', array(), '1.2.92', true);
		wp_register_script($this->plugin_slug . '-app', $base_url . 'includes/assets/js/feedback-reporter/app.js', array($this->plugin_slug . '-snapdom', $this->plugin_slug . '-painterro', 'wp-i18n'), $version, true);
		// Capture vendor exports for the reporter, then restore every pre-existing browser global.
		$prepare_snapdom_runtime = '(function(){var runtime=window.MxpFeedbackReporterRuntime;if(!runtime||typeof runtime!=="object"){runtime={};window.MxpFeedbackReporterRuntime=runtime;}runtime.guards=runtime.guards||{};runtime.guards.snapdom={had:Object.prototype.hasOwnProperty.call(window,"snapdom"),value:window.snapdom};}());';
		$prepare_painterro_runtime = '(function(){var runtime=window.MxpFeedbackReporterRuntime;if(!runtime||typeof runtime!=="object"){runtime={};window.MxpFeedbackReporterRuntime=runtime;}runtime.guards=runtime.guards||{};runtime.guards._={had:Object.prototype.hasOwnProperty.call(window,"_"),value:window._};runtime.guards.Painterro={had:Object.prototype.hasOwnProperty.call(window,"Painterro"),value:window.Painterro};runtime.guards.painterro={had:Object.prototype.hasOwnProperty.call(window,"painterro"),value:window.painterro};}());';
		$capture_vendor_runtime = '(function(){var runtime=window.MxpFeedbackReporterRuntime;if(!runtime||typeof runtime!=="object"){return;}runtime.snapdom=typeof window.snapdom==="function"?window.snapdom:null;runtime.painterro=typeof window.Painterro==="function"?window.Painterro:(typeof window.painterro==="function"?window.painterro:null);var restore=function(name){var guard=runtime.guards&&runtime.guards[name];if(!guard){return;}if(guard.had){window[name]=guard.value;}else{try{delete window[name];}catch(err){}if(Object.prototype.hasOwnProperty.call(window,name)){window[name]=undefined;}}};restore("snapdom");restore("_");restore("Painterro");restore("painterro");delete runtime.guards;}());';
		wp_add_inline_script($this->plugin_slug . '-snapdom', $prepare_snapdom_runtime, 'before');
		wp_add_inline_script($this->plugin_slug . '-painterro', $prepare_painterro_runtime, 'before');
		wp_add_inline_script($this->plugin_slug . '-painterro', $capture_vendor_runtime);

		wp_register_style($this->plugin_slug . '-painterro', $base_url . 'includes/assets/css/feedback-reporter/vendor/painterro/css/styles.css', array(), '1.2.92');
		wp_register_style($this->plugin_slug . '-painterro-bar', $base_url . 'includes/assets/css/feedback-reporter/vendor/painterro/css/bar-styles.css', array($this->plugin_slug . '-painterro'), '1.2.92');
		wp_register_style($this->plugin_slug . '-app', $base_url . 'includes/assets/css/feedback-reporter/app.css', array($this->plugin_slug . '-painterro-bar'), $version);
		wp_set_script_translations($this->plugin_slug . '-app', 'mxp-dev-tools', dirname(__DIR__) . '/languages');
		$is_anonymous = !is_user_logged_in();

		$max_image_bytes = $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_IMAGE_BYTES) : max(1, (int) MDT_FEEDBACK_REPORTER_MAX_IMAGE_BYTES);
		$max_video_bytes = $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_BYTES) : max(1, (int) MDT_FEEDBACK_REPORTER_MAX_VIDEO_BYTES);
		$max_video_seconds = $is_anonymous ? max(1, (int) MDT_FEEDBACK_REPORTER_ANON_MAX_VIDEO_SECONDS) : max(1, (int) MDT_FEEDBACK_REPORTER_MAX_VIDEO_SECONDS);
		$video_enabled = !$is_anonymous || (bool) MDT_FEEDBACK_REPORTER_ANON_ALLOW_VIDEO;

		$config = array(
			'restUrl' => esc_url_raw(rest_url(self::REST_NAMESPACE . self::REST_ROUTE)),
			'snapdomModuleUrl' => esc_url_raw($base_url . 'includes/assets/js/feedback-reporter/vendor/snapdom.mjs?ver=3.8.3'),
			'powChallengeUrl' => esc_url_raw(rest_url(self::REST_NAMESPACE . self::POW_REST_ROUTE)),
			'powWorkerUrl' => esc_url_raw($base_url . 'includes/assets/js/honeypot/pow-worker.js?ver=' . MDTAssetVersions::HONEYPOT),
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
			'honeypotField' => (string) MDT_FEEDBACK_REPORTER_ANON_HONEYPOT_FIELD,
			'videoEnabled' => $video_enabled,
			'labels' => array(
				'button' => $admin_context ? __('Report', 'mxp-dev-tools') : __('Report an Issue', 'mxp-dev-tools'),
				'buttonAria' => $admin_context ? __('Report an issue with this admin screen', 'mxp-dev-tools') : __('Report an issue with this page', 'mxp-dev-tools'),
				'capturing' => __('Capturing the current screen. If your browser asks what to share, select the current tab to preserve your scroll position.', 'mxp-dev-tools'),
				'recording' => __('In the browser prompt, select the tab, window, or screen to record. A countdown and stop button will appear; you can also stop early using the browser\'s Stop sharing control.', 'mxp-dev-tools'),
				'captureModeTitle' => __('Choose a Report Method', 'mxp-dev-tools'),
				'captureModeHelp' => __('Use a screenshot for most issues, or record a short video to show a workflow, animation, or scrolling issue.', 'mxp-dev-tools'),
				'captureScreenshot' => __('Capture Screenshot', 'mxp-dev-tools'),
				'captureScreenshotHelp' => __('Capture the current screen, then annotate it.', 'mxp-dev-tools'),
				'recordScreen' => __('Record Video', 'mxp-dev-tools'),
				'recordScreenHelp' => __('Record up to ', 'mxp-dev-tools') . $max_video_seconds . __(' seconds; you can stop early.', 'mxp-dev-tools'),
				'recordingAttached' => __('Video attached.', 'mxp-dev-tools'),
				'recordingActive' => __('Recording', 'mxp-dev-tools'),
				'recordingRemaining' => __('Recording, time remaining:', 'mxp-dev-tools'),
				'stopRecording' => __('Stop Recording', 'mxp-dev-tools'),
				'stoppingRecording' => __('Stopping...', 'mxp-dev-tools'),
				'recorderOpened' => __('The recording controls opened in a separate window. Start and stop the recording there.', 'mxp-dev-tools'),
				'recorderTitle' => __('Recording Controls', 'mxp-dev-tools'),
				'recorderIntro' => __('The recording controls remain in this separate window. Navigating away from or refreshing the original page will not interrupt the recording.', 'mxp-dev-tools'),
				'recorderStart' => __('Choose Recording Source', 'mxp-dev-tools'),
				'recorderPreparing' => __('Preparing video...', 'mxp-dev-tools'),
				'recorderReviewTitle' => __('Review and Submit Video Report', 'mxp-dev-tools'),
				'recorderReviewHelp' => __('Describe the issue. The cover screenshot and video will be submitted together.', 'mxp-dev-tools'),
				'videoPreview' => __('Video Preview', 'mxp-dev-tools'),
				'recordingUnsupported' => __('This browser does not support screen recording.', 'mxp-dev-tools'),
				'recordingFailed' => __('Screen recording failed or was canceled.', 'mxp-dev-tools'),
				'videoTooLarge' => __('The video is too large. Record a shorter video and try again.', 'mxp-dev-tools'),
				'processing' => __('Processing...', 'mxp-dev-tools'),
				'submit' => __('Submit Report', 'mxp-dev-tools'),
				'sending' => __('Submitting...', 'mxp-dev-tools'),
				'success' => __('Submitted. Tracking code:', 'mxp-dev-tools'),
				'successTitle' => __('Report Submitted', 'mxp-dev-tools'),
				'error' => __('Submission failed. Please try again later.', 'mxp-dev-tools'),
				'reportTitle' => $admin_context ? __('Report an Admin Issue', 'mxp-dev-tools') : __('Report a Website Issue', 'mxp-dev-tools'),
				'reportHelp' => $admin_context ? __('Briefly describe the issue on this admin screen. The screenshot and annotations will be submitted together.', 'mxp-dev-tools') : __('Briefly describe the issue. The screenshot and annotations will be submitted together.', 'mxp-dev-tools'),
				'screenshotPreview' => __('Annotated Screenshot Preview', 'mxp-dev-tools'),
				'messageLabel' => __('Issue Description', 'mxp-dev-tools'),
				'required' => __('Required', 'mxp-dev-tools'),
				'placeholder' => $admin_context ? __('Example: The Save button on the product editor does not respond', 'mxp-dev-tools') : __('Example: The checkout button on mobile is covered by the bottom toolbar', 'mxp-dev-tools'),
				'retake' => __('Start Over', 'mxp-dev-tools'),
				'cancel' => __('Cancel', 'mxp-dev-tools'),
				'done' => __('Done', 'mxp-dev-tools'),
				'editorTitle' => __('Annotate Screenshot', 'mxp-dev-tools'),
				'editorHelp' => __('Choose a tool, then drag on the screenshot. If the automatic capture missed the current screen, upload an image or paste a screenshot from the clipboard instead.', 'mxp-dev-tools'),
				'rect' => __('Rectangle', 'mxp-dev-tools'),
				'arrow' => __('Arrow', 'mxp-dev-tools'),
				'brush' => __('Brush', 'mxp-dev-tools'),
				'text' => __('Text', 'mxp-dev-tools'),
				'pixelate' => __('Pixelate', 'mxp-dev-tools'),
				'undo' => __('Undo', 'mxp-dev-tools'),
				'styleColor' => __('Color', 'mxp-dev-tools'),
				'styleSize' => __('Size', 'mxp-dev-tools'),
				'sizeSmall' => __('Small', 'mxp-dev-tools'),
				'sizeMedium' => __('Medium', 'mxp-dev-tools'),
				'sizeLarge' => __('Large', 'mxp-dev-tools'),
				'reset' => __('Reset', 'mxp-dev-tools'),
				'next' => __('Next', 'mxp-dev-tools'),
				'annotationPrompt' => __('Enter annotation text', 'mxp-dev-tools'),
				'annotationDefault' => __('Issue location', 'mxp-dev-tools'),
				'confirmCancel' => __('Are you sure you want to cancel this report?', 'mxp-dev-tools'),
				'emptyMessage' => __('Please describe the issue.', 'mxp-dev-tools'),
				'unableTitle' => __('Unable to create report', 'mxp-dev-tools'),
				'retry' => __('Retry', 'mxp-dev-tools'),
				'replaceScreenshot' => __('Replace screenshot', 'mxp-dev-tools'),
				'uploadScreenshot' => __('Upload screenshot', 'mxp-dev-tools'),
				'pasteHint' => __('You can also press Ctrl/⌘+V in this window to paste an image.', 'mxp-dev-tools'),
				'replacementReady' => __('Your screenshot has been applied. You can continue annotating it.', 'mxp-dev-tools'),
				'unsupportedImage' => __('Only PNG, JPEG, or WebP images are supported.', 'mxp-dev-tools'),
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

}
