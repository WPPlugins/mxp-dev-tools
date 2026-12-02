<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSiteManagerConsoleStore {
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

}
