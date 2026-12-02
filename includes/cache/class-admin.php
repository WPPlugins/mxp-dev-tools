<?php
/**
 * Administrator controls and diagnostics for the Snippets page cache.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTPageCacheAdmin {
	const PAGE_SLUG = 'mdt-page-cache';

	private $cache;

	public function __construct(MDTPageCache $cache, $register_hooks = true) {
		$this->cache = $cache;
		if ($register_hooks) {
			$this->add_hooks();
		}
	}

	public function register_admin_page() {
		MDTAdminScreenRegistry::instance()->register('page_cache', array(
			'parent' => 'options-general.php',
			'page_title' => __('MXP Page Cache', 'mxp-dev-tools'),
			'menu_title' => __('MXP Page Cache', 'mxp-dev-tools'),
			'capability' => 'manage_options',
			'slug' => self::PAGE_SLUG,
			'callback' => array($this, 'render_settings_page'),
			'category' => 'performance',
			'risk' => 'change',
		));
	}

	public function enqueue_assets() {
		if (!MDTAdminScreenRegistry::is_current_page(self::PAGE_SLUG)) {
			return;
		}
		enqueue_mxp_dev_tools_admin_table_styles(dirname(__DIR__, 2) . '/mxp-snippets.php');
		wp_enqueue_style(
			'mdt-page-cache-admin',
			plugins_url('includes/assets/css/snippets/page-cache-admin.css', dirname(__DIR__, 2) . '/mxp-snippets.php'),
			array(),
			MDTPackage::VERSION
		);
	}

	public function render_settings_page() {
		$this->assert_capability();
		$diagnostics = $this->cache->diagnostics();
		$policy = $this->cache->policy();
		$purge_url = isset($_GET['purge_url']) ? esc_url_raw(wp_unslash($_GET['purge_url'])) : home_url('/');

		echo MDTAdminView::open_page(__('MXP Page Cache', 'mxp-dev-tools'), array('classes' => 'mdt-page-cache-admin'));
		echo '<p class="mdt-page-cache-admin__intro">' . esc_html__('Caches complete public HTML responses for anonymous visitors. Authenticated, personalized, unsafe, and explicitly private requests always bypass the cache.', 'mxp-dev-tools') . '</p>';
		$this->render_notice();

		echo '<section class="mdt-page-cache-admin__section">';
		echo '<h2>' . esc_html__('Runtime Status', 'mxp-dev-tools') . '</h2>';
		echo '<div class="mdt-page-cache-admin__table-wrap"><table class="widefat striped mdt-page-cache-admin__status"><tbody>';
		$this->render_status_row(__('Effective State', 'mxp-dev-tools'), $this->state_label($diagnostics), $diagnostics['active']);
		$this->render_status_row(__('Requested State', 'mxp-dev-tools'), $diagnostics['requested_enabled'] ? __('Enabled', 'mxp-dev-tools') : __('Disabled', 'mxp-dev-tools'), !$diagnostics['requested_enabled'] || $diagnostics['active']);
		$this->render_status_row(__('WordPress Cache Bootstrap', 'mxp-dev-tools'), $diagnostics['wp_cache_enabled'] ? __('Enabled', 'mxp-dev-tools') : __('Disabled', 'mxp-dev-tools'), !$diagnostics['requested_enabled'] || $diagnostics['wp_cache_enabled']);
		$this->render_status_row(__('Drop-in Ownership', 'mxp-dev-tools'), $this->dropin_label($diagnostics['dropin_state']), !$diagnostics['requested_enabled'] || 'owned' === $diagnostics['dropin_state']);
		$this->render_status_row(__('Generated Configuration', 'mxp-dev-tools'), $this->dropin_label($diagnostics['config_state']), !$diagnostics['requested_enabled'] || 'owned' === $diagnostics['config_state']);
		$this->render_status_row(__('Cache Storage', 'mxp-dev-tools'), $diagnostics['storage_writable'] ? __('Writable', 'mxp-dev-tools') : __('Not writable', 'mxp-dev-tools'), !$diagnostics['requested_enabled'] || $diagnostics['storage_writable']);
		$this->render_status_row(__('Current Generation', 'mxp-dev-tools'), '' !== $diagnostics['generation'] ? $diagnostics['generation'] : __('Not initialized', 'mxp-dev-tools'), true);
		$this->render_status_row(__('Last Reconciliation', 'mxp-dev-tools'), $this->last_status_label($diagnostics), empty($diagnostics['status']['message']));
		echo '</tbody></table></div></section>';

		echo '<section class="mdt-page-cache-admin__section">';
		echo '<h2>' . esc_html__('Effective Cache Policy', 'mxp-dev-tools') . '</h2>';
		echo '<p>' . esc_html__('The public MDT_PAGE_CACHE_* constants remain the source of truth for cache policy. This screen does not replace or rewrite those deployment settings.', 'mxp-dev-tools') . '</p>';
		echo '<div class="mdt-page-cache-admin__table-wrap"><table class="widefat striped"><tbody>';
		/* translators: %s: cache lifetime in seconds. */
		$this->render_policy_row(__('Lifetime', 'mxp-dev-tools'), sprintf(_n('%s second', '%s seconds', $policy['ttl'], 'mxp-dev-tools'), number_format_i18n($policy['ttl'])));
		$this->render_policy_row(__('Diagnostic Response Header', 'mxp-dev-tools'), $policy['debug_header'] ? __('Enabled', 'mxp-dev-tools') : __('Disabled', 'mxp-dev-tools'));
		$this->render_policy_row(__('Excluded Path Prefixes', 'mxp-dev-tools'), $this->list_label($policy['excluded_path_prefixes']));
		$this->render_policy_row(__('Allowed Query Arguments', 'mxp-dev-tools'), $this->list_label($policy['allowed_query_args']));
		$this->render_policy_row(__('Additional Rejected Cookies', 'mxp-dev-tools'), $this->list_label(array_merge($policy['rejected_cookie_names'], $policy['rejected_cookie_prefixes'])));
		echo '</tbody></table></div></section>';

		echo '<section class="mdt-page-cache-admin__section">';
		echo '<h2>' . esc_html__('Cache Management', 'mxp-dev-tools') . '</h2>';
		echo '<div class="mdt-page-cache-admin__actions">';
		$this->render_enable_form($diagnostics);
		$this->render_purge_all_form($diagnostics);
		$this->render_purge_url_form($diagnostics, $purge_url);
		$this->render_reconcile_form();
		echo '</div></section>';
		echo MDTAdminView::close_page();
	}

	public function save_enabled_state() {
		$this->assert_admin_request('mdt_page_cache_save');
		$result = $this->cache->set_enabled(!empty($_POST['enabled']));
		$this->redirect_with_notice(is_wp_error($result) ? 'blocked' : 'saved');
	}

	public function purge_all() {
		$this->assert_admin_request('mdt_page_cache_purge_all');
		$result = $this->cache->purge_all('admin');
		$this->redirect_with_notice(is_wp_error($result) || false === $result ? 'blocked' : 'purged');
	}

	public function purge_url() {
		$this->assert_admin_request('mdt_page_cache_purge_url');
		$url = isset($_POST['purge_url']) ? esc_url_raw(wp_unslash($_POST['purge_url'])) : '';
		if ('' === $url) {
			$this->redirect_with_notice('invalid_url');
		}
		$purged = $this->cache->purge_urls(array($url));
		$this->redirect_with_notice($purged > 0 ? 'url_purged' : 'url_not_cached');
	}

	public function reconcile() {
		$this->assert_admin_request('mdt_page_cache_reconcile');
		$result = $this->cache->reconcile();
		if ($this->cache->is_enabled()) {
			MDTPageCache::schedule_gc();
		} else {
			wp_clear_scheduled_hook('mdt_page_cache_gc');
		}
		$this->redirect_with_notice(is_wp_error($result) ? 'blocked' : 'reconciled');
	}

	public function add_admin_bar_nodes($admin_bar) {
		if (!current_user_can('manage_options') || !is_object($admin_bar) || !method_exists($admin_bar, 'add_node')) {
			return;
		}
		$diagnostics = $this->cache->diagnostics();
		$admin_bar->add_node(array(
			'id' => 'mdt-page-cache',
			/* translators: %s: current cache state. */
			'title' => sprintf(__('Page Cache: %s', 'mxp-dev-tools'), $this->state_label($diagnostics)),
			'href' => $this->settings_url(),
		));
		$admin_bar->add_node(array(
			'parent' => 'mdt-page-cache',
			'id' => 'mdt-page-cache-settings',
			'title' => __('Manage Cache', 'mxp-dev-tools'),
			'href' => $this->settings_url(),
		));
		if (!is_admin() && $diagnostics['active'] && isset($_SERVER['REQUEST_URI'])) {
			$current_url = home_url(wp_unslash($_SERVER['REQUEST_URI']));
			$admin_bar->add_node(array(
				'parent' => 'mdt-page-cache',
				'id' => 'mdt-page-cache-current-url',
				'title' => __('Purge Current URL…', 'mxp-dev-tools'),
				'href' => add_query_arg('purge_url', $current_url, $this->settings_url()),
			));
		}
	}

	public function register_site_health_test($tests) {
		if (!is_array($tests)) {
			$tests = array();
		}
		if (!isset($tests['direct']) || !is_array($tests['direct'])) {
			$tests['direct'] = array();
		}
		$tests['direct']['mdt_page_cache'] = array(
			'label' => __('MXP Page Cache', 'mxp-dev-tools'),
			'test' => array($this, 'run_site_health_test'),
		);
		return $tests;
	}

	public function run_site_health_test() {
		$diagnostics = $this->cache->diagnostics();
		$result = array(
			'label' => __('MXP Page Cache Is Disabled', 'mxp-dev-tools'),
			'status' => 'good',
			'badge' => array('label' => __('Performance', 'mxp-dev-tools'), 'color' => 'blue'),
			'description' => '<p>' . esc_html__('The cache is intentionally disabled and this plugin does not request ownership of the WordPress cache drop-in.', 'mxp-dev-tools') . '</p>',
			'actions' => '<p><a href="' . esc_url($this->settings_url()) . '">' . esc_html__('Manage Page Cache', 'mxp-dev-tools') . '</a></p>',
			'test' => 'mdt_page_cache',
		);
		if (!$diagnostics['requested_enabled']) {
			return $result;
		}
		if (!$diagnostics['active']) {
			$result['label'] = __('MXP Page Cache Requires Attention', 'mxp-dev-tools');
			$result['status'] = 'critical';
			$result['description'] = '<p>' . esc_html__('Caching is requested, but the owned drop-in, bootstrap constant, generated configuration, or storage is unavailable.', 'mxp-dev-tools') . '</p>';
			return $result;
		}
		$result['label'] = __('MXP Page Cache Is Active', 'mxp-dev-tools');
		$result['description'] = '<p>' . esc_html__('Anonymous public HTML can be cached while authenticated, personalized, unsafe, and private responses bypass storage.', 'mxp-dev-tools') . '</p>';
		return $result;
	}

	private function add_hooks() {
		add_action('admin_menu', array($this, 'register_admin_page'));
		add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
		add_action('admin_post_mdt_page_cache_save', array($this, 'save_enabled_state'));
		add_action('admin_post_mdt_page_cache_purge_all', array($this, 'purge_all'));
		add_action('admin_post_mdt_page_cache_purge_url', array($this, 'purge_url'));
		add_action('admin_post_mdt_page_cache_reconcile', array($this, 'reconcile'));
		add_action('admin_bar_menu', array($this, 'add_admin_bar_nodes'), 90);
		add_filter('site_status_tests', array($this, 'register_site_health_test'));
	}

	private function render_enable_form($diagnostics) {
		echo '<form class="mdt-page-cache-admin__action" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<h3>' . esc_html__('Enable or Disable', 'mxp-dev-tools') . '</h3>';
		echo '<p>' . esc_html__('Disabling removes only the drop-in and configuration owned by this plugin. A foreign drop-in is never replaced or removed.', 'mxp-dev-tools') . '</p>';
		echo '<input type="hidden" name="action" value="mdt_page_cache_save">';
		wp_nonce_field('mdt_page_cache_save');
		echo '<label><input type="checkbox" name="enabled" value="1" ' . checked($diagnostics['requested_enabled'], true, false) . disabled(MDT_ENABLE_PAGE_CACHE, false, false) . '> ' . esc_html__('Enable anonymous page caching', 'mxp-dev-tools') . '</label>';
		if (!MDT_ENABLE_PAGE_CACHE) {
			echo '<p class="description">' . esc_html__('MDT_ENABLE_PAGE_CACHE is false. Change the deployment constant before enabling this feature.', 'mxp-dev-tools') . '</p>';
		}
		submit_button(__('Save Cache State', 'mxp-dev-tools'), 'primary', 'submit', false);
		echo '</form>';
	}

	private function render_purge_all_form($diagnostics) {
		echo '<form class="mdt-page-cache-admin__action" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<h3>' . esc_html__('Purge All Cached Pages', 'mxp-dev-tools') . '</h3>';
		echo '<p>' . esc_html__('Rotates the active generation immediately. Old files are removed by bounded background cleanup.', 'mxp-dev-tools') . '</p>';
		echo '<input type="hidden" name="action" value="mdt_page_cache_purge_all">';
		wp_nonce_field('mdt_page_cache_purge_all');
		submit_button(__('Purge All', 'mxp-dev-tools'), 'secondary', 'submit', false, $diagnostics['active'] ? array() : array('disabled' => 'disabled'));
		echo '</form>';
	}

	private function render_purge_url_form($diagnostics, $purge_url) {
		echo '<form class="mdt-page-cache-admin__action" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<h3>' . esc_html__('Purge One URL', 'mxp-dev-tools') . '</h3>';
		echo '<p>' . esc_html__('Removes only the canonical cache entry for a URL on this site. Query strings remain subject to the configured allowlist.', 'mxp-dev-tools') . '</p>';
		echo '<input type="hidden" name="action" value="mdt_page_cache_purge_url">';
		wp_nonce_field('mdt_page_cache_purge_url');
		echo '<label class="screen-reader-text" for="mdt-page-cache-purge-url">' . esc_html__('URL to purge', 'mxp-dev-tools') . '</label>';
		echo '<input class="large-text code" id="mdt-page-cache-purge-url" type="url" name="purge_url" value="' . esc_attr($purge_url) . '" required>';
		submit_button(__('Purge URL', 'mxp-dev-tools'), 'secondary', 'submit', false, $diagnostics['active'] ? array() : array('disabled' => 'disabled'));
		echo '</form>';
	}

	private function render_reconcile_form() {
		echo '<form class="mdt-page-cache-admin__action" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<h3>' . esc_html__('Reconcile Installation', 'mxp-dev-tools') . '</h3>';
		echo '<p>' . esc_html__('Rechecks the requested state and safely restores only plugin-owned bootstrap files. Existing foreign drop-ins remain untouched.', 'mxp-dev-tools') . '</p>';
		echo '<input type="hidden" name="action" value="mdt_page_cache_reconcile">';
		wp_nonce_field('mdt_page_cache_reconcile');
		submit_button(__('Reconcile Cache', 'mxp-dev-tools'), 'secondary', 'submit', false);
		echo '</form>';
	}

	private function render_notice() {
		$notice = isset($_GET['mdt_page_cache_notice']) ? sanitize_key(wp_unslash($_GET['mdt_page_cache_notice'])) : '';
		$messages = array(
			'saved' => array('success', __('Page cache state saved.', 'mxp-dev-tools')),
			'purged' => array('success', __('All cached pages were invalidated.', 'mxp-dev-tools')),
			'url_purged' => array('success', __('The cached URL was removed.', 'mxp-dev-tools')),
			'url_not_cached' => array('warning', __('No matching cache entry was found. The URL may already be uncached or excluded by policy.', 'mxp-dev-tools')),
			'invalid_url' => array('error', __('Enter a valid URL from this site.', 'mxp-dev-tools')),
			'reconciled' => array('success', __('The page cache installation was reconciled.', 'mxp-dev-tools')),
			'blocked' => array('error', __('The requested cache operation could not be completed. Review the runtime status below.', 'mxp-dev-tools')),
		);
		if (isset($messages[$notice])) {
			echo MDTAdminView::notice($messages[$notice][0], $messages[$notice][1], array('inline' => true));
		}
	}

	private function render_status_row($label, $value, $healthy) {
		echo MDTAdminView::status_row($label, $value, $healthy, array('label_width' => 260));
	}

	private function render_policy_row($label, $value) {
		echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . esc_html($value) . '</td></tr>';
	}

	private function state_label($diagnostics) {
		if ($diagnostics['active']) {
			return __('Active', 'mxp-dev-tools');
		}
		if (!$diagnostics['requested_enabled']) {
			return __('Disabled', 'mxp-dev-tools');
		}
		return __('Attention required', 'mxp-dev-tools');
	}

	private function dropin_label($state) {
		$labels = array(
			'owned' => __('Owned by MXP Page Cache', 'mxp-dev-tools'),
			'foreign' => __('Owned by another component', 'mxp-dev-tools'),
			'missing' => __('Not installed', 'mxp-dev-tools'),
		);
		return isset($labels[$state]) ? $labels[$state] : __('Unknown', 'mxp-dev-tools');
	}

	private function last_status_label($diagnostics) {
		$status = $diagnostics['status'];
		$label = isset($status['state']) && '' !== $status['state'] ? (string) $status['state'] : __('No status recorded', 'mxp-dev-tools');
		if (!empty($status['message'])) {
			$label .= ': ' . $status['message'];
		}
		if (!empty($status['updated_at'])) {
			$label .= ' — ' . wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $status['updated_at']);
		}
		return $label;
	}

	private function list_label($values) {
		$values = array_values(array_filter(array_map('strval', (array) $values), 'strlen'));
		return empty($values) ? __('None', 'mxp-dev-tools') : implode(', ', $values);
	}

	private function assert_capability() {
		if (!current_user_can('manage_options')) {
			wp_die(__('You do not have permission to manage the page cache.', 'mxp-dev-tools'), '', array('response' => 403));
		}
	}

	private function assert_admin_request($nonce_action) {
		$this->assert_capability();
		if (!isset($_SERVER['REQUEST_METHOD']) || 'POST' !== strtoupper((string) $_SERVER['REQUEST_METHOD'])) {
			wp_die(__('Page cache changes require a POST request.', 'mxp-dev-tools'), '', array('response' => 405));
		}
		check_admin_referer($nonce_action);
	}

	private function redirect_with_notice($notice) {
		wp_safe_redirect(add_query_arg('mdt_page_cache_notice', sanitize_key($notice), $this->settings_url()));
		exit;
	}

	private function settings_url() {
		return admin_url('options-general.php?page=' . self::PAGE_SLUG);
	}
}
