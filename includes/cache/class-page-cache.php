<?php
/**
 * Snippets-owned page-cache configuration and lifecycle.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTPageCache {
	const ENABLED_OPTION = 'mdt_page_cache_enabled';
	const GENERATION_OPTION = 'mdt_page_cache_generation';
	const STATUS_OPTION = 'mdt_page_cache_status';

	private $manager;
	private $purged = false;

	public function __construct(MDTPageCacheDropinManager $manager = null, $register_hooks = true) {
		$this->manager = $manager ?: new MDTPageCacheDropinManager();
		if ($register_hooks) {
			$this->add_hooks();
		}
	}

	public static function activate() {
		if (false === get_site_option(self::ENABLED_OPTION, false)) {
			add_site_option(self::ENABLED_OPTION, MDT_ENABLE_PAGE_CACHE ? 1 : 0);
		}
		$instance = new self(null, false);
		$result = $instance->reconcile();
		self::schedule_gc();
		return $result;
	}

	public static function deactivate() {
		$instance = new self(null, false);
		$result = $instance->manager->remove();
		$instance->record_status(is_wp_error($result) ? 'error' : 'inactive', $result);
		wp_clear_scheduled_hook('mdt_page_cache_gc');
		return $result;
	}

	public function reconcile() {
		if (!$this->is_enabled()) {
			$result = $this->manager->remove();
			$this->record_status(is_wp_error($result) ? 'error' : 'disabled', $result);
			return $result;
		}
		$result = $this->manager->install($this->runtime_config());
		$this->record_status(is_wp_error($result) ? 'blocked' : 'active', $result);
		return $result;
	}

	public function is_enabled() {
		return MDT_ENABLE_PAGE_CACHE && 1 === (int) get_site_option(self::ENABLED_OPTION, 0);
	}

	public function runtime_config() {
		$generation = (string) get_site_option(self::GENERATION_OPTION, '');
		if (1 !== preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $generation)) {
			$generation = str_replace('-', '', wp_generate_uuid4());
			update_site_option(self::GENERATION_OPTION, $generation);
		}
		$origins = $this->site_origins();
		$hosts = array();
		$scheme = 'https';
		foreach ($origins as $origin) {
			$parts = wp_parse_url($origin);
			if (!is_array($parts) || empty($parts['host'])) {
				continue;
			}
			$host = strtolower($parts['host']);
			if (isset($parts['port'])) {
				$host .= ':' . (int) $parts['port'];
			}
			$hosts[] = $host;
			if (isset($parts['scheme']) && in_array(strtolower($parts['scheme']), array('http', 'https'), true)) {
				$scheme = strtolower($parts['scheme']);
			}
		}
		return array_merge(array(
			'enabled' => true,
			'generation' => $generation,
			'scheme' => $scheme,
			'allowed_hosts' => array_values(array_unique($hosts)),
			'cache_root' => WP_CONTENT_DIR . '/cache/mxp-dev-tools/pages',
		), $this->policy());
	}

	public function policy() {
		return array(
			'ttl' => max(60, min(WEEK_IN_SECONDS, (int) MDT_PAGE_CACHE_TTL)),
			'debug_header' => (bool) MDT_PAGE_CACHE_DEBUG_HEADER,
			'excluded_path_prefixes' => $this->string_list(MDT_PAGE_CACHE_EXCLUDED_PATHS),
			'allowed_query_args' => $this->string_list(MDT_PAGE_CACHE_ALLOWED_QUERY_ARGS),
			'rejected_cookie_names' => $this->string_list(MDT_PAGE_CACHE_REJECTED_COOKIE_NAMES),
			'rejected_cookie_prefixes' => $this->string_list(MDT_PAGE_CACHE_REJECTED_COOKIE_PREFIXES),
		);
	}

	public function status() {
		$status = get_site_option(self::STATUS_OPTION, array());
		return is_array($status) ? $status : array();
	}

	public function set_enabled($enabled) {
		$enabled = (bool) $enabled;
		if ($enabled && !MDT_ENABLE_PAGE_CACHE) {
			return new \WP_Error(
				'mdt_page_cache_disabled_by_constant',
				__('MDT_ENABLE_PAGE_CACHE prevents the page cache from being enabled.', 'mxp-dev-tools')
			);
		}
		update_site_option(self::ENABLED_OPTION, $enabled ? 1 : 0);
		if ($enabled) {
			self::schedule_gc();
		} else {
			wp_clear_scheduled_hook('mdt_page_cache_gc');
		}
		return $this->reconcile();
	}

	public function diagnostics() {
		$dropin = $this->manager->inspect();
		$config = $this->manager->inspect_config();
		$status = $this->status();
		$requested_enabled = MDT_ENABLE_PAGE_CACHE
			&& 1 === (int) get_site_option(self::ENABLED_OPTION, 0);
		$wp_cache_enabled = defined('WP_CACHE') && WP_CACHE;
		$cache_root = WP_CONTENT_DIR . '/cache/mxp-dev-tools/pages';
		$storage_writable = is_dir($cache_root)
			? is_writable($cache_root)
			: is_writable(WP_CONTENT_DIR);
		$active = $requested_enabled
			&& $wp_cache_enabled
			&& !empty($dropin['owned'])
			&& !empty($config['owned'])
			&& $storage_writable;
		return array(
			'active' => $active,
			'requested_enabled' => $requested_enabled,
			'master_enabled' => (bool) MDT_ENABLE_PAGE_CACHE,
			'wp_cache_enabled' => $wp_cache_enabled,
			'dropin_state' => isset($dropin['state']) ? (string) $dropin['state'] : 'missing',
			'config_state' => isset($config['state']) ? (string) $config['state'] : 'missing',
			'config_exists' => !empty($config['owned']),
			'storage_writable' => $storage_writable,
			'cache_root' => $cache_root,
			'generation' => (string) get_site_option(self::GENERATION_OPTION, ''),
			'status' => $status,
		);
	}
	public static function schedule_gc() {
		if (MDT_ENABLE_PAGE_CACHE
			&& 1 === (int) get_site_option(self::ENABLED_OPTION, 0)
			&& !wp_next_scheduled('mdt_page_cache_gc')) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'mdt_page_cache_gc');
		}
	}

	public function purge_all($reason = 'api') {
		if (!$this->is_enabled() || $this->purged) {
			return false;
		}
		$old_generation = (string) get_site_option(self::GENERATION_OPTION, '');
		$new_generation = str_replace('-', '', wp_generate_uuid4());
		update_site_option(self::GENERATION_OPTION, $new_generation);
		$result = $this->manager->install($this->runtime_config());
		if (is_wp_error($result)) {
			update_site_option(self::GENERATION_OPTION, $old_generation);
			$this->record_status('blocked', $result);
			return $result;
		}
		$this->purged = true;
		$this->record_status('active', true);
		wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'mdt_page_cache_gc');
		do_action('mxp_page_cache_after_purge', $old_generation, $new_generation, is_scalar($reason) ? (string) $reason : 'api');
		return true;
	}

	public function purge_urls($urls) {
		if (!$this->is_enabled()) {
			return 0;
		}
		$config = $this->runtime_config();
		$policy = new MDTPageCacheRequestPolicy();
		$key_builder = new MDTPageCacheKeyBuilder();
		$store = new MDTPageCacheStore($config['cache_root']);
		$purged = 0;
		foreach ((array) $urls as $url) {
			$parts = wp_parse_url((string) $url);
			if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
				continue;
			}
			$scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
			if ($scheme !== $config['scheme']) {
				continue;
			}
			$host = strtolower($parts['host']) . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
			$query = isset($parts['query']) ? (string) $parts['query'] : '';
			$request_uri = (string) $parts['path'] . ('' !== $query ? '?' . $query : '');
			$request = $policy->evaluate(array(
				'REQUEST_METHOD' => 'GET',
				'HTTP_HOST' => $host,
				'REQUEST_URI' => $request_uri,
				'QUERY_STRING' => $query,
			), array(), $config);
			if (empty($request['eligible'])) {
				continue;
			}
			$key = $key_builder->build($config['generation'], $scheme, $host, $request['path'], $request['query']);
			if (false !== $key && $store->delete($config['generation'], $key)) {
				$purged++;
			}
		}
		do_action('mxp_page_cache_after_purge_urls', $purged, (array) $urls);
		return $purged;
	}

	public function invalidate_content() {
		return $this->purge_all('content');
	}

	public function invalidate_presentation() {
		return $this->purge_all('presentation');
	}

	public function garbage_collect() {
		$config = $this->runtime_config();
		$limit = max(1, (int) apply_filters('mxp_page_cache_gc_limit', 500));
		$result = (new MDTPageCacheStore($config['cache_root']))->garbage_collect($config['generation'], $limit);
		if (!empty($result['remaining'])) {
			wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'mdt_page_cache_gc');
		}
		return $result;
	}

	private function add_hooks() {
		add_action('clean_post_cache', array($this, 'invalidate_content'), 20);
		add_action('wp_update_comment_count', array($this, 'invalidate_content'), 20);
		add_action('created_term', array($this, 'invalidate_content'), 20);
		add_action('edited_term', array($this, 'invalidate_content'), 20);
		add_action('delete_term', array($this, 'invalidate_content'), 20);
		add_action('wp_update_nav_menu', array($this, 'invalidate_presentation'), 20);
		add_action('update_option_sidebars_widgets', array($this, 'invalidate_presentation'), 20);
		add_action('switch_theme', array($this, 'invalidate_presentation'), 20);
		add_action('customize_save_after', array($this, 'invalidate_presentation'), 20);
		add_action('permalink_structure_changed', array($this, 'invalidate_presentation'), 20);
		add_action('mxp_page_cache_purge_all', array($this, 'purge_all'), 10, 1);
		add_action('mxp_page_cache_purge_urls', array($this, 'purge_urls'), 10, 1);
		add_action('mdt_page_cache_gc', array($this, 'garbage_collect'));
	}


	private function site_origins() {
		$origins = array(home_url('/'), site_url('/'));
		if (!is_multisite() || !function_exists('get_sites')) {
			return array_values(array_unique($origins));
		}
		$current_blog_id = get_current_blog_id();
		$site_ids = get_sites(array('fields' => 'ids', 'number' => 0));
		foreach ($site_ids as $site_id) {
			switch_to_blog((int) $site_id);
			$origins[] = home_url('/');
			$origins[] = site_url('/');
			restore_current_blog();
		}
		if (get_current_blog_id() !== $current_blog_id) {
			switch_to_blog($current_blog_id);
		}
		return array_values(array_unique($origins));
	}

	private function string_list($value) {
		if (!is_array($value)) {
			return array();
		}
		return array_values(array_unique(array_filter(array_map('strval', $value), 'strlen')));
	}

	private function record_status($state, $result) {
		$error = is_wp_error($result) ? $result : null;
		update_site_option(self::STATUS_OPTION, array(
			'state' => (string) $state,
			'error_code' => $error ? $error->get_error_code() : '',
			'message' => $error ? $error->get_error_message() : '',
			'updated_at' => time(),
		));
	}
}
