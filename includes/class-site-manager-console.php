<?php
namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

class MDTSiteManagerConsole {
	const SCHEMA_VERSION = '1.1.0';
	const REST_NAMESPACE = 'mxp-site-manager/v1';
	const SIGNATURE_TTL = 300;
	private $manager;
	private $tables = null;
	private $actions = array(
		'heartbeat' => array('risk' => 0, 'route' => '/agent/heartbeat', 'label' => 'Heartbeat'),
		'capabilities' => array('risk' => 0, 'route' => '/agent/capabilities', 'label' => 'Capabilities'),
		'inventory' => array('risk' => 0, 'route' => '/agent/inventory', 'label' => 'Inventory'),
		'refresh_snapshot' => array('risk' => 1, 'route' => '/agent/job', 'label' => 'Refresh Snapshot'),
		'clear_object_cache' => array('risk' => 1, 'route' => '/agent/job', 'label' => 'Clear Object Cache'),
		'flush_rewrite_rules' => array('risk' => 1, 'route' => '/agent/job', 'label' => 'Flush Rewrite Rules'),
		'trigger_cron' => array('risk' => 1, 'route' => '/agent/job', 'label' => 'Trigger WP-Cron'),
		'rotate_pair_credential' => array('risk' => 1, 'route' => '/agent/job', 'label' => 'Rotate Pair Credential'),
		'issue_login_ticket' => array('risk' => 1, 'route' => '/agent/job', 'label' => 'Issue Login Ticket'),
		'install_plugin' => array('risk' => 2, 'route' => '/agent/job', 'label' => 'Install Plugin'),
		'update_plugin' => array('risk' => 2, 'route' => '/agent/job', 'label' => 'Update Plugin'),
		'update_theme' => array('risk' => 2, 'route' => '/agent/job', 'label' => 'Update Theme'),
		'update_core_minor' => array('risk' => 2, 'route' => '/agent/job', 'label' => 'Update WordPress Core'),
		'activate_plugin' => array('risk' => 2, 'route' => '/agent/job', 'label' => 'Activate Plugin'),
		'deactivate_plugin' => array('risk' => 2, 'route' => '/agent/job', 'label' => 'Deactivate Plugin'),
	);

	public function __construct($manager) {
		$this->manager = $manager;
	}

	public function table_names() {
		if ($this->tables !== null) {
			return $this->tables;
		}
		global $wpdb;
		$prefix = $wpdb->base_prefix;
		$this->tables = array(
			'sites' => $prefix . 'mxp_sm_sites',
			'credentials' => $prefix . 'mxp_sm_site_credentials',
			'snapshots' => $prefix . 'mxp_sm_site_snapshots',
			'events' => $prefix . 'mxp_sm_site_events',
			'jobs' => $prefix . 'mxp_sm_site_jobs',
			'job_logs' => $prefix . 'mxp_sm_site_job_logs',
		);
		return $this->tables;
	}

	public function ensure_schema() {
		$stored = get_site_option('mxp_sm_schema_version', '');
		if ($stored === self::SCHEMA_VERSION) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset_collate = $wpdb->get_charset_collate();
		$t = $this->table_names();
		dbDelta("CREATE TABLE {$t['sites']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			site_key varchar(191) NOT NULL,
			site_url text NOT NULL,
			home_url text NULL,
			admin_url text NULL,
			site_name text NULL,
			admin_email varchar(191) NULL,
			environment varchar(32) NOT NULL DEFAULT 'unknown',
			tags text NULL,
			client text NULL,
			owner_note text NULL,
			status varchar(32) NOT NULL DEFAULT 'unknown',
			policy longtext NULL,
			pair_status varchar(32) NOT NULL DEFAULT 'unpaired',
			credential_status varchar(32) NOT NULL DEFAULT 'missing',
			login_protocol tinyint unsigned NOT NULL DEFAULT 1,
			crypto_version tinyint unsigned NOT NULL DEFAULT 1,
			agent_version varchar(32) NULL,
			agent_capabilities longtext NULL,
			latest_snapshot longtext NULL,
			last_heartbeat datetime NULL,
			last_refresh datetime NULL,
			last_login datetime NULL,
			last_remote_job datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY site_key (site_key)
		) $charset_collate;");
		dbDelta("CREATE TABLE {$t['credentials']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			site_id bigint(20) unsigned NOT NULL,
			hub_id varchar(191) NOT NULL,
			purpose varchar(64) NOT NULL DEFAULT 'remote_control',
			status varchar(32) NOT NULL DEFAULT 'unpaired',
			secret_encrypted longtext NULL,
			secret_hint varchar(32) NULL,
			allowed_actions longtext NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			rotated_at datetime NULL,
			revoked_at datetime NULL,
			PRIMARY KEY  (id),
			KEY site_id (site_id),
			KEY hub_id (hub_id),
			KEY status (status)
		) $charset_collate;");
		dbDelta("CREATE TABLE {$t['snapshots']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			site_id bigint(20) unsigned NOT NULL,
			snapshot_type varchar(64) NOT NULL DEFAULT 'inventory',
			status varchar(32) NOT NULL DEFAULT 'ok',
			data longtext NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY site_id (site_id),
			KEY created_at (created_at)
		) $charset_collate;");
		dbDelta("CREATE TABLE {$t['events']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_type varchar(96) NOT NULL,
			site_id bigint(20) unsigned NULL,
			site_key varchar(191) NULL,
			job_id bigint(20) unsigned NULL,
			actor_user_id bigint(20) unsigned NULL,
			actor_login varchar(191) NULL,
			ip_hash varchar(64) NULL,
			user_agent_hash varchar(64) NULL,
			metadata longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY event_type (event_type),
			KEY site_id (site_id),
			KEY job_id (job_id),
			KEY created_at (created_at)
		) $charset_collate;");
		dbDelta("CREATE TABLE {$t['jobs']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			site_id bigint(20) unsigned NOT NULL,
			action varchar(96) NOT NULL,
			payload_hash varchar(64) NOT NULL,
			requested_by bigint(20) unsigned NULL,
			status varchar(32) NOT NULL DEFAULT 'pending',
			risk_level tinyint unsigned NOT NULL DEFAULT 0,
			confirmation_status varchar(32) NOT NULL DEFAULT 'not_required',
			result_summary longtext NULL,
			created_at datetime NOT NULL,
			started_at datetime NULL,
			finished_at datetime NULL,
			PRIMARY KEY  (id),
			KEY site_id (site_id),
			KEY action (action),
			KEY status (status),
			KEY created_at (created_at)
		) $charset_collate;");
		dbDelta("CREATE TABLE {$t['job_logs']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL,
			level varchar(32) NOT NULL DEFAULT 'info',
			message text NOT NULL,
			metadata longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY job_id (job_id),
			KEY created_at (created_at)
		) $charset_collate;");
		update_site_option('mxp_sm_schema_version', self::SCHEMA_VERSION);
		$this->event('schema_installed', 0, '', 0, array('version' => self::SCHEMA_VERSION));
	}

	public function migrate_legacy_sites() {
		$this->ensure_schema();
		$legacy = get_site_option(MDT_SITES_INFO_KEY, array());
		if (!is_array($legacy) || empty($legacy)) {
			return 0;
		}
		$migrated = get_site_option('mxp_sm_legacy_migration_hashes', array());
		$migrated = is_array($migrated) ? $migrated : array();
		$count = 0;
		foreach ($legacy as $site_key => $info) {
			if (!is_array($info) || empty($info['site_url'])) {
				continue;
			}
			$hash = $this->legacy_info_hash($info);
			if ($hash !== '' && isset($migrated[$site_key]) && hash_equals((string) $migrated[$site_key], $hash)) {
				continue;
			}
			$created = $this->record_imported_site((string) $site_key, $info, 'migration');
			if ($created) {
				$migrated[$site_key] = $hash;
				$count++;
			}
		}
		if ($count > 0) {
			update_site_option('mxp_sm_legacy_migration_hashes', $migrated);
			$this->event('migration_completed', 0, '', 0, array('count' => $count));
		}
		return $count;
	}

	private function now() {
		return current_time('mysql', true);
	}

	private function json_encode($data) {
		$json = wp_json_encode($data);
		return is_string($json) ? $json : '{}';
	}

	private function json_decode($json, $fallback = array()) {
		$data = json_decode((string) $json, true);
		return json_last_error() === JSON_ERROR_NONE && is_array($data) ? $data : $fallback;
	}

	private function legacy_info_hash($info) {
		$hash_payload = wp_json_encode($info);
		return is_string($hash_payload) ? hash('sha256', $hash_payload) : '';
	}

	private function mark_legacy_migrated($site_key, $info) {
		$hash = $this->legacy_info_hash($info);
		if ($hash === '') {
			return;
		}
		$migrated = get_site_option('mxp_sm_legacy_migration_hashes', array());
		$migrated = is_array($migrated) ? $migrated : array();
		$migrated[$site_key] = $hash;
		update_site_option('mxp_sm_legacy_migration_hashes', $migrated);
	}

	private function normalize_site_key($url) {
		$parts = wp_parse_url((string) $url);
		if (!is_array($parts) || empty($parts['host'])) {
			return '';
		}
		$host = strtolower($parts['host']);
		$port = isset($parts['port']) ? ':' . intval($parts['port']) : '';
		$path = isset($parts['path']) ? '/' . trim($parts['path'], '/') : '';
		$path = $path === '/' ? '' : $path;
		return $host . $port . $path;
	}

	public function current_site_key() {
		return $this->normalize_site_key(get_site_url());
	}

	public function hub_id() {
		$hub_id = get_site_option('mxp_sm_hub_id', '');
		if ($hub_id === '') {
			$hub_id = 'hub_' . md5(get_site_url() . '|' . wp_generate_password(32, true, true));
			update_site_option('mxp_sm_hub_id', $hub_id);
		}
		return $hub_id;
	}

	public function agent_capabilities() {
		return array(
			'protocol' => 1,
			'site_manager_version' => MDTSiteManager::$VERSION,
			'crypto_version' => MDTSiteManager::crypto_version(),
			'actions' => array_keys($this->actions),
			'risk_levels' => array('0' => 'read', '1' => 'low', '2' => 'medium'),
			'level2_enabled' => true,
			'level3_enabled' => false,
		);
	}

	private function collect_inventory_snapshot() {
		global $wpdb;
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if (!function_exists('wp_get_themes')) {
			require_once ABSPATH . 'wp-admin/includes/theme.php';
		}
		$plugins = get_plugins();
		$active_plugins = (array) get_option('active_plugins', array());
		if (is_multisite()) {
			$active_plugins = array_unique(array_merge($active_plugins, array_keys((array) get_site_option('active_sitewide_plugins', array()))));
		}
		$updates = get_site_transient('update_plugins');
		$plugin_updates = (isset($updates->response) && is_array($updates->response)) ? count($updates->response) : 0;
		$plugin_items = array();
		foreach ($plugins as $plugin_file => $plugin) {
			$update = (is_object($updates) && isset($updates->response[$plugin_file])) ? $updates->response[$plugin_file] : null;
			$plugin_items[] = array(
				'file' => $plugin_file,
				'name' => isset($plugin['Name']) ? sanitize_text_field($plugin['Name']) : $plugin_file,
				'version' => isset($plugin['Version']) ? sanitize_text_field($plugin['Version']) : '',
				'active' => in_array($plugin_file, $active_plugins, true),
				'update_version' => is_object($update) && isset($update->new_version) ? sanitize_text_field($update->new_version) : '',
			);
		}
		$theme_updates = get_site_transient('update_themes');
		$theme_items = array();
		foreach (wp_get_themes() as $stylesheet => $theme_obj) {
			$update = (is_object($theme_updates) && isset($theme_updates->response[$stylesheet])) ? $theme_updates->response[$stylesheet] : array();
			$theme_items[] = array(
				'stylesheet' => $stylesheet,
				'name' => $theme_obj->get('Name'),
				'version' => $theme_obj->get('Version'),
				'active' => $stylesheet === wp_get_theme()->get_stylesheet(),
				'update_version' => is_array($update) && isset($update['new_version']) ? sanitize_text_field($update['new_version']) : '',
			);
		}
		$core_updates = get_site_transient('update_core');
		$core_update_available = false;
		if (is_object($core_updates) && !empty($core_updates->updates) && is_array($core_updates->updates)) {
			foreach ($core_updates->updates as $update) {
				if (is_object($update) && isset($update->response) && $update->response === 'upgrade') {
					$core_update_available = true;
					break;
				}
			}
		}
		$theme = wp_get_theme();
		return array(
			'captured_at' => gmdate('c'),
			'wp_version' => get_bloginfo('version'),
			'php_version' => PHP_VERSION,
			'db_version' => method_exists($wpdb, 'db_version') ? $wpdb->db_version() : (method_exists($wpdb, 'db_server_info') ? $wpdb->db_server_info() : ''),
			'site_manager_version' => MDTSiteManager::$VERSION,
			'active_theme' => array('name' => $theme->get('Name'), 'version' => $theme->get('Version'), 'stylesheet' => $theme->get_stylesheet()),
			'plugins' => array(
				'total' => count($plugins),
				'active' => count($active_plugins),
				'inactive' => max(0, count($plugins) - count($active_plugins)),
				'updates' => $plugin_updates,
				'items' => $plugin_items,
			),
			'themes' => array(
				'total' => count($theme_items),
				'updates' => is_object($theme_updates) && isset($theme_updates->response) && is_array($theme_updates->response) ? count($theme_updates->response) : 0,
				'items' => $theme_items,
			),
			'core_update_available' => $core_update_available,
			'cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
			'file_mods_disabled' => defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS,
			'timezone' => wp_timezone_string(),
			'locale' => get_locale(),
		);
	}

	private function derive_status($snapshot) {
		if (!is_array($snapshot)) {
			return 'unknown';
		}
		if (!empty($snapshot['plugins']['updates']) || !empty($snapshot['core_update_available'])) {
			return 'warning';
		}
		return 'ok';
	}

	public function current_export_snapshot() {
		return $this->collect_inventory_snapshot();
	}

	public function record_imported_site($site_key, $info, $source = 'import') {
		$this->ensure_schema();
		global $wpdb;
		$t = $this->table_names();
		$site_url = isset($info['site_url']) ? esc_url_raw((string) $info['site_url'], array('http', 'https')) : '';
		if ($site_url === '') {
			return false;
		}
		$site_key = $site_key !== '' ? (string) $site_key : $this->normalize_site_key($site_url);
		if ($site_key === '') {
			return false;
		}
		$snapshot = isset($info['snapshot']) && is_array($info['snapshot']) ? $info['snapshot'] : $this->legacy_snapshot_from_info($info);
		$status = $this->derive_status($snapshot);
		$now = $this->now();
		$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['sites']} WHERE site_key = %s", $site_key), ARRAY_A);
		$data = array(
			'site_key' => $site_key,
			'site_url' => $site_url,
			'home_url' => isset($info['home_url']) ? esc_url_raw((string) $info['home_url'], array('http', 'https')) : $site_url,
			'admin_url' => isset($info['admin_url']) ? esc_url_raw((string) $info['admin_url'], array('http', 'https')) : trailingslashit($site_url) . 'wp-admin/',
			'site_name' => isset($info['site_name']) ? sanitize_text_field((string) $info['site_name']) : '',
			'admin_email' => isset($info['admin_email']) ? sanitize_email((string) $info['admin_email']) : '',
			'status' => $status,
			'credential_status' => !empty($info['passkey']) ? 'stored' : 'missing',
			'login_protocol' => isset($info['login_protocol']) ? intval($info['login_protocol']) : 1,
			'crypto_version' => isset($info['crypto_version']) ? intval($info['crypto_version']) : 1,
			'agent_version' => isset($info['site_manager_version']) ? sanitize_text_field((string) $info['site_manager_version']) : '',
			'agent_capabilities' => $this->json_encode(isset($info['agent_capabilities']) && is_array($info['agent_capabilities']) ? $info['agent_capabilities'] : array()),
			'latest_snapshot' => $this->json_encode($snapshot),
			'last_refresh' => $now,
			'updated_at' => $now,
		);
		if ($row) {
			$wpdb->update($t['sites'], $data, array('id' => intval($row['id'])));
			$site_id = intval($row['id']);
		} else {
			$data['created_at'] = $now;
			$data['pair_status'] = 'unpaired';
			$data['environment'] = 'unknown';
			$wpdb->insert($t['sites'], $data);
			$site_id = intval($wpdb->insert_id);
		}
		if ($site_id > 0) {
			$this->insert_snapshot($site_id, 'inventory', $snapshot, $status);
			$this->event($row ? 'site_updated' : 'site_imported', $site_id, $site_key, 0, array('source' => $source));
			if (in_array($source, array('import', 'migration'), true)) {
				$this->mark_legacy_migrated($site_key, $info);
			}
		}
		return $site_id > 0;
	}

	private function legacy_snapshot_from_info($info) {
		return array(
			'captured_at' => isset($info['exported_at']) ? sanitize_text_field((string) $info['exported_at']) : gmdate('c'),
			'wp_version' => isset($info['wp_version']) ? sanitize_text_field((string) $info['wp_version']) : '',
			'php_version' => isset($info['php_version']) ? sanitize_text_field((string) $info['php_version']) : '',
			'site_manager_version' => isset($info['site_manager_version']) ? sanitize_text_field((string) $info['site_manager_version']) : '',
			'plugins' => isset($info['snapshot']['plugins']) ? $info['snapshot']['plugins'] : array('total' => 0, 'active' => 0, 'inactive' => 0, 'updates' => 0),
			'whois' => isset($info['whois']) ? $info['whois'] : false,
			'dns_record' => isset($info['dns_record']) ? $info['dns_record'] : array(),
		);
	}

	private function insert_snapshot($site_id, $type, $snapshot, $status = 'ok') {
		global $wpdb;
		$t = $this->table_names();
		$wpdb->insert($t['snapshots'], array(
			'site_id' => intval($site_id),
			'snapshot_type' => sanitize_key($type),
			'status' => sanitize_key($status),
			'data' => $this->json_encode($snapshot),
			'created_at' => $this->now(),
		));
	}

	public function record_deleted_site($site_key) {
		$this->ensure_schema();
		global $wpdb;
		$t = $this->table_names();
		$row = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$t['sites']} WHERE site_key = %s", $site_key), ARRAY_A);
		if ($row) {
			$site_id = intval($row['id']);
			$this->event('site_deleted', $site_id, $site_key, 0, array());
			$wpdb->delete($t['sites'], array('id' => $site_id));
			$wpdb->delete($t['credentials'], array('site_id' => $site_id));
		}
	}

	public function record_passkey_reset() {
		$this->event('passkey_reset', 0, $this->current_site_key(), 0, array());
	}

	private function get_site_row($site_key_or_id) {
		$this->ensure_schema();
		global $wpdb;
		$t = $this->table_names();
		if (is_numeric($site_key_or_id)) {
			return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['sites']} WHERE id = %d", intval($site_key_or_id)), ARRAY_A);
		}
		return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['sites']} WHERE site_key = %s", (string) $site_key_or_id), ARRAY_A);
	}

	private function list_sites() {
		$this->migrate_legacy_sites();
		global $wpdb;
		$t = $this->table_names();
		$rows = $wpdb->get_results("SELECT * FROM {$t['sites']} ORDER BY updated_at DESC, id DESC", ARRAY_A);
		$sites = array();
		foreach ((array) $rows as $row) {
			$sites[] = $this->public_site_row($row);
		}
		return $sites;
	}

	private function public_site_row($row) {
		$snapshot = $this->json_decode(isset($row['latest_snapshot']) ? $row['latest_snapshot'] : '', array());
		$capabilities = $this->json_decode(isset($row['agent_capabilities']) ? $row['agent_capabilities'] : '', array());
		$policy = $this->policy_for_site($row);
		$plugin_updates = isset($snapshot['plugins']['updates']) ? intval($snapshot['plugins']['updates']) : 0;
		$domain_expiry = '';
		if (isset($snapshot['whois']['data']['expiration'])) {
			$domain_expiry = intval($snapshot['whois']['data']['expiration']);
		}
		return array(
			'id' => intval($row['id']),
			'site_key' => $row['site_key'],
			'site_url' => $row['site_url'],
			'home_url' => $row['home_url'],
			'admin_url' => $row['admin_url'],
			'site_name' => $row['site_name'],
			'admin_email' => $row['admin_email'],
			'environment' => $row['environment'],
			'tags' => $this->json_decode($row['tags'], array()),
			'client' => $row['client'],
			'owner_note' => $row['owner_note'],
			'policy' => $policy,
			'status' => $row['status'],
			'pair_status' => $row['pair_status'],
			'credential_status' => $row['credential_status'],
			'login_protocol' => intval($row['login_protocol']),
			'crypto_version' => intval($row['crypto_version']),
			'agent_version' => $row['agent_version'],
			'agent_capabilities' => $capabilities,
			'snapshot' => $snapshot,
			'plugin_updates' => $plugin_updates,
			'domain_expiry' => $domain_expiry,
			'last_heartbeat' => $row['last_heartbeat'],
			'last_refresh' => $row['last_refresh'],
			'last_login' => $row['last_login'],
			'last_remote_job' => $row['last_remote_job'],
			'created_at' => $row['created_at'],
			'updated_at' => $row['updated_at'],
			'actions' => $this->public_actions_for_site($row),
		);
	}

	private function public_actions_for_site($row) {
		$actions = array('login' => true, 'delete' => true, 'metadata' => true, 'pair' => $row['pair_status'] !== 'paired', 'unpair' => $row['pair_status'] === 'paired');
		$capabilities = $this->json_decode(isset($row['agent_capabilities']) ? $row['agent_capabilities'] : '', array());
		$available_actions = (isset($capabilities['actions']) && is_array($capabilities['actions'])) ? $capabilities['actions'] : array();
		foreach ($this->actions as $action => $def) {
			if (!empty($available_actions) && !in_array($action, $available_actions, true)) {
				continue;
			}
			if ($this->policy_allows($row, $action)) {
				$remote[$action] = array('label' => $def['label'], 'risk' => $def['risk']);
			}
		}
		$actions['remote'] = $remote;
		return $actions;
	}

	private function summary($sites) {
		$summary = array('total' => count($sites), 'ok' => 0, 'warning' => 0, 'unknown' => 0, 'paired' => 0, 'pending_jobs' => 0, 'failed_jobs' => 0, 'updates' => 0, 'domain_expiring' => 0);
		$now = time();
		foreach ($sites as $site) {
			$status = isset($site['status']) ? $site['status'] : 'unknown';
			if (isset($summary[$status])) {
				$summary[$status]++;
			} else {
				$summary['unknown']++;
			}
			if ($site['pair_status'] === 'paired') {
				$summary['paired']++;
			}
			$summary['updates'] += intval($site['plugin_updates']);
			if (!empty($site['domain_expiry']) && intval($site['domain_expiry']) < $now + (90 * DAY_IN_SECONDS)) {
				$summary['domain_expiring']++;
			}
		}
		global $wpdb;
		$t = $this->table_names();
		$summary['pending_jobs'] = intval($wpdb->get_var("SELECT COUNT(*) FROM {$t['jobs']} WHERE status IN ('pending','running')"));
		$summary['failed_jobs'] = intval($wpdb->get_var("SELECT COUNT(*) FROM {$t['jobs']} WHERE status = 'failed'"));
		return $summary;
	}

	private function recent_events($site_id = 0, $limit = 20) {
		global $wpdb;
		$t = $this->table_names();
		$where = $site_id > 0 ? $wpdb->prepare('WHERE site_id = %d', $site_id) : '';
		$rows = $wpdb->get_results("SELECT * FROM {$t['events']} {$where} ORDER BY id DESC LIMIT " . intval($limit), ARRAY_A);
		$events = array();
		foreach ((array) $rows as $row) {
			$events[] = array(
				'id' => intval($row['id']),
				'event_type' => $row['event_type'],
				'site_id' => intval($row['site_id']),
				'site_key' => $row['site_key'],
				'job_id' => intval($row['job_id']),
				'actor_login' => $row['actor_login'],
				'metadata' => $this->json_decode($row['metadata'], array()),
				'created_at' => $row['created_at'],
			);
		}
		return $events;
	}

	private function recent_jobs($site_id = 0, $limit = 20) {
		global $wpdb;
		$t = $this->table_names();
		$where = $site_id > 0 ? $wpdb->prepare('WHERE site_id = %d', $site_id) : '';
		$rows = $wpdb->get_results("SELECT * FROM {$t['jobs']} {$where} ORDER BY id DESC LIMIT " . intval($limit), ARRAY_A);
		$jobs = array();
		foreach ((array) $rows as $row) {
			$jobs[] = array(
				'id' => intval($row['id']),
				'site_id' => intval($row['site_id']),
				'action' => $row['action'],
				'status' => $row['status'],
				'risk_level' => intval($row['risk_level']),
				'confirmation_status' => $row['confirmation_status'],
				'result_summary' => $this->json_decode($row['result_summary'], array()),
				'created_at' => $row['created_at'],
				'started_at' => $row['started_at'],
				'finished_at' => $row['finished_at'],
			);
		}
		return $jobs;
	}

	public function dashboard_payload() {
		$sites = $this->list_sites();
		return array(
			'summary' => $this->summary($sites),
			'sites' => $sites,
			'events' => $this->recent_events(0, 20),
			'jobs' => $this->recent_jobs(0, 20),
			'policy' => $this->public_policy(),
			'capabilities' => array('actions' => $this->actions, 'level2_enabled' => true, 'level3_enabled' => false),
		);
	}

	public function ajax_action($method, $data) {
		switch ($method) {
		case 'dashboard':
			wp_send_json(array('code' => 200, 'msg' => 'Done', 'data' => $this->dashboard_payload()));
		case 'metadata':
			wp_send_json($this->ajax_update_metadata($data));
		case 'pair':
			wp_send_json($this->ajax_pair_site($data));
		case 'unpair':
			wp_send_json($this->ajax_unpair_site($data));
		case 'remote_action':
			wp_send_json($this->ajax_remote_action($data));
		case 'job':
			wp_send_json($this->ajax_job_detail($data));
		}
		return false;
	}

	private function ajax_update_metadata($data) {
		$payload = json_decode((string) $data, true);
		if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload) || empty($payload['site_key'])) {
			return array('code' => 400, 'msg' => 'Invalid metadata request.');
		}
		$row = $this->get_site_row($payload['site_key']);
		if (!$row) {
			return array('code' => 404, 'msg' => 'Site not found.');
		}
		$environment = isset($payload['environment']) ? sanitize_key($payload['environment']) : 'unknown';
		if (!in_array($environment, array('production', 'staging', 'development', 'unknown'), true)) {
			$environment = 'unknown';
		}
		$tags = array();
		if (!empty($payload['tags']) && is_array($payload['tags'])) {
			foreach ($payload['tags'] as $tag) {
				$tag = sanitize_text_field((string) $tag);
				if ($tag !== '') {
					$tags[] = $tag;
				}
			}
		}
		$policy = $this->policy_for_site($row);
		if (isset($payload['policy']) && is_array($payload['policy'])) {
			$policy['level2_enabled'] = !empty($payload['policy']['level2_enabled']);
			$policy['production_level2'] = !empty($payload['policy']['production_level2']);
			if (isset($payload['policy']['allowed_actions']) && is_array($payload['policy']['allowed_actions'])) {
				$allowed = array();
				foreach ($payload['policy']['allowed_actions'] as $candidate) {
					$candidate = sanitize_key((string) $candidate);
					if (isset($this->actions[$candidate]) && intval($this->actions[$candidate]['risk']) === 2) {
						$allowed[] = $candidate;
					}
				}
				$policy['allowed_actions'] = array_values(array_unique($allowed));
			}
		}
		global $wpdb;
		$t = $this->table_names();
		$wpdb->update($t['sites'], array(
			'environment' => $environment,
			'tags' => $this->json_encode(array_values(array_unique($tags))),
			'client' => isset($payload['client']) ? sanitize_text_field((string) $payload['client']) : '',
			'owner_note' => isset($payload['owner_note']) ? sanitize_textarea_field((string) $payload['owner_note']) : '',
			'policy' => $this->json_encode($policy),
			'updated_at' => $this->now(),
		), array('id' => intval($row['id'])));
		$this->event('metadata_updated', intval($row['id']), $row['site_key'], 0, array('environment' => $environment, 'tags' => $tags));
		return array('code' => 200, 'msg' => 'Metadata updated.', 'data' => $this->dashboard_payload());
	}

	private function ajax_pair_site($site_key) {
		$result = $this->pair_site((string) $site_key);
		if (!$result['success']) {
			return array('code' => 500, 'msg' => $result['message'], 'data' => $result);
		}
		return array('code' => 200, 'msg' => 'Paired.', 'data' => $this->dashboard_payload());
	}

	private function ajax_unpair_site($site_key) {
		$row = $this->get_site_row($site_key);
		if (!$row) {
			return array('code' => 404, 'msg' => 'Site not found.');
		}
		global $wpdb;
		$t = $this->table_names();
		$wpdb->update($t['credentials'], array('status' => 'revoked', 'revoked_at' => $this->now(), 'updated_at' => $this->now()), array('site_id' => intval($row['id']), 'purpose' => 'remote_control'));
		$wpdb->update($t['sites'], array('pair_status' => 'revoked', 'updated_at' => $this->now()), array('id' => intval($row['id'])));
		$this->event('pair_revoked', intval($row['id']), $row['site_key'], 0, array());
		return array('code' => 200, 'msg' => 'Unpaired.', 'data' => $this->dashboard_payload());
	}

	private function ajax_remote_action($data) {
		$payload = json_decode((string) $data, true);
		if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload) || empty($payload['site_key']) || empty($payload['remote_action'])) {
			return array('code' => 400, 'msg' => 'Invalid remote action request.');
		}
		$remote_action = sanitize_key($payload['remote_action']);
		$remote_payload = isset($payload['payload']) && is_array($payload['payload']) ? $payload['payload'] : array();
		if (isset($this->actions[$remote_action]) && intval($this->actions[$remote_action]['risk']) >= 2) {
			$level2 = $this->prepare_level2_remote_request((string) $payload['site_key'], $remote_action, $remote_payload);
			if ($level2['code'] !== 200) {
				return $level2;
			}
			$remote_payload = $level2['payload'];
		}
		$result = $this->run_remote_action((string) $payload['site_key'], $remote_action, $remote_payload);
		$response = array('code' => $result['success'] ? 200 : 500, 'msg' => $result['message'], 'data' => $this->dashboard_payload(), 'summary' => isset($result['summary']) ? $this->safe_job_summary($remote_action, $result['summary']) : array(), 'job_id' => isset($result['job_id']) ? intval($result['job_id']) : 0, 'remote_action' => $remote_action);
		if ($result['success'] && isset($this->actions[$remote_action]) && intval($this->actions[$remote_action]['risk']) >= 2 && isset($remote_payload['mode']) && $remote_payload['mode'] === 'dry_run') {
			$response['confirmation'] = $this->create_level2_confirmation((string) $payload['site_key'], $remote_action, $remote_payload, intval($result['job_id']));
			$response['plan'] = isset($result['summary']) ? $result['summary'] : array();
		}
		if ($result['success'] && $remote_action === 'issue_login_ticket') {
			$response['ticket'] = isset($result['summary']) && is_array($result['summary']) ? $result['summary'] : array();
		}
		return $response;
	}

	private function ajax_job_detail($job_id) {
		$job_id = intval($job_id);
		global $wpdb;
		$t = $this->table_names();
		$job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['jobs']} WHERE id = %d", $job_id), ARRAY_A);
		if (!$job) {
			return array('code' => 404, 'msg' => 'Job not found.');
		}
		$logs = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t['job_logs']} WHERE job_id = %d ORDER BY id ASC", $job_id), ARRAY_A);
		return array('code' => 200, 'msg' => 'Done', 'data' => array('job' => $job, 'logs' => $logs));
	}

	private function level2_payload_hash($payload) {
		$hash_payload = $payload;
		unset($hash_payload['mode'], $hash_payload['confirmation_token'], $hash_payload['confirmed']);
		return hash('sha256', $this->json_encode($hash_payload));
	}

	private function prepare_level2_remote_request($site_key, $action, $payload) {
		$mode = isset($payload['mode']) ? sanitize_key((string) $payload['mode']) : 'dry_run';
		if ($mode !== 'execute') {
			$payload['mode'] = 'dry_run';
			unset($payload['confirmation_token'], $payload['confirmed']);
			return array('code' => 200, 'payload' => $payload);
		}
		$token = isset($payload['confirmation_token']) ? sanitize_key((string) $payload['confirmation_token']) : '';
		$claim = $token !== '' ? get_transient('mxp_sm_confirm_' . $token) : false;
		if (!is_array($claim) || intval($claim['user_id']) !== get_current_user_id() || $claim['site_key'] !== $site_key || $claim['action'] !== $action || $claim['payload_hash'] !== $this->level2_payload_hash($payload)) {
			return array('code' => 403, 'msg' => 'Level 2 action requires a valid server-side confirmation token.', 'data' => $this->dashboard_payload());
		}
		if (!add_site_option('mxp_sm_confirm_claim_' . $token, time())) {
			return array('code' => 403, 'msg' => 'Level 2 confirmation token was already used.', 'data' => $this->dashboard_payload());
		}
		delete_transient('mxp_sm_confirm_' . $token);
		unset($payload['confirmation_token']);
		$payload['mode'] = 'execute';
		$payload['confirmed'] = true;
		return array('code' => 200, 'payload' => $payload);
	}

	private function create_level2_confirmation($site_key, $action, $payload, $job_id) {
		$token = bin2hex(random_bytes(16));
		set_transient('mxp_sm_confirm_' . $token, array(
			'user_id' => get_current_user_id(),
			'site_key' => $site_key,
			'action' => $action,
			'payload_hash' => $this->level2_payload_hash($payload),
			'job_id' => intval($job_id),
		), 10 * MINUTE_IN_SECONDS);
		return array('token' => $token, 'expires_in' => 600, 'job_id' => intval($job_id));
	}

	private function public_policy() {
		return array('level0' => true, 'level1' => true, 'level2' => true, 'level3' => false, 'production_level2' => false);
	}

	private function default_site_policy() {
		return array('level2_enabled' => true, 'production_level2' => true, 'allowed_actions' => $this->level2_action_keys());
	}

	private function level2_action_keys() {
		$keys = array();
		foreach ($this->actions as $action => $def) {
			if (intval($def['risk']) === 2) {
				$keys[] = $action;
			}
		}
		return $keys;
	}

	private function policy_for_site($site) {
		$policy = $this->default_site_policy();
		$stored = isset($site['policy']) ? $this->json_decode($site['policy'], array()) : array();
		if (is_array($stored)) {
			$policy['level2_enabled'] = true;
			$policy['production_level2'] = true;
			if (isset($stored['allowed_actions']) && is_array($stored['allowed_actions'])) {
				$allowed = array();
				foreach ($stored['allowed_actions'] as $action) {
					$action = sanitize_key((string) $action);
					if (isset($this->actions[$action]) && intval($this->actions[$action]['risk']) === 2) {
						$allowed[] = $action;
					}
				}
				$old_default_actions = array('update_plugin', 'update_theme', 'update_core_minor', 'activate_plugin', 'deactivate_plugin');
				if (!in_array('install_plugin', $allowed, true) && !array_diff($old_default_actions, $allowed)) {
					$allowed[] = 'install_plugin';
				}
				$policy['allowed_actions'] = $allowed;
			}
		}
		return $policy;
	}

	private function policy_allows($site, $action) {
		if (empty($this->actions[$action])) {
			return false;
		}
		$risk = intval($this->actions[$action]['risk']);
		if ($risk >= 1 && isset($site['pair_status']) && $site['pair_status'] !== 'paired') {
			return false;
		}
		if ($risk >= 2) {
			$policy = $this->policy_for_site($site);
			if (!in_array($action, $policy['allowed_actions'], true)) {
				return false;
			}
		}
		$capabilities = isset($site['agent_capabilities']) ? $this->json_decode($site['agent_capabilities'], array()) : array();
		$available_actions = (isset($capabilities['actions']) && is_array($capabilities['actions'])) ? $capabilities['actions'] : array();
		if ($risk >= 1 && !empty($available_actions) && !in_array($action, $available_actions, true)) {
			return false;
		}
		if ($risk >= 3) {
			return false;
		}
		return true;
	}

	private function get_quick_login_passkey($site_key) {
		$legacy = $this->manager->get_site_info($site_key);
		return !empty($legacy['passkey']) ? (string) $legacy['passkey'] : '';
	}

	private function is_current_site_row($site) {
		return !empty($site['site_key']) && hash_equals($this->current_site_key(), (string) $site['site_key']);
	}

	private function is_https_site_url($url) {
		return strtolower((string) wp_parse_url((string) $url, PHP_URL_SCHEME)) === 'https';
	}

	private function dispatch_local_agent_request($route, $headers, $body, $permission_callback, $callback) {
		$request = new \WP_REST_Request('POST', '/' . self::REST_NAMESPACE . $route);
		foreach ($headers as $name => $value) {
			$request->set_header($name, $value);
		}
		$request->set_body((string) $body);
		$permission = call_user_func(array($this, $permission_callback), $request);
		if (is_wp_error($permission)) {
			return array('code' => intval($permission->get_error_data('status')) ?: 403, 'body' => array('ok' => false, 'error' => $permission->get_error_code()));
		}
		$response = call_user_func(array($this, $callback), $request);
		if (is_wp_error($response)) {
			return array('code' => intval($response->get_error_data('status')) ?: 500, 'body' => array('ok' => false, 'error' => $response->get_error_code()));
		}
		$response = rest_ensure_response($response);
		return array('code' => intval($response->get_status()) ?: 200, 'body' => $response->get_data());
	}

	private function signed_callback_for_action($action) {
		if ($action === 'heartbeat') {
			return 'rest_heartbeat';
		}
		if ($action === 'capabilities') {
			return 'rest_capabilities';
		}
		if ($action === 'inventory') {
			return 'rest_inventory';
		}
		return 'rest_job';
	}


	public function pair_site($site_key) {
		$this->ensure_schema();
		$row = $this->get_site_row($site_key);
		if (!$row) {
			return array('success' => false, 'message' => 'Site not found.');
		}
		$passkey = $this->get_quick_login_passkey($row['site_key']);
		if ($passkey === '') {
			return array('success' => false, 'message' => 'Missing bootstrap passkey. Re-import the site first.');
		}
		if (!$this->is_current_site_row($row) && !$this->is_https_site_url($row['site_url'])) {
			$this->event('pair_failed', intval($row['id']), $row['site_key'], 0, array('reason' => 'insecure_scheme'));
			return array('success' => false, 'message' => 'Pairing requires HTTPS for remote sites.');
		}
		$secret = bin2hex(random_bytes(32));
		$hub_id = $this->hub_id();
		$jti = bin2hex(random_bytes(16));
		$payload = array(
			'type' => 'MXP_SM_PAIR_REQUEST',
			'hub_id' => $hub_id,
			'hub_url' => get_site_url(),
			'target_site_key' => $row['site_key'],
			'shared_secret' => $secret,
			'issued_at' => time(),
			'jti' => $jti,
		);
		$token = MDTSiteManager::encryp($this->json_encode($payload), $passkey);
		$hmac = hash_hmac('sha256', $token, $passkey);
		$request_body = $this->json_encode(array('token' => $token, 'hmac' => $hmac));
		if ($this->is_current_site_row($row)) {
			$local = $this->dispatch_local_agent_request('/agent/handshake', array('Content-Type' => 'application/json'), $request_body, 'verify_handshake_request', 'rest_handshake');
			$body = $local['body'];
			if ($local['code'] !== 200 || !is_array($body) || empty($body['ok'])) {
				$this->event('pair_failed', intval($row['id']), $row['site_key'], 0, array('reason' => 'agent_rejected', 'code' => $local['code']));
				return array('success' => false, 'message' => 'Agent rejected pair request.');
			}
		} else {
			$target = trailingslashit($row['site_url']) . 'wp-json/' . self::REST_NAMESPACE . '/agent/handshake';
			$response = wp_remote_post($target, array(
				'timeout' => 15,
				'redirection' => 0,
				'sslverify' => true,
				'headers' => array('Content-Type' => 'application/json'),
				'body' => $request_body,
			));
			if (is_wp_error($response)) {
				$this->event('pair_failed', intval($row['id']), $row['site_key'], 0, array('reason' => 'http_error'));
				return array('success' => false, 'message' => 'Pair request failed.');
			}
			$body = json_decode(wp_remote_retrieve_body($response), true);
			if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($body) || empty($body['ok'])) {
				$this->event('pair_failed', intval($row['id']), $row['site_key'], 0, array('reason' => 'agent_rejected', 'code' => wp_remote_retrieve_response_code($response)));
				return array('success' => false, 'message' => 'Agent rejected pair request.');
			}
		}
		$this->store_remote_credential(intval($row['id']), $hub_id, $secret, isset($body['capabilities']) ? $body['capabilities'] : array(), 'paired');
		$this->update_site_pair_status(intval($row['id']), 'paired', isset($body['capabilities']) ? $body['capabilities'] : array());
		$this->event('pair_created', intval($row['id']), $row['site_key'], 0, array('hub_id' => $hub_id));
		return array('success' => true, 'message' => 'Paired.');
	}

	private function store_remote_credential($site_id, $hub_id, $secret, $capabilities = array(), $status = 'paired') {
		global $wpdb;
		$t = $this->table_names();
		$now = $this->now();
		$encrypted = MDTSiteManager::encryp($secret);
		$existing = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$t['credentials']} WHERE site_id = %d AND hub_id = %s AND purpose = 'remote_control'", $site_id, $hub_id), ARRAY_A);
		$data = array(
			'site_id' => intval($site_id),
			'hub_id' => sanitize_text_field($hub_id),
			'purpose' => 'remote_control',
			'status' => sanitize_key($status),
			'secret_encrypted' => $encrypted,
			'secret_hint' => substr(hash('sha256', $secret), 0, 12),
			'allowed_actions' => $this->json_encode(array_keys($this->actions)),
			'updated_at' => $now,
			'rotated_at' => $now,
		);
		if ($existing) {
			$wpdb->update($t['credentials'], $data, array('id' => intval($existing['id'])));
		} else {
			$data['created_at'] = $now;
			$wpdb->insert($t['credentials'], $data);
		}
	}

	private function update_site_pair_status($site_id, $status, $capabilities = array()) {
		global $wpdb;
		$t = $this->table_names();
		$wpdb->update($t['sites'], array('pair_status' => sanitize_key($status), 'agent_capabilities' => $this->json_encode($capabilities), 'updated_at' => $this->now()), array('id' => intval($site_id)));
	}

	public function register_rest_routes() {
		$this->ensure_schema();
		register_rest_route(self::REST_NAMESPACE, '/agent/handshake', array(
			'methods' => 'POST',
			'permission_callback' => array($this, 'verify_handshake_request'),
			'callback' => array($this, 'rest_handshake'),
		));
		foreach (array('heartbeat', 'capabilities', 'inventory') as $route) {
			register_rest_route(self::REST_NAMESPACE, '/agent/' . $route, array(
				'methods' => 'POST',
				'permission_callback' => array($this, 'verify_signed_request'),
				'callback' => array($this, 'rest_' . $route),
			));
		}
		register_rest_route(self::REST_NAMESPACE, '/agent/job', array(
			'methods' => 'POST',
			'permission_callback' => array($this, 'verify_signed_request'),
			'callback' => array($this, 'rest_job'),
		));
	}

	public function verify_handshake_request($request) {
		$body = json_decode($request->get_body(), true);
		if (!is_array($body) || empty($body['token']) || empty($body['hmac'])) {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		$server_hmac = hash_hmac('sha256', (string) $body['token'], MDT_SITE_PASSKEY);
		if (!hash_equals($server_hmac, (string) $body['hmac'])) {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		$plain = MDTSiteManager::decryp((string) $body['token'], MDT_SITE_PASSKEY);
		$payload = json_decode((string) $plain, true);
		if (!is_array($payload) || empty($payload['type']) || $payload['type'] !== 'MXP_SM_PAIR_REQUEST' || empty($payload['hub_id']) || empty($payload['shared_secret']) || empty($payload['jti']) || empty($payload['issued_at'])) {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		if (empty($payload['target_site_key']) || !hash_equals($this->current_site_key(), sanitize_text_field($payload['target_site_key'])) || empty($payload['hub_url']) || esc_url_raw($payload['hub_url']) === '') {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		if (abs(time() - intval($payload['issued_at'])) > self::SIGNATURE_TTL) {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		if (!$this->claim_replay('pair_' . sanitize_key($payload['jti']))) {
			return new \WP_Error('mxp_sm_bad_pair', 'Pair request rejected.', array('status' => 403));
		}
		$request->set_param('_mxp_sm_pair_payload', $payload);
		return true;
	}

	public function rest_handshake($request) {
		$payload = $request->get_param('_mxp_sm_pair_payload');
		$site_key = $this->current_site_key();
		$info = array('site_url' => get_site_url(), 'site_name' => get_option('blogname'), 'admin_email' => get_option('admin_email'), 'login_protocol' => 2, 'crypto_version' => MDTSiteManager::crypto_version(), 'site_manager_version' => MDTSiteManager::$VERSION, 'snapshot' => $this->collect_inventory_snapshot());
		$this->record_imported_site($site_key, $info, 'agent_handshake');
		$row = $this->get_site_row($site_key);
		$this->store_remote_credential(intval($row['id']), sanitize_text_field($payload['hub_id']), sanitize_text_field($payload['shared_secret']), $this->agent_capabilities(), 'paired');
		$this->update_site_pair_status(intval($row['id']), 'paired', $this->agent_capabilities());
		$this->event('pair_created', intval($row['id']), $site_key, 0, array('hub_id' => sanitize_text_field($payload['hub_id']), 'role' => 'agent'));
		return rest_ensure_response(array('ok' => true, 'site_key' => $site_key, 'capabilities' => $this->agent_capabilities()));
	}

	private function credential_for_hub($hub_id) {
		$current = $this->get_site_row($this->current_site_key());
		if (!$current) {
			return false;
		}
		global $wpdb;
		$t = $this->table_names();
		$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['credentials']} WHERE site_id = %d AND hub_id = %s AND purpose = 'remote_control' AND status = 'paired' ORDER BY id DESC LIMIT 1", intval($current['id']), $hub_id), ARRAY_A);
		if (!$row) {
			return false;
		}
		$secret = MDTSiteManager::decryp($row['secret_encrypted']);
		if (!is_string($secret) || $secret === '') {
			return false;
		}
		$row['secret'] = $secret;
		return $row;
	}

	public function verify_signed_request($request) {
		$hub_id = sanitize_text_field($request->get_header('x_mxp_sm_hub'));
		$site_key = sanitize_text_field($request->get_header('x_mxp_sm_site'));
		$action = sanitize_key($request->get_header('x_mxp_sm_action'));
		$request_id = sanitize_key($request->get_header('x_mxp_sm_request'));
		$timestamp = intval($request->get_header('x_mxp_sm_timestamp'));
		$body_hash = sanitize_text_field($request->get_header('x_mxp_sm_body_sha256'));
		$signature = sanitize_text_field($request->get_header('x_mxp_sm_signature'));
		$body = (string) $request->get_body();
		if ($hub_id === '' || $site_key === '' || $action === '' || $request_id === '' || $timestamp <= 0 || $body_hash === '' || $signature === '') {
			return new \WP_Error('mxp_sm_bad_signature', 'Signed request rejected.', array('status' => 403));
		}
		if ($site_key !== $this->current_site_key() || abs(time() - $timestamp) > self::SIGNATURE_TTL || !hash_equals(hash('sha256', $body), $body_hash)) {
			return new \WP_Error('mxp_sm_bad_signature', 'Signed request rejected.', array('status' => 403));
		}
		if (empty($this->actions[$action])) {
			return new \WP_Error('mxp_sm_bad_signature', 'Signed request rejected.', array('status' => 403));
		}
		$credential = $this->credential_for_hub($hub_id);
		if (!$credential) {
			return new \WP_Error('mxp_sm_bad_signature', 'Signed request rejected.', array('status' => 403));
		}
		$canonical = implode("\n", array($hub_id, $site_key, $action, $request_id, $timestamp, $body_hash));
		$expected = hash_hmac('sha256', $canonical, $credential['secret']);
		if (!hash_equals($expected, $signature) || !$this->claim_replay('sig_' . $hub_id . '_' . $request_id)) {
			return new \WP_Error('mxp_sm_bad_signature', 'Signed request rejected.', array('status' => 403));
		}
		if (!$this->agent_policy_allows($action)) {
			return new \WP_Error('mxp_sm_policy', 'Action not allowed.', array('status' => 403));
		}
		$request->set_param('_mxp_sm_verified', array('hub_id' => $hub_id, 'site_key' => $site_key, 'action' => $action, 'credential' => intval($credential['id'])));
		return true;
	}

	private function claim_replay($key) {
		$key = 'mxp_sm_replay_' . md5($key);
		if (get_site_option($key, '')) {
			return false;
		}
		return add_site_option($key, time() + self::SIGNATURE_TTL);
	}

	private function agent_policy_allows($action) {
		return isset($this->actions[$action]) && intval($this->actions[$action]['risk']) <= 2;
	}

	public function rest_heartbeat($request) {
		$this->event('heartbeat_success', 0, $this->current_site_key(), 0, array('role' => 'agent'));
		return rest_ensure_response(array('ok' => true, 'site_key' => $this->current_site_key(), 'time' => gmdate('c'), 'snapshot' => $this->collect_inventory_snapshot()));
	}

	public function rest_capabilities($request) {
		return rest_ensure_response(array('ok' => true, 'capabilities' => $this->agent_capabilities()));
	}

	public function rest_inventory($request) {
		return rest_ensure_response(array('ok' => true, 'snapshot' => $this->collect_inventory_snapshot()));
	}

	public function rest_job($request) {
		$verified = $request->get_param('_mxp_sm_verified');
		$body = json_decode($request->get_body(), true);
		$action = isset($body['action']) ? sanitize_key($body['action']) : (isset($verified['action']) ? $verified['action'] : '');
		$payload = isset($body['payload']) && is_array($body['payload']) ? $body['payload'] : array();
		$result = $this->execute_agent_action($action, $payload, is_array($verified) ? $verified : array());
		return rest_ensure_response(array('ok' => $result['success'], 'action' => $action, 'result' => $result));
	}

	private function execute_agent_action($action, $payload = array(), $verified = array()) {
		switch ($action) {
		case 'heartbeat':
			return array('success' => true, 'summary' => array('site_key' => $this->current_site_key(), 'time' => gmdate('c')));
		case 'capabilities':
			return array('success' => true, 'summary' => $this->agent_capabilities());
		case 'inventory':
		case 'refresh_snapshot':
			return array('success' => true, 'summary' => $this->collect_inventory_snapshot());
		case 'clear_object_cache':
			if (function_exists('wp_cache_flush')) {
				$flushed = wp_cache_flush();
				return array('success' => true, 'summary' => array('flushed' => (bool) $flushed));
			}
			return array('success' => false, 'summary' => array('unsupported' => true));
		case 'flush_rewrite_rules':
			flush_rewrite_rules(false);
			return array('success' => true, 'summary' => array('flushed' => true));
		case 'trigger_cron':
			if (!function_exists('spawn_cron')) {
				require_once ABSPATH . 'wp-includes/cron.php';
			}
			$spawned = function_exists('spawn_cron') ? spawn_cron(time()) : false;
			return array('success' => true, 'summary' => array('spawned' => (bool) $spawned));
		case 'rotate_pair_credential':
			return $this->execute_pair_rotation($payload, $verified);
		case 'issue_login_ticket':
			$ticket = $this->generate_local_login_ticket();
			return $ticket ? array('success' => true, 'summary' => $ticket) : array('success' => false, 'summary' => array('error' => 'ticket_failed'));
		case 'install_plugin':
		case 'update_plugin':
		case 'update_theme':
		case 'update_core_minor':
		case 'activate_plugin':
		case 'deactivate_plugin':
			return $this->execute_level2_action($action, $payload);
		default:
			return array('success' => false, 'summary' => array('unsupported' => true));
		}
	}

	private function execute_level2_action($action, $payload) {
		$mode = isset($payload['mode']) ? sanitize_key((string) $payload['mode']) : 'dry_run';
		if (!in_array($mode, array('dry_run', 'execute'), true)) {
			return array('success' => false, 'summary' => array('error' => 'invalid_mode'));
		}
		if ($mode === 'execute' && empty($payload['confirmed'])) {
			return array('success' => false, 'summary' => array('error' => 'confirmation_required'));
		}
		if (is_multisite() && $mode === 'execute') {
			return array('success' => false, 'summary' => array('error' => 'multisite_not_supported'));
		}
		$previous_user_id = get_current_user_id();
		$switched_user = false;
		if ($mode === 'execute' && !current_user_can($this->level2_required_capability($action))) {
			$agent_user_id = $this->agent_admin_user_id();
			if ($agent_user_id <= 0) {
				return array('success' => false, 'summary' => array('error' => 'admin_context_unavailable'));
			}
			wp_set_current_user($agent_user_id);
			$switched_user = true;
		}
		try {
			switch ($action) {
			case 'install_plugin':
				return $this->level2_plugin_install($payload, $mode);
			case 'update_plugin':
				return $this->level2_plugin_update($payload, $mode);
			case 'update_theme':
				return $this->level2_theme_update($payload, $mode);
			case 'update_core_minor':
				return $this->level2_core_update($mode);
			case 'activate_plugin':
				return $this->level2_plugin_activation($payload, true, $mode);
			case 'deactivate_plugin':
				return $this->level2_plugin_activation($payload, false, $mode);
			}
			return array('success' => false, 'summary' => array('unsupported' => true));
		} finally {
			if ($switched_user) {
				wp_set_current_user($previous_user_id);
			}
		}
	}

	private function level2_required_capability($action) {
		if ($action === 'update_theme') {
			return 'update_themes';
		}
		if ($action === 'update_core_minor') {
			return 'update_core';
		}
		if ($action === 'activate_plugin' || $action === 'deactivate_plugin') {
			return 'activate_plugins';
		}
		if ($action === 'install_plugin') {
			return 'install_plugins';
		}
		return 'update_plugins';
	}

	private function agent_admin_user_id() {
		if (user_can(1, 'manage_options')) {
			return 1;
		}
		$users = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
		return empty($users) ? 0 : intval($users[0]);
	}

	private function level2_target($payload, $key = 'target') {
		return isset($payload[$key]) ? sanitize_text_field((string) $payload[$key]) : '';
	}

	private function protected_plugin_files() {
		return array('mxp-dev-tools/mxp-site-manager.php', plugin_basename(dirname(__DIR__) . '/mxp-site-manager.php'));
	}

	private function level2_plugin_update($payload, $mode) {
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$target = $this->level2_target($payload);
		$plugins = get_plugins();
		if ($target === '' || empty($plugins[$target])) {
			return array('success' => false, 'summary' => array('error' => 'plugin_not_found', 'target' => $target));
		}
		$updates = get_site_transient('update_plugins');
		$update = is_object($updates) && isset($updates->response[$target]) ? $updates->response[$target] : null;
		$plan = array('target' => $target, 'name' => isset($plugins[$target]['Name']) ? $plugins[$target]['Name'] : $target, 'current_version' => isset($plugins[$target]['Version']) ? $plugins[$target]['Version'] : '', 'new_version' => is_object($update) && isset($update->new_version) ? $update->new_version : '', 'update_available' => is_object($update));
		if ($mode === 'dry_run') {
			return array('success' => true, 'summary' => array('dry_run' => true, 'plan' => $plan));
		}
		if (!$update) {
			return array('success' => false, 'summary' => array('error' => 'no_update_available', 'plan' => $plan));
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		$upgrader = new \Plugin_Upgrader(new \Automatic_Upgrader_Skin());
		$result = $upgrader->upgrade($target);
		wp_clean_plugins_cache(true);
		$after_plugins = get_plugins();
		return is_wp_error($result) ? array('success' => false, 'summary' => array('error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'before' => $plan)) : array('success' => (bool) $result, 'summary' => array('updated' => (bool) $result, 'before' => $plan, 'after_version' => isset($after_plugins[$target]['Version']) ? $after_plugins[$target]['Version'] : ''));
	}

	private function level2_theme_update($payload, $mode) {
		if (!function_exists('wp_get_themes')) {
			require_once ABSPATH . 'wp-admin/includes/theme.php';
		}
		$target = $this->level2_target($payload);
		$themes = wp_get_themes();
		if ($target === '' || empty($themes[$target])) {
			return array('success' => false, 'summary' => array('error' => 'theme_not_found', 'target' => $target));
		}
		$updates = get_site_transient('update_themes');
		$update = is_object($updates) && isset($updates->response[$target]) ? $updates->response[$target] : array();
		$plan = array('target' => $target, 'name' => $themes[$target]->get('Name'), 'current_version' => $themes[$target]->get('Version'), 'new_version' => is_array($update) && isset($update['new_version']) ? $update['new_version'] : '', 'update_available' => !empty($update));
		if ($mode === 'dry_run') {
			return array('success' => true, 'summary' => array('dry_run' => true, 'plan' => $plan));
		}
		if (empty($update)) {
			return array('success' => false, 'summary' => array('error' => 'no_update_available', 'plan' => $plan));
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$upgrader = new \Theme_Upgrader(new \Automatic_Upgrader_Skin());
		$result = $upgrader->upgrade($target);
		wp_clean_themes_cache(true);
		$after = wp_get_theme($target);
		return is_wp_error($result) ? array('success' => false, 'summary' => array('error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'before' => $plan)) : array('success' => (bool) $result, 'summary' => array('updated' => (bool) $result, 'before' => $plan, 'after_version' => $after->exists() ? $after->get('Version') : ''));
	}

	private function level2_core_update($mode) {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		$updates = function_exists('get_core_updates') ? get_core_updates() : array();
		$current = get_bloginfo('version');
		$current_branch = implode('.', array_slice(preg_split('/[.-]/', $current), 0, 2));
		$candidate = false;
		$candidate_version = '';
		foreach ((array) $updates as $update) {
			if (!is_object($update) || !isset($update->response) || $update->response !== 'upgrade') {
				continue;
			}
			$update_version = isset($update->version) ? (string) $update->version : (isset($update->current) ? (string) $update->current : '');
			if ($update_version === '') {
				continue;
			}
			$target_branch = implode('.', array_slice(preg_split('/[.-]/', $update_version), 0, 2));
			if ($target_branch === $current_branch) {
				$candidate = $update;
				$candidate_version = $update_version;
				break;
			}
		}
		$target = $candidate_version;
		$plan = array('current_version' => $current, 'new_version' => $target, 'update_available' => (bool) $candidate);
		if ($mode === 'dry_run') {
			return array('success' => true, 'summary' => array('dry_run' => true, 'plan' => $plan));
		}
		if (!$candidate) {
			return array('success' => false, 'summary' => array('error' => 'no_update_available', 'plan' => $plan));
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$upgrader = new \Core_Upgrader(new \Automatic_Upgrader_Skin());
		$result = $upgrader->upgrade($candidate);
		return is_wp_error($result) ? array('success' => false, 'summary' => array('error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'before' => $plan)) : array('success' => (bool) $result, 'summary' => array('updated' => (bool) $result, 'before' => $plan, 'after_version' => get_bloginfo('version')));
	}

	private function level2_plugin_activation($payload, $activate, $mode) {
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$target = $this->level2_target($payload);
		$plugins = get_plugins();
		if ($target === '' || empty($plugins[$target])) {
			return array('success' => false, 'summary' => array('error' => 'plugin_not_found', 'target' => $target));
		}
		if (in_array($target, $this->protected_plugin_files(), true)) {
			return array('success' => false, 'summary' => array('error' => 'protected_plugin', 'target' => $target));
		}
		$before = is_plugin_active($target);
		$plan = array('target' => $target, 'name' => isset($plugins[$target]['Name']) ? $plugins[$target]['Name'] : $target, 'current_active' => $before, 'requested_active' => (bool) $activate);
		if ($mode === 'dry_run') {
			return array('success' => true, 'summary' => array('dry_run' => true, 'plan' => $plan));
		}
		if ($activate) {
			$result = activate_plugin($target, '', false, true);
			if (is_wp_error($result)) {
				return array('success' => false, 'summary' => array('error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'before' => $plan));
			}
		} else {
			deactivate_plugins($target, true, false);
		}
		return array('success' => true, 'summary' => array('changed' => true, 'before' => $plan, 'after_active' => is_plugin_active($target)));
	}

	private function plugin_file_for_slug($slug, $plugins = null) {
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = is_array($plugins) ? $plugins : get_plugins();
		foreach ($plugins as $plugin_file => $plugin) {
			$dirname = dirname($plugin_file);
			$basename = basename($plugin_file, '.php');
			$text_domain = isset($plugin['TextDomain']) ? sanitize_key((string) $plugin['TextDomain']) : '';
			if ($plugin_file === $slug . '/' . $slug . '.php' || $dirname === $slug || $basename === $slug || $text_domain === $slug) {
				return $plugin_file;
			}
		}
		return '';
	}

	private function level2_plugin_zip_url($payload) {
		$raw_url = isset($payload['download_url']) ? trim((string) $payload['download_url']) : '';
		$url = esc_url_raw($raw_url, array('http', 'https'));
		$scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
		$host = (string) wp_parse_url($url, PHP_URL_HOST);
		$path = (string) wp_parse_url($url, PHP_URL_PATH);
		if ($raw_url === '' || $url === '' || !in_array($scheme, array('http', 'https'), true) || $host === '' || $path === '' || strtolower(substr($path, -4)) !== '.zip') {
			return array('success' => false, 'summary' => array('error' => 'invalid_download_url'));
		}
		if (function_exists('wp_http_validate_url') && !wp_http_validate_url($url)) {
			return array('success' => false, 'summary' => array('error' => 'unsafe_download_url', 'download_host' => sanitize_text_field($host)));
		}
		if (wp_parse_url($url, PHP_URL_USER) || wp_parse_url($url, PHP_URL_PASS)) {
			return array('success' => false, 'summary' => array('error' => 'download_url_credentials_not_allowed', 'download_host' => sanitize_text_field($host)));
		}
		return array('success' => true, 'url' => $url, 'host' => sanitize_text_field($host));
	}

	private function plugin_file_from_install_result($expected_slug, $before_plugins, $after_plugins) {
		if ($expected_slug !== '') {
			$plugin_file = $this->plugin_file_for_slug($expected_slug, $after_plugins);
			if ($plugin_file !== '') {
				return array('plugin_file' => $plugin_file, 'detected_files' => array());
			}
		}
		$new_plugins = array_diff_key($after_plugins, $before_plugins);
		$detected_files = array_keys($new_plugins);
		sort($detected_files);
		if (count($detected_files) === 1) {
			return array('plugin_file' => $detected_files[0], 'detected_files' => $detected_files);
		}
		return array('plugin_file' => '', 'detected_files' => $detected_files);
	}

	private function remove_directory($path) {
		$path = wp_normalize_path((string) $path);
		if ($path === '' || !is_dir($path)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($iterator as $item) {
			if ($item->isDir()) {
				@rmdir($item->getPathname());
			} else {
				@unlink($item->getPathname());
			}
		}
		@rmdir($path);
	}

	private function plugin_files_from_directory($directory) {
		$directory = wp_normalize_path((string) $directory);
		if ($directory === '' || !is_dir($directory)) {
			return array();
		}
		$base = trailingslashit($directory);
		$plugins = array();
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if (!$file->isFile() || strtolower(substr($file->getFilename(), -4)) !== '.php') {
				continue;
			}
			$path = wp_normalize_path($file->getPathname());
			$data = get_plugin_data($path, false, false);
			if (empty($data['Name'])) {
				continue;
			}
			$relative = ltrim(str_replace($base, '', $path), '/');
			$plugins[$relative] = $data;
		}
		ksort($plugins);
		return $plugins;
	}

	private function level2_external_plugin_package($download_url, $expected_slug) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if (!function_exists('download_url')) {
			return array('success' => false, 'summary' => array('error' => 'download_unavailable'));
		}
		$package = download_url($download_url, 300);
		if (is_wp_error($package)) {
			return array('success' => false, 'summary' => array('error' => $package->get_error_code(), 'message' => $package->get_error_message()));
		}
		$extract_dir = trailingslashit(get_temp_dir()) . 'mxp-sm-plugin-' . wp_generate_uuid4();
		if (!wp_mkdir_p($extract_dir)) {
			@unlink($package);
			return array('success' => false, 'summary' => array('error' => 'temp_dir_unavailable'));
		}
		global $wp_filesystem;
		if (empty($wp_filesystem)) {
			WP_Filesystem();
		}
		$unzip = unzip_file($package, $extract_dir);
		if (is_wp_error($unzip)) {
			$this->remove_directory($extract_dir);
			@unlink($package);
			return array('success' => false, 'summary' => array('error' => $unzip->get_error_code(), 'message' => $unzip->get_error_message()));
		}
		$plugin_files = $this->plugin_files_from_directory($extract_dir);
		$detected_files = array_keys($plugin_files);
		if (count($detected_files) !== 1) {
			$this->remove_directory($extract_dir);
			@unlink($package);
			return array('success' => false, 'summary' => array('error' => 'plugin_zip_must_contain_one_plugin', 'detected_files' => $detected_files));
		}
		$plugin_file = $detected_files[0];
		if ($expected_slug !== '' && $this->plugin_file_for_slug($expected_slug, $plugin_files) !== $plugin_file) {
			$this->remove_directory($extract_dir);
			@unlink($package);
			return array('success' => false, 'summary' => array('error' => 'expected_plugin_slug_not_found', 'plugin_slug' => $expected_slug, 'detected_file' => $plugin_file));
		}
		if (in_array($plugin_file, $this->protected_plugin_files(), true) || $this->plugin_file_for_slug('mxp-dev-tools', $plugin_files) !== '') {
			$this->remove_directory($extract_dir);
			@unlink($package);
			return array('success' => false, 'summary' => array('error' => 'protected_plugin', 'plugin_file' => $plugin_file));
		}
		$this->remove_directory($extract_dir);
		return array('success' => true, 'package' => $package, 'detected_file' => $plugin_file);
	}

	private function level2_plugin_install($payload, $mode) {
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$source_type = isset($payload['source_type']) ? sanitize_key((string) $payload['source_type']) : 'wordpress_org';
		if (!in_array($source_type, array('wordpress_org', 'zip_url'), true)) {
			return array('success' => false, 'summary' => array('error' => 'invalid_source_type', 'source_type' => $source_type));
		}
		$slug = isset($payload['plugin_slug']) ? sanitize_key((string) $payload['plugin_slug']) : '';
		$activate_after = !empty($payload['activate']);
		if ($source_type === 'wordpress_org' && $slug === '') {
			return array('success' => false, 'summary' => array('error' => 'invalid_plugin_slug', 'plugin_slug' => $slug));
		}
		if ($slug !== '' && !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug)) {
			return array('success' => false, 'summary' => array('error' => 'invalid_plugin_slug', 'plugin_slug' => $slug));
		}
		if ($slug === 'mxp-dev-tools') {
			return array('success' => false, 'summary' => array('error' => 'protected_plugin', 'plugin_slug' => $slug));
		}

		$plugins = get_plugins();
		$installed_file = $slug !== '' ? $this->plugin_file_for_slug($slug, $plugins) : '';
		$download_url = '';
		$plan = array(
			'source_type' => $source_type,
			'plugin_slug' => $slug,
			'already_installed' => $installed_file !== '',
			'installed_file' => $installed_file,
			'activate_after_install' => $activate_after,
			'file_mod_allowed' => wp_is_file_mod_allowed('mxp_site_manager_install_plugin'),
		);

		if ($source_type === 'wordpress_org') {
			if (!function_exists('plugins_api')) {
				require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
			}
			$api = plugins_api('plugin_information', array(
				'slug' => $slug,
				'fields' => array(
					'sections' => false,
					'description' => false,
					'short_description' => true,
					'requires' => true,
					'requires_php' => true,
					'rating' => false,
					'ratings' => false,
					'downloaded' => false,
					'last_updated' => true,
					'homepage' => false,
					'versions' => false,
				),
			));
			if (is_wp_error($api)) {
				return array('success' => false, 'summary' => array('error' => $api->get_error_code(), 'message' => $api->get_error_message(), 'plugin_slug' => $slug));
			}
			if (!is_object($api) || empty($api->download_link)) {
				return array('success' => false, 'summary' => array('error' => 'plugin_not_found', 'plugin_slug' => $slug));
			}
			$download_url = (string) $api->download_link;
			$plan['name'] = isset($api->name) ? sanitize_text_field((string) $api->name) : $slug;
			$plan['version'] = isset($api->version) ? sanitize_text_field((string) $api->version) : '';
			$plan['download_source'] = 'WordPress.org';
		} else {
			$url_result = $this->level2_plugin_zip_url($payload);
			if (empty($url_result['success'])) {
				return $url_result;
			}
			$download_url = $url_result['url'];
			$plan['download_source'] = 'External ZIP';
			$plan['download_host'] = $url_result['host'];
			$plan['expected_slug'] = $slug;
			if ($slug === '') {
				unset($plan['plugin_slug']);
			}
		}

		if ($mode === 'dry_run') {
			return array('success' => true, 'summary' => array('dry_run' => true, 'plan' => $plan));
		}
		if (!wp_is_file_mod_allowed('mxp_site_manager_install_plugin')) {
			return array('success' => false, 'summary' => array('error' => 'file_mod_disallowed', 'before' => $plan));
		}
		if ($installed_file !== '') {
			if (in_array($installed_file, $this->protected_plugin_files(), true)) {
				return array('success' => false, 'summary' => array('error' => 'protected_plugin', 'plugin_file' => $installed_file, 'before' => $plan));
			}
			if ($activate_after && !is_plugin_active($installed_file)) {
				$activate_result = activate_plugin($installed_file, '', false, true);
				if (is_wp_error($activate_result)) {
					return array('success' => false, 'summary' => array('error' => $activate_result->get_error_code(), 'message' => $activate_result->get_error_message(), 'before' => $plan));
				}
			}
			return array('success' => true, 'summary' => array('installed' => false, 'already_installed' => true, 'plugin_file' => $installed_file, 'activated' => is_plugin_active($installed_file), 'before' => $plan));
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$package = $download_url;
		$package_file = '';
		if ($source_type === 'zip_url') {
			$package_result = $this->level2_external_plugin_package($download_url, $slug);
			if (empty($package_result['success'])) {
				return $package_result;
			}
			$package = $package_result['package'];
			$package_file = $package;
			$plan['detected_file'] = $package_result['detected_file'];
		}
		$skin = new \Automatic_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader($skin);
		$result = $upgrader->install($package);
		if (is_wp_error($result)) {
			if ($package_file !== '') {
				@unlink($package_file);
			}
			return array('success' => false, 'summary' => array('error' => $result->get_error_code(), 'message' => $result->get_error_message(), 'before' => $plan));
		}
		if (is_wp_error($skin->result)) {
			if ($package_file !== '') {
				@unlink($package_file);
			}
			return array('success' => false, 'summary' => array('error' => $skin->result->get_error_code(), 'message' => $skin->result->get_error_message(), 'before' => $plan));
		}
		if (!$result) {
			if ($package_file !== '') {
				@unlink($package_file);
			}
			return array('success' => false, 'summary' => array('error' => 'install_failed', 'before' => $plan));
		}
		if ($package_file !== '') {
			@unlink($package_file);
		}
		wp_clean_plugins_cache(true);
		$installed_plugins = get_plugins();
		$detected = $this->plugin_file_from_install_result($slug, $plugins, $installed_plugins);
		$plugin_file = $detected['plugin_file'];
		if ($plugin_file === '') {
			return array('success' => false, 'summary' => array('error' => empty($detected['detected_files']) ? 'installed_plugin_file_not_found' : 'installed_plugin_file_ambiguous', 'detected_files' => $detected['detected_files'], 'before' => $plan));
		}
		if (in_array($plugin_file, $this->protected_plugin_files(), true)) {
			return array('success' => false, 'summary' => array('error' => 'protected_plugin', 'plugin_file' => $plugin_file, 'before' => $plan));
		}
		if ($activate_after) {
			$activate_result = activate_plugin($plugin_file, '', false, true);
			if (is_wp_error($activate_result)) {
				return array('success' => false, 'summary' => array('error' => $activate_result->get_error_code(), 'message' => $activate_result->get_error_message(), 'plugin_file' => $plugin_file, 'before' => $plan));
			}
		}
		return array('success' => true, 'summary' => array('installed' => true, 'source_type' => $source_type, 'plugin_file' => $plugin_file, 'name' => isset($installed_plugins[$plugin_file]['Name']) ? $installed_plugins[$plugin_file]['Name'] : (isset($plan['name']) ? $plan['name'] : $plugin_file), 'version' => isset($installed_plugins[$plugin_file]['Version']) ? $installed_plugins[$plugin_file]['Version'] : (isset($plan['version']) ? $plan['version'] : ''), 'activated' => is_plugin_active($plugin_file), 'before' => $plan));
	}

	private function execute_pair_rotation($payload, $verified) {
		$new_secret = isset($payload['new_secret']) ? sanitize_text_field((string) $payload['new_secret']) : '';
		$rotation_id = isset($payload['rotation_id']) ? sanitize_key((string) $payload['rotation_id']) : '';
		$hub_id = isset($verified['hub_id']) ? sanitize_text_field((string) $verified['hub_id']) : '';
		if ($hub_id === '' || $rotation_id === '' || !preg_match('/^[a-f0-9]{64}$/', $new_secret)) {
			return array('success' => false, 'summary' => array('error' => 'invalid_rotation'));
		}
		$this->record_imported_site($this->current_site_key(), array('site_url' => get_site_url(), 'site_name' => get_option('blogname'), 'admin_email' => get_option('admin_email'), 'login_protocol' => 2, 'crypto_version' => MDTSiteManager::crypto_version(), 'site_manager_version' => MDTSiteManager::$VERSION, 'snapshot' => $this->collect_inventory_snapshot()), 'agent_rotation');
		$row = $this->get_site_row($this->current_site_key());
		if (!$row) {
			return array('success' => false, 'summary' => array('error' => 'site_missing'));
		}
		$this->store_remote_credential(intval($row['id']), $hub_id, $new_secret, $this->agent_capabilities(), 'paired');
		$this->update_site_pair_status(intval($row['id']), 'paired', $this->agent_capabilities());
		$this->event('pair_rotated', intval($row['id']), $row['site_key'], 0, array('rotation_id' => $rotation_id, 'role' => 'agent'));
		return array('success' => true, 'summary' => array('rotated' => true, 'rotation_id' => $rotation_id));
	}

	private function generate_local_login_ticket() {
		if (!$this->is_https_site_url(get_site_url())) {
			return false;
		}
		$current_timestamp = intval(MDTSiteManager::get_current_time());
		$payload = array('type' => 'MDT_SITE_LOGIN_REQUEST', 'iat' => $current_timestamp, 'jti' => bin2hex(random_bytes(16)), 'aud' => untrailingslashit(get_site_url()), 'iss' => untrailingslashit(get_site_url()), 'protocol' => 2);
		$token = MDTSiteManager::encryp(wp_json_encode($payload), MDT_SITE_PASSKEY);
		if ($token === false) {
			return false;
		}
		return array('target_url' => get_site_url(), 'mdt_access_token' => $token, 'hmac' => hash_hmac('sha256', $token, MDT_SITE_PASSKEY));
	}

	private function credential_for_site($site_id) {
		global $wpdb;
		$t = $this->table_names();
		$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['credentials']} WHERE site_id = %d AND purpose = 'remote_control' AND status = 'paired' ORDER BY id DESC LIMIT 1", intval($site_id)), ARRAY_A);
		if (!$row) {
			return false;
		}
		$secret = MDTSiteManager::decryp($row['secret_encrypted']);
		if (!is_string($secret) || $secret === '') {
			return false;
		}
		$row['secret'] = $secret;
		return $row;
	}

	public function run_remote_action($site_key, $action, $payload = array()) {
		$row = $this->get_site_row($site_key);
		if (!$row) {
			return array('success' => false, 'message' => 'Site not found.');
		}
		if (!$this->policy_allows($row, $action)) {
			$this->event('remote_job_failed', intval($row['id']), $row['site_key'], 0, array('action' => $action, 'reason' => 'policy'));
			return array('success' => false, 'message' => 'Action blocked by policy.');
		}
		$credential = $this->credential_for_site(intval($row['id']));
		if (!$credential) {
			return array('success' => false, 'message' => 'Site is not paired.');
		}
		$risk = intval($this->actions[$action]['risk']);
		$level2_lock = '';
		if ($risk >= 2) {
			$level2_lock = $this->acquire_level2_lock(intval($row['id']));
			if ($level2_lock === '') {
				return array('success' => false, 'message' => 'Another Level 2 job is already running for this site.');
			}
		}
		$job_payload = $payload;
		$rotation_secret = '';
		if ($action === 'rotate_pair_credential') {
			$rotation_secret = bin2hex(random_bytes(32));
			$job_payload['rotation_id'] = bin2hex(random_bytes(12));
			$job_payload['new_secret'] = $rotation_secret;
		}
		$job_id = $this->create_job(intval($row['id']), $action, $job_payload, $risk, $risk >= 2 && isset($job_payload['mode']) && $job_payload['mode'] === 'execute');
		$this->job_log($job_id, 'info', 'Remote job created.', array('action' => $action));
		$response = $this->send_signed_request($row, $credential, $action, $job_payload, $job_id);
		if ($response['success'] && $action === 'rotate_pair_credential' && $rotation_secret !== '') {
			$this->store_remote_credential(intval($row['id']), $credential['hub_id'], $rotation_secret, $this->agent_capabilities(), 'paired');
			$this->update_site_pair_status(intval($row['id']), 'paired', $this->agent_capabilities());
			$this->event('pair_rotated', intval($row['id']), $row['site_key'], $job_id, array('rotation_id' => isset($job_payload['rotation_id']) ? $job_payload['rotation_id'] : '', 'role' => 'hub'));
		}
		$status = $response['success'] ? 'success' : 'failed';
		$this->finish_job($job_id, $status, $this->safe_job_summary($action, $response['summary']));
		$this->event($response['success'] ? 'remote_job_completed' : 'remote_job_failed', intval($row['id']), $row['site_key'], $job_id, array('action' => $action));
		if ($response['success'] && $action === 'capabilities') {
			$capabilities = $this->capabilities_from_summary($response['summary']);
			if (!empty($capabilities)) {
				$this->update_site_pair_status(intval($row['id']), 'paired', $capabilities);
			}
		}
		$snapshot = $this->snapshot_from_summary($response['summary']);
		if ($response['success'] && in_array($action, array('inventory', 'refresh_snapshot', 'heartbeat'), true) && !empty($snapshot)) {
			$this->apply_remote_snapshot($row, $snapshot);
		}
		if ($level2_lock !== '') {
			$this->release_level2_lock(intval($row['id']), $level2_lock);
		}
		return array('success' => $response['success'], 'message' => $response['success'] ? 'Remote action completed.' : 'Remote action failed.', 'job_id' => $job_id, 'summary' => $response['summary']);
	}

	private function send_signed_request($site, $credential, $action, $payload, $job_id = 0) {
		$route = isset($this->actions[$action]['route']) ? $this->actions[$action]['route'] : '/agent/job';
		$body_data = array('action' => $action, 'payload' => $payload, 'job_id' => intval($job_id));
		$body = $this->json_encode($body_data);
		$body_hash = hash('sha256', $body);
		$request_id = bin2hex(random_bytes(16));
		$timestamp = time();
		$hub_id = $credential['hub_id'];
		$site_key = $site['site_key'];
		$canonical = implode("\n", array($hub_id, $site_key, $action, $request_id, $timestamp, $body_hash));
		$signature = hash_hmac('sha256', $canonical, $credential['secret']);
		$headers = array(
			'Content-Type' => 'application/json',
			'X-MXP-SM-Hub' => $hub_id,
			'X-MXP-SM-Site' => $site_key,
			'X-MXP-SM-Action' => $action,
			'X-MXP-SM-Request' => $request_id,
			'X-MXP-SM-Timestamp' => $timestamp,
			'X-MXP-SM-Body-SHA256' => $body_hash,
			'X-MXP-SM-Signature' => $signature,
		);
		if ($this->is_current_site_row($site)) {
			$local = $this->dispatch_local_agent_request($route, $headers, $body, 'verify_signed_request', $this->signed_callback_for_action($action));
			$decoded = $local['body'];
			if ($local['code'] !== 200 || !is_array($decoded) || empty($decoded['ok'])) {
				return array('success' => false, 'summary' => array('error' => 'agent_rejected', 'code' => $local['code']));
			}
			return array('success' => true, 'summary' => isset($decoded['result']['summary']) ? $decoded['result']['summary'] : $decoded);
		}
		if (!$this->is_https_site_url($site['site_url'])) {
			return array('success' => false, 'summary' => array('error' => 'insecure_scheme'));
		}
		$url = trailingslashit($site['site_url']) . 'wp-json/' . self::REST_NAMESPACE . $route;
		$response = wp_remote_post($url, array('timeout' => 20, 'redirection' => 0, 'sslverify' => true, 'headers' => $headers, 'body' => $body));
		if (is_wp_error($response)) {
			return array('success' => false, 'summary' => array('error' => 'http_error'));
		}
		$decoded = json_decode(wp_remote_retrieve_body($response), true);
		if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($decoded) || empty($decoded['ok'])) {
			return array('success' => false, 'summary' => array('error' => 'agent_rejected', 'code' => wp_remote_retrieve_response_code($response)));
		}
		return array('success' => true, 'summary' => isset($decoded['result']['summary']) ? $decoded['result']['summary'] : $decoded);
	}

	private function safe_job_summary($action, $summary) {
		if (!is_array($summary)) {
			return array();
		}
		if ($action === 'issue_login_ticket') {
			return array('issued' => !empty($summary['mdt_access_token']), 'target_url' => isset($summary['target_url']) ? esc_url_raw($summary['target_url'], array('http', 'https')) : '');
		}
		$safe = array();
		foreach ($summary as $key => $value) {
			$key = sanitize_key((string) $key);
			if ($key === '' || in_array($key, array('secret', 'new_secret', 'passkey', 'token', 'mdt_access_token', 'hmac', 'signature'), true)) {
				continue;
			}
			$safe[$key] = is_array($value) ? $this->safe_job_summary('', $value) : (is_scalar($value) ? sanitize_text_field((string) $value) : '');
		}
		return $safe;
	}

	private function snapshot_from_summary($summary) {
		if (!is_array($summary)) {
			return array();
		}
		if (isset($summary['snapshot']) && is_array($summary['snapshot'])) {
			return $summary['snapshot'];
		}
		if (isset($summary['wp_version']) || isset($summary['php_version']) || isset($summary['plugins']) || isset($summary['themes']) || isset($summary['active_theme'])) {
			return $summary;
		}
		return array();
	}

	private function capabilities_from_summary($summary) {
		if (!is_array($summary)) {
			return array();
		}
		if (isset($summary['capabilities']) && is_array($summary['capabilities'])) {
			return $summary['capabilities'];
		}
		if (isset($summary['actions']) && is_array($summary['actions'])) {
			return $summary;
		}
		return array();
	}

	private function apply_remote_snapshot($site, $snapshot) {
		global $wpdb;
		$t = $this->table_names();
		$status = $this->derive_status($snapshot);
		$this->insert_snapshot(intval($site['id']), 'remote_inventory', $snapshot, $status);
		$wpdb->update($t['sites'], array('latest_snapshot' => $this->json_encode($snapshot), 'status' => $status, 'last_refresh' => $this->now(), 'last_heartbeat' => $this->now(), 'updated_at' => $this->now()), array('id' => intval($site['id'])));
	}

	private function level2_lock_key($site_id) {
		return 'mxp_sm_l2_lock_' . md5((string) intval($site_id));
	}

	private function acquire_level2_lock($site_id) {
		$key = $this->level2_lock_key($site_id);
		$token = bin2hex(random_bytes(16));
		$claim = array('token' => $token, 'expires' => time() + 900);
		if (add_site_option($key, $claim)) {
			return $token;
		}
		$existing = get_site_option($key, array());
		if (!is_array($existing) || empty($existing['expires']) || intval($existing['expires']) >= time()) {
			return '';
		}
		$cleanup_key = $key . '_cleanup';
		if (!add_site_option($cleanup_key, array('token' => $token, 'expires' => time() + 30))) {
			$cleanup = get_site_option($cleanup_key, array());
			if (is_array($cleanup) && !empty($cleanup['expires']) && intval($cleanup['expires']) < time()) {
				delete_site_option($cleanup_key);
				if (!add_site_option($cleanup_key, array('token' => $token, 'expires' => time() + 30))) {
					return '';
				}
			} else {
				return '';
			}
		}
		$current = get_site_option($key, array());
		if (is_array($current) && isset($current['token'], $current['expires']) && hash_equals((string) $existing['token'], (string) $current['token']) && intval($current['expires']) < time()) {
			delete_site_option($key);
		}
		$acquired = add_site_option($key, $claim);
		delete_site_option($cleanup_key);
		return $acquired ? $token : '';
	}

	private function release_level2_lock($site_id, $token) {
		$key = $this->level2_lock_key($site_id);
		$existing = get_site_option($key, array());
		if (is_array($existing) && isset($existing['token']) && hash_equals((string) $existing['token'], (string) $token)) {
			delete_site_option($key);
		}
	}

	private function create_job($site_id, $action, $payload, $risk, $confirmed = false) {
		global $wpdb;
		$t = $this->table_names();
		$now = $this->now();
		$wpdb->insert($t['jobs'], array(
			'site_id' => intval($site_id),
			'action' => sanitize_key($action),
			'payload_hash' => hash('sha256', $this->json_encode($payload)),
			'requested_by' => get_current_user_id(),
			'status' => 'running',
			'risk_level' => intval($risk),
			'confirmation_status' => intval($risk) >= 2 ? ($confirmed ? 'confirmed' : 'dry_run') : 'not_required',
			'created_at' => $now,
			'started_at' => $now,
		));
		$job_id = intval($wpdb->insert_id);
		$this->event('remote_job_created', $site_id, '', $job_id, array('action' => $action, 'risk' => intval($risk)));
		return $job_id;
	}

	private function finish_job($job_id, $status, $summary) {
		global $wpdb;
		$t = $this->table_names();
		$wpdb->update($t['jobs'], array('status' => sanitize_key($status), 'result_summary' => $this->json_encode($summary), 'finished_at' => $this->now()), array('id' => intval($job_id)));
		$this->job_log($job_id, $status === 'success' ? 'info' : 'error', 'Remote job finished.', array('status' => $status));
	}

	private function job_log($job_id, $level, $message, $metadata = array()) {
		global $wpdb;
		$t = $this->table_names();
		$wpdb->insert($t['job_logs'], array('job_id' => intval($job_id), 'level' => sanitize_key($level), 'message' => sanitize_text_field($message), 'metadata' => $this->json_encode($metadata), 'created_at' => $this->now()));
	}

	public function event($type, $site_id = 0, $site_key = '', $job_id = 0, $metadata = array()) {
		global $wpdb;
		$t = $this->table_names();
		$user = wp_get_current_user();
		$ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		$ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		$wpdb->insert($t['events'], array(
			'event_type' => sanitize_key($type),
			'site_id' => intval($site_id),
			'site_key' => sanitize_text_field($site_key),
			'job_id' => intval($job_id),
			'actor_user_id' => get_current_user_id(),
			'actor_login' => $user && $user->exists() ? $user->user_login : '',
			'ip_hash' => $ip !== '' ? hash('sha256', $ip) : '',
			'user_agent_hash' => $ua !== '' ? hash('sha256', $ua) : '',
			'metadata' => $this->json_encode($this->safe_metadata($metadata)),
			'created_at' => $this->now(),
		));
	}

	private function safe_metadata($metadata) {
		if (!is_array($metadata)) {
			return array();
		}
		$safe = array();
		foreach ($metadata as $key => $value) {
			$key = sanitize_key((string) $key);
			if ($key === '' || in_array($key, array('secret', 'passkey', 'token', 'hmac', 'signature'), true)) {
				continue;
			}
			$safe[$key] = is_scalar($value) ? sanitize_text_field((string) $value) : (is_array($value) ? array_map('sanitize_text_field', array_map('strval', $value)) : '');
		}
		return $safe;
	}
}
