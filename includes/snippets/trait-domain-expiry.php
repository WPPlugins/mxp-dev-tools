<?php
/**
 * Domain expiry dashboard, observation, checking, and notifications.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSnippetsDomainExpiry {
	public function domain_expiry_observe_current_host() {
		if (!MDT_DOMAIN_EXPIRY_OBSERVE_HOSTS || !$this->domain_expiry_can_use_current_host() || !$this->domain_expiry_is_enabled() || !class_exists('\\MxpDevTools\\DomainExpiry\\DomainNormalizer')) {
			return;
		}
		$normalizer = new \MxpDevTools\DomainExpiry\DomainNormalizer();
		$host = $normalizer->host_from_input(wp_unslash($_SERVER['HTTP_HOST']));
		if (empty($host['ok']) || empty($host['ascii_host'])) {
			return;
		}
		$this->domain_expiry_repository()->record_observed_host($host['ascii_host']);
	}

	private function domain_expiry_can_use_current_host() {
		if (empty($_SERVER['HTTP_HOST'])) {
			return false;
		}
		if ((defined('WP_CLI') && WP_CLI) || PHP_SAPI === 'cli') {
			return false;
		}
		if (function_exists('wp_doing_cron') && wp_doing_cron()) {
			return false;
		}
		return true;
	}

	private function domain_expiry_user_can_manage() {
		if (is_multisite()) {
			return current_user_can('manage_network_options');
		}
		return current_user_can('manage_options');
	}

	public function domain_expiry_dashboard_setup() {
		if (!class_exists('\\MxpDevTools\\DomainExpiry\\DomainExpiryRepository') || !$this->domain_expiry_user_can_manage()) {
			return;
		}
		wp_add_dashboard_widget('mxp_domain_expiry_dashboard', __('Domain Expiration Status', 'mxp-dev-tools'), array($this, 'domain_expiry_dashboard_widget'), null, null, 'normal', 'high');
	}

	public function domain_expiry_dashboard_widget() {
		if (!$this->domain_expiry_user_can_manage()) {
			return;
		}
		$repository = $this->domain_expiry_repository();
		$results = $repository->get_results();
		$dashboard_results = $this->domain_expiry_dashboard_results($results);
		$observed_records = $repository->get_observed_host_records();
		$observed_url = wp_nonce_url(add_query_arg(array('action' => 'mxp_domain_expiry_observed_hosts'), admin_url('admin-post.php')), 'mxp_domain_expiry_observed_hosts');
		$enabled = $this->domain_expiry_is_enabled();
		$notice_days = $this->domain_expiry_notice_days();
		$notice_email = apply_filters('mxp_domain_expiry_notice_email', get_option('admin_email'));
		$next_cron = function_exists('wp_next_scheduled') ? wp_next_scheduled('mxp_domain_expiry_check_cron') : false;

		echo '<style>
			#mxp_domain_expiry_dashboard .inside{overflow:hidden}
			.mxp-domain-expiry-widget{max-width:100%;overflow:hidden}
			.mxp-domain-expiry-meta{display:grid;grid-template-columns:minmax(7em,auto) minmax(0,1fr);gap:6px 10px;margin:0 0 12px}
			.mxp-domain-expiry-meta dt{font-weight:600;color:#50575e}
			.mxp-domain-expiry-meta dd{margin:0;min-width:0;overflow-wrap:anywhere}
			.mxp-domain-expiry-actions{margin:0 0 12px}
			.mxp-domain-expiry-list{display:grid;gap:10px;margin:0}
			.mxp-domain-expiry-card{border:1px solid #dcdcde;border-radius:6px;background:#fff;padding:10px;min-width:0}
			.mxp-domain-expiry-card-header{display:flex;justify-content:space-between;gap:8px;align-items:flex-start;margin-bottom:8px}
			.mxp-domain-expiry-domain{font-weight:600;font-size:14px;line-height:1.35;min-width:0;overflow-wrap:anywhere}
			.mxp-domain-expiry-source{display:block;color:#646970;font-weight:400;font-size:12px;margin-top:2px}
			.mxp-domain-expiry-status{border-radius:999px;padding:2px 8px;background:#f0f0f1;color:#1d2327;font-size:12px;line-height:1.6;white-space:nowrap}
			.mxp-domain-expiry-status-ok{background:#edfaef;color:#0a4b1d}
			.mxp-domain-expiry-status-skipped,.mxp-domain-expiry-status-unknown{background:#fcf9e8;color:#614200}
			.mxp-domain-expiry-card dl{display:grid;grid-template-columns:minmax(5.5em,auto) minmax(0,1fr);gap:5px 8px;margin:0}
			.mxp-domain-expiry-card dt{font-weight:600;color:#50575e}
			.mxp-domain-expiry-card dd{margin:0;min-width:0;overflow-wrap:anywhere}
			.mxp-domain-expiry-detail{margin-top:8px}
			@media (max-width: 782px){.mxp-domain-expiry-meta,.mxp-domain-expiry-card dl{grid-template-columns:1fr}.mxp-domain-expiry-card-header{display:block}.mxp-domain-expiry-status{display:inline-block;margin-top:6px}}
		</style>';
		echo '<div class="mxp-domain-expiry-widget">';
		echo '<dl class="mxp-domain-expiry-meta">';
		echo __('<dt>Status</dt><dd><strong>', 'mxp-dev-tools') . esc_html($enabled ? __('Currently Enabled', 'mxp-dev-tools') : __('Disabled', 'mxp-dev-tools')) . '</strong></dd>';
		echo __('<dt>Notification recipient</dt><dd><code>', 'mxp-dev-tools') . esc_html($notice_email ? $notice_email : __('Not configured', 'mxp-dev-tools')) . '</code></dd>';
		echo __('<dt>Reminder timing</dt><dd>', 'mxp-dev-tools') . esc_html(empty($notice_days) ? __('Not configured', 'mxp-dev-tools') : __('Within ', 'mxp-dev-tools') . implode(_x(', ', 'item separator', 'mxp-dev-tools'), $notice_days) . __(' days of expiry', 'mxp-dev-tools')) . '</dd>';
		echo __('<dt>Notification history</dt><dd>', 'mxp-dev-tools') . esc_html(number_format_i18n(count($repository->get_notices_sent()))) . __(' entries</dd>', 'mxp-dev-tools');
		echo __('<dt>Schedule settings</dt><dd>Up to ', 'mxp-dev-tools') . esc_html((int) MDT_DOMAIN_EXPIRY_MAX_DOMAINS_PER_RUN) . __(' domains requiring updates per run; timeout: ', 'mxp-dev-tools') . esc_html((int) MDT_DOMAIN_EXPIRY_QUERY_TIMEOUT) . __(' seconds</dd>', 'mxp-dev-tools');
		echo __('<dt>Raw data</dt><dd>', 'mxp-dev-tools') . esc_html(\MxpDevTools\DomainExpiry\DomainExpiryRepository::store_raw_data() ? __('Stored; full details are visible to administrators only', 'mxp-dev-tools') : __('Not stored', 'mxp-dev-tools')) . '</dd>';
		echo __('<dt>Next scheduled run</dt><dd>', 'mxp-dev-tools') . esc_html($next_cron ? $this->domain_expiry_format_date($next_cron) : __('Not scheduled', 'mxp-dev-tools')) . '</dd>';
		echo __('<dt>Observed hosts</dt><dd>', 'mxp-dev-tools') . esc_html(MDT_DOMAIN_EXPIRY_OBSERVE_HOSTS ? __('Currently Enabled', 'mxp-dev-tools') : __('Disabled', 'mxp-dev-tools')) . __('; retained for ', 'mxp-dev-tools') . esc_html((int) \MxpDevTools\DomainExpiry\DomainExpiryRepository::observed_host_retention_days()) . __(' days; <a href="', 'mxp-dev-tools') . esc_url($observed_url) . __('">View observed records: ', 'mxp-dev-tools') . esc_html(number_format_i18n(count($observed_records))) . __(' entries</a></dd>', 'mxp-dev-tools');
		echo '</dl>';
		if (!$enabled) {
			echo __('<p>Use the <code>MDT_DOMAIN_EXPIRY_CHECK</code> constant or <code>mxp_domain_expiry_enabled</code> option to disable or enable this feature.</p>', 'mxp-dev-tools');
			echo '</div>';
			return;
		}
		echo '<form class="mxp-domain-expiry-actions" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<input type="hidden" name="action" value="mxp_domain_expiry_refresh">';
		wp_nonce_field('mxp_domain_expiry_refresh');
		submit_button(__('Update domain expiry information now', 'mxp-dev-tools'), 'secondary small', 'submit', false);
		echo '</form>';

		if (empty($dashboard_results)) {
			echo __('<p>No check results are available for the primary domain. Wait for the daily schedule or use the button above to check now.</p>', 'mxp-dev-tools');
			echo '</div>';
			return;
		}

		uasort($dashboard_results, array($this, 'domain_expiry_sort_results'));
		echo '<div class="mxp-domain-expiry-list">';
		foreach ($dashboard_results as $domain => $result) {
			$status = isset($result['status']) ? $result['status'] : 'unknown';
			$provider = isset($result['provider']) ? $result['provider'] : 'none';
			$expiration = isset($result['selected_expiration']) ? $result['selected_expiration'] : null;
			$errors = isset($result['errors']) && is_array($result['errors']) ? implode('; ', array_filter($result['errors'])) : '';
			$display_domain = $this->domain_expiry_display_domain($domain, $result);
			$checked_domain = !empty($result['registrable_domain']) ? $result['registrable_domain'] : $domain;
			$source_types = $this->domain_expiry_result_source_types($result);
			$source_meta = array();
			if ($checked_domain !== $display_domain) {
				$source_meta[] = __('Queried domain: ', 'mxp-dev-tools') . $checked_domain;
			}
			if (!empty($source_types)) {
				$source_meta[] = __('Source: ', 'mxp-dev-tools') . implode(', ', $source_types);
			}
			$details = $this->domain_expiry_result_details($result);
			if ($errors === '' && isset($result['errors']['normalizer'])) {
				$errors = $result['errors']['normalizer'];
			}
			$endpoint = '';
			if (!empty($result['rdap']['rdap_endpoint'])) {
				$endpoint = 'RDAP: ' . $result['rdap']['rdap_endpoint'];
			} elseif (!empty($result['whois']['whois_server'])) {
				$endpoint = 'WHOIS: ' . $result['whois']['whois_server'];
			}
			$detail_url = wp_nonce_url(add_query_arg(array('action' => 'mxp_domain_expiry_detail', 'domain' => $domain), admin_url('admin-post.php')), 'mxp_domain_expiry_detail_' . $domain);
			$status_class = preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($status));
			echo '<section class="mxp-domain-expiry-card">';
			echo '<div class="mxp-domain-expiry-card-header">';
			echo '<div class="mxp-domain-expiry-domain">' . esc_html($display_domain) . '<small class="mxp-domain-expiry-source">' . esc_html(implode(' | ', $source_meta)) . '</small></div>';
			echo '<span class="mxp-domain-expiry-status mxp-domain-expiry-status-' . esc_attr($status_class) . '">' . esc_html($status) . '</span>';
			echo '</div>';
			echo '<dl>';
			echo __('<dt>Lookup source</dt><dd>', 'mxp-dev-tools') . esc_html($provider) . '</dd>';
			$registrar = $this->domain_expiry_result_registrar($result);
			if ($registrar !== '') {
				echo __('<dt>Registrar</dt><dd>', 'mxp-dev-tools') . esc_html($registrar) . '</dd>';
			}
			$registrar_ids = $this->domain_expiry_format_registrar_ids($details);
			if ($registrar_ids !== '') {
				echo __('<dt>Registrar ID</dt><dd>', 'mxp-dev-tools') . esc_html($registrar_ids) . '</dd>';
			}
			if (!empty($details['created_at'])) {
				echo __('<dt>Registration date</dt><dd>', 'mxp-dev-tools') . esc_html($this->domain_expiry_format_date($details['created_at'])) . '</dd>';
			}
			if (!empty($details['updated_at'])) {
				echo __('<dt>Last updated</dt><dd>', 'mxp-dev-tools') . esc_html($this->domain_expiry_format_date($details['updated_at'])) . '</dd>';
			}
			$status_list = $this->domain_expiry_format_detail_list(isset($details['status']) ? $details['status'] : array(), 6);
			if ($status_list !== '') {
				echo __('<dt>Domain status</dt><dd>', 'mxp-dev-tools') . esc_html($status_list) . '</dd>';
			}
			$dnssec = $this->domain_expiry_format_dnssec($details);
			if ($dnssec !== '') {
				echo '<dt>DNSSEC</dt><dd>' . esc_html($dnssec) . '</dd>';
			}
			$nameservers = $this->domain_expiry_format_detail_list(isset($details['nameservers']) ? $details['nameservers'] : array(), 6);
			if ($nameservers !== '') {
				echo '<dt>Name Server</dt><dd>' . esc_html($nameservers) . '</dd>';
			}
			echo __('<dt>Expiration date</dt><dd>', 'mxp-dev-tools') . esc_html($this->domain_expiry_format_date($expiration)) . '<br><small>' . esc_html(isset($result['selected_source']) ? $result['selected_source'] : '') . '</small></dd>';
			echo __('<dt>Time remaining</dt><dd>', 'mxp-dev-tools') . esc_html($this->domain_expiry_days_left($expiration)) . '</dd>';
			echo __('<dt>Last checked</dt><dd>', 'mxp-dev-tools') . esc_html($this->domain_expiry_format_date(isset($result['checked_at']) ? $result['checked_at'] : null)) . '</dd>';
			echo __('<dt>Diagnostics</dt><dd><small>', 'mxp-dev-tools') . esc_html(trim($endpoint . ($errors !== '' ? ' | ' . $errors : ''))) . '</small></dd>';
			echo '</dl>';
			echo '<p class="mxp-domain-expiry-detail"><a class="button button-small" href="' . esc_url($detail_url) . __('">View full details</a></p>', 'mxp-dev-tools');
			echo '</section>';
		}
		echo '</div></div>';
	}

	public function domain_expiry_manual_refresh() {
		if (!$this->domain_expiry_user_can_manage()) {
			wp_die('Permission denied.');
		}
		check_admin_referer('mxp_domain_expiry_refresh');
		$this->domain_expiry_run_check(true);
		$redirect_to = wp_get_referer() ? wp_get_referer() : admin_url();
		wp_safe_redirect(add_query_arg('mxp_domain_expiry_refreshed', '1', $redirect_to));
		exit;
	}

	public function domain_expiry_detail() {
		if (!$this->domain_expiry_user_can_manage()) {
			wp_die('Permission denied.');
		}
		$domain = isset($_GET['domain']) ? sanitize_text_field(wp_unslash($_GET['domain'])) : '';
		check_admin_referer('mxp_domain_expiry_detail_' . $domain);
		$results = $this->domain_expiry_repository()->get_results();
		if ($domain === '' || !isset($results[$domain])) {
			wp_die('Domain expiry result not found.');
		}
		if (!headers_sent()) {
			nocache_headers();
		}
		$display_domain = $this->domain_expiry_display_domain($domain, $results[$domain]);
		echo MDTAdminView::open_page('', array(
			'heading_html' => __('<h1>Full Domain Expiry Check Details: ', 'mxp-dev-tools') . esc_html($display_domain) . '</h1>',
		));
		echo '<p><a class="button" href="' . esc_url(admin_url('index.php')) . __('">Back to Dashboard</a></p>', 'mxp-dev-tools');
		echo __('<p>This page is for administrators only. Raw WHOIS responses may contain registrant contact details. Do not share them publicly.</p>', 'mxp-dev-tools');
		echo '<pre style="box-sizing:border-box;width:100%;max-width:100%;white-space:pre-wrap;word-break:break-word;overflow:auto;max-height:70vh;padding:12px;background:#fff;border:1px solid #ccd0d4;">' . esc_html($this->domain_expiry_json_encode($results[$domain])) . '</pre>';
		echo MDTAdminView::close_page();
		exit;
	}

	public function domain_expiry_observed_hosts_detail() {
		if (!$this->domain_expiry_user_can_manage()) {
			wp_die('Permission denied.');
		}
		check_admin_referer('mxp_domain_expiry_observed_hosts');
		$repository = $this->domain_expiry_repository();
		$records = $repository->get_observed_host_records();
		$results = $repository->get_results();
		uasort($records, function ($a, $b) {
			$left = isset($a['last_seen']) ? (int) $a['last_seen'] : 0;
			$right = isset($b['last_seen']) ? (int) $b['last_seen'] : 0;
			if ($left === $right) {
				return 0;
			}
			return $left > $right ? -1 : 1;
		});
		if (!headers_sent()) {
			nocache_headers();
		}
		$plugin_file = dirname(dirname(__DIR__)) . '/mxp-snippets.php';
		enqueue_mxp_dev_tools_admin_table_styles($plugin_file);
		wp_print_styles(array('mxp-dev-tools-admin-tables'));
		echo MDTAdminView::open_page('', array(
			'classes' => 'mxp-domain-expiry-admin',
			'heading_html' => __('<h1>HTTP_HOST Observation Records</h1>', 'mxp-dev-tools'),
		));
		echo '<p><a class="button" href="' . esc_url(admin_url('index.php')) . __('">Back to Dashboard</a></p>', 'mxp-dev-tools');
		echo __('<p>This page lists domains automatically observed via <code>HTTP_HOST</code>. New records are not added by default. To enable this feature, define <code>MDT_DOMAIN_EXPIRY_OBSERVE_HOSTS</code> as <code>true</code> in <code>wp-config.php</code>. Records are retained for ', 'mxp-dev-tools') . esc_html((int) \MxpDevTools\DomainExpiry\DomainExpiryRepository::observed_host_retention_days()) . __(' days.</p>', 'mxp-dev-tools');
		if (empty($records)) {
			echo __('<p>There are no observation records.</p></div>', 'mxp-dev-tools');
			exit;
		}
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:12px 0;">';
		echo '<input type="hidden" name="action" value="mxp_domain_expiry_delete_observed_host">';
		echo '<input type="hidden" name="delete_all" value="1">';
		wp_nonce_field('mxp_domain_expiry_delete_observed_host');
		submit_button(__('Delete all observation records', 'mxp-dev-tools'), 'delete small', 'submit', false);
		echo '</form>';
		echo '<div class="mxp-domain-expiry-table-wrap">';
		echo __('<table class="widefat striped"><thead><tr><th>Host</th><th>First seen</th><th>Last seen</th><th>Check status</th><th>Expiration date</th><th>Actions</th></tr></thead><tbody>', 'mxp-dev-tools');
		foreach ($records as $host => $record) {
			$result_key = $this->domain_expiry_result_key_for_observed_host($host, $results);
			$result = $result_key !== '' && isset($results[$result_key]) ? $results[$result_key] : array();
			$status = !empty($result['status']) ? (string) $result['status'] : __('Not checked', 'mxp-dev-tools');
			$expiration = !empty($result['selected_expiration']) ? $this->domain_expiry_format_date($result['selected_expiration']) : 'unknown';
			$detail_url = $result_key !== '' ? wp_nonce_url(add_query_arg(array('action' => 'mxp_domain_expiry_detail', 'domain' => $result_key), admin_url('admin-post.php')), 'mxp_domain_expiry_detail_' . $result_key) : '';
			echo '<tr>';
			echo '<td><code>' . esc_html($host) . '</code></td>';
			echo '<td>' . esc_html($this->domain_expiry_format_date(isset($record['first_seen']) ? $record['first_seen'] : null)) . '</td>';
			echo '<td>' . esc_html($this->domain_expiry_format_date(isset($record['last_seen']) ? $record['last_seen'] : null)) . '</td>';
			echo '<td>' . esc_html($status) . '</td>';
			echo '<td>' . esc_html($expiration) . '</td>';
			echo '<td>';
			if ($detail_url !== '') {
				echo '<a class="button button-small" href="' . esc_url($detail_url) . __('">Full details</a> ', 'mxp-dev-tools');
			}
			echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline;">';
			echo '<input type="hidden" name="action" value="mxp_domain_expiry_delete_observed_host">';
			echo '<input type="hidden" name="host" value="' . esc_attr($host) . '">';
			wp_nonce_field('mxp_domain_expiry_delete_observed_host');
			submit_button(__('Delete', 'mxp-dev-tools'), 'delete small', 'submit', false);
			echo '</form>';
			echo '</td></tr>';
		}
		echo '</tbody></table></div>' . MDTAdminView::close_page();
		exit;
	}

	public function domain_expiry_delete_observed_host() {
		if (!$this->domain_expiry_user_can_manage()) {
			wp_die('Permission denied.');
		}
		check_admin_referer('mxp_domain_expiry_delete_observed_host');
		$repository = $this->domain_expiry_repository();
		if (!empty($_POST['delete_all'])) {
			$hosts = $repository->get_observed_hosts();
			$repository->delete_observed_hosts();
		} else {
			$host = isset($_POST['host']) ? sanitize_text_field(wp_unslash($_POST['host'])) : '';
			$hosts = $host !== '' ? array($host) : array();
			if (!empty($hosts)) {
				$repository->delete_observed_hosts($hosts);
			}
		}
		if (!empty($hosts)) {
			$this->domain_expiry_remove_observed_hosts_from_results($hosts);
		}
		wp_safe_redirect(wp_nonce_url(add_query_arg(array('action' => 'mxp_domain_expiry_observed_hosts', 'deleted' => '1'), admin_url('admin-post.php')), 'mxp_domain_expiry_observed_hosts'));
		exit;
	}

	public function domain_expiry_cron_action() {
		if (!$this->domain_expiry_is_enabled()) {
			return;
		}
		$this->domain_expiry_run_check(false);
	}

	public function domain_expiry_run_check($force = false) {
		if (!$this->domain_expiry_is_enabled() || !class_exists('\\MxpDevTools\\DomainExpiry\\DomainExpiryChecker')) {
			return array();
		}
		$lock_key = 'mxp_domain_expiry_check_lock';
		if (!$force && get_transient($lock_key)) {
			return array();
		}
		set_transient($lock_key, 1, 10 * MINUTE_IN_SECONDS);
		$repository = $this->domain_expiry_repository();
		$checker = $this->domain_expiry_checker();
		$results = $repository->get_results();
		$domains = $this->domain_expiry_collect_domains();
		$max = max(1, (int) MDT_DOMAIN_EXPIRY_MAX_DOMAINS_PER_RUN);
		$checked = 0;
		$now = time();
		$active_keys = array();
		$entries = array();
		$metadata = array();
		foreach ($domains as $input => $sources) {
			$sources = is_array($sources) ? $sources : array($sources);
			$normalized = $checker->normalize($input);
			$key = !empty($normalized['registrable_domain']) ? $normalized['registrable_domain'] : (!empty($normalized['ascii_host']) ? $normalized['ascii_host'] : strtolower($input));
			$entries[] = array(
				'input' => $input,
				'sources' => $sources,
				'normalized' => $normalized,
				'key' => $key,
			);
			if (empty($normalized['ok']) || empty($normalized['registrable_domain'])) {
				continue;
			}
			$active_keys[$key] = true;
			$entry_metadata = $this->domain_expiry_metadata_from_entry($normalized, $sources);
			$metadata[$key] = isset($metadata[$key]) ? $this->domain_expiry_merge_metadata($metadata[$key], $entry_metadata) : $entry_metadata;
		}
		foreach ($results as $domain => $result) {
			if (empty($active_keys[$domain]) && (!$this->domain_expiry_result_should_show_on_dashboard($result) || (isset($result['status']) && $result['status'] === 'skipped'))) {
				unset($results[$domain]);
			}
		}
		foreach ($entries as $entry) {
			$input = $entry['input'];
			$sources = $entry['sources'];
			$normalized = $entry['normalized'];
			$key = $entry['key'];
			if (empty($normalized['ok'])) {
				unset($results[$key]);
				continue;
			}
			$result_metadata = isset($metadata[$key]) ? $metadata[$key] : $this->domain_expiry_metadata_from_entry($normalized, $sources);
			if (!$force && !empty($results[$key]['expires_at']) && (int) $results[$key]['expires_at'] > $now) {
				$results[$key] = $this->domain_expiry_apply_metadata($results[$key], $result_metadata);
				continue;
			}
			if (!$force && $checked >= $max) {
				if (isset($results[$key])) {
					$results[$key] = $this->domain_expiry_apply_metadata($results[$key], $result_metadata);
				}
				continue;
			}
			$result = $checker->check($input, (int) MDT_DOMAIN_EXPIRY_QUERY_TIMEOUT);
			$result = $this->domain_expiry_apply_metadata($result, $result_metadata);
			if (empty($result['expires_at'])) {
				$result['expires_at'] = time() + (empty($result['selected_expiration']) ? DAY_IN_SECONDS : $checker->result_ttl($result));
			}
			$results[$key] = $result;
			$checked++;
		}
		$repository->save_results($results);
		delete_transient($lock_key);
		$this->domain_expiry_send_notices($results, $repository);
		return $results;
	}

	public function domain_expiry_collect_domains() {
		$domains = array();
		$this->domain_expiry_add_domain_source($domains, home_url(), 'home_url');
		$this->domain_expiry_add_domain_source($domains, site_url(), 'site_url');
		if (MDT_DOMAIN_EXPIRY_OBSERVE_HOSTS && $this->domain_expiry_can_use_current_host()) {
			$this->domain_expiry_add_domain_source($domains, wp_unslash($_SERVER['HTTP_HOST']), 'current_host');
		}
		$repository = $this->domain_expiry_repository();
		foreach ($repository->get_observed_hosts() as $host) {
			$this->domain_expiry_add_domain_source($domains, $host, 'observed_host');
		}
		foreach ($this->domain_expiry_extra_domains() as $domain) {
			$this->domain_expiry_add_domain_source($domains, $domain, 'constant_extra');
		}
		if (is_multisite() && function_exists('get_sites')) {
			$sites = get_sites(array('number' => 200, 'deleted' => 0, 'archived' => 0, 'spam' => 0));
			foreach ($sites as $site) {
				if (!empty($site->domain)) {
					$this->domain_expiry_add_domain_source($domains, $site->domain, 'multisite_domain');
				}
				$blog_id = isset($site->blog_id) ? (int) $site->blog_id : 0;
				if ($blog_id > 0 && function_exists('switch_to_blog') && function_exists('restore_current_blog')) {
					switch_to_blog($blog_id);
					$this->domain_expiry_add_domain_source($domains, home_url(), 'multisite_home_url');
					$this->domain_expiry_add_domain_source($domains, site_url(), 'multisite_site_url');
					restore_current_blog();
				}
			}
		}
		$filtered = apply_filters('mxp_domain_expiry_domains', $domains);
		if (!is_array($filtered)) {
			return $domains;
		}
		$normalized_domains = array();
		foreach ($filtered as $domain => $sources) {
			if (is_int($domain)) {
				$this->domain_expiry_add_domain_source($normalized_domains, $sources, 'filter');
				continue;
			}
			$sources = is_array($sources) ? $sources : array($sources);
			if (empty($sources)) {
				$sources = array('filter');
			}
			foreach ($sources as $source) {
				$this->domain_expiry_add_domain_source($normalized_domains, $domain, $source);
			}
		}
		return $normalized_domains;
	}

	private function domain_expiry_add_domain_source(&$domains, $domain, $source) {
		$domain = trim((string) $domain);
		if ($domain === '') {
			return;
		}
		if (!isset($domains[$domain])) {
			$domains[$domain] = array();
		}
		$domains[$domain][] = is_scalar($source) ? (string) $source : 'filter';
		$domains[$domain] = array_values(array_unique($domains[$domain]));
	}

	private function domain_expiry_metadata_from_entry($normalized, $sources) {
		$source_types = array();
		foreach ((array) $sources as $source) {
			if (is_scalar($source) && (string) $source !== '') {
				$source_types[] = (string) $source;
			}
		}
		$source_hosts = array();
		if (!empty($normalized['ascii_host'])) {
			$source_hosts[] = $normalized['ascii_host'];
		} elseif (!empty($normalized['host'])) {
			$source_hosts[] = $normalized['host'];
		}
		return array(
			'source_types' => array_values(array_unique($source_types)),
			'source_hosts' => array_values(array_unique($source_hosts)),
		);
	}

	private function domain_expiry_merge_metadata($left, $right) {
		return array(
			'source_types' => array_values(array_unique(array_merge(
				isset($left['source_types']) && is_array($left['source_types']) ? $left['source_types'] : array(),
				isset($right['source_types']) && is_array($right['source_types']) ? $right['source_types'] : array()
			))),
			'source_hosts' => array_values(array_unique(array_merge(
				isset($left['source_hosts']) && is_array($left['source_hosts']) ? $left['source_hosts'] : array(),
				isset($right['source_hosts']) && is_array($right['source_hosts']) ? $right['source_hosts'] : array()
			))),
		);
	}

	private function domain_expiry_apply_metadata($result, $metadata) {
		$metadata_types = isset($metadata['source_types']) && is_array($metadata['source_types']) ? $metadata['source_types'] : array();
		$source_types = !empty($metadata_types) ? array_values(array_unique(array_filter(array_map('strval', $metadata_types)))) : $this->domain_expiry_result_source_types($result);
		$hosts = array_merge(
			$this->domain_expiry_result_hosts($result),
			isset($metadata['source_hosts']) && is_array($metadata['source_hosts']) ? $metadata['source_hosts'] : array()
		);
		$result['source_types'] = $source_types;
		$result['source_hosts'] = array_values(array_unique(array_filter(array_map('strval', $hosts))));
		return $result;
	}

	private function domain_expiry_dashboard_results($results) {
		$dashboard_results = array();
		foreach ((array) $results as $domain => $result) {
			if ($this->domain_expiry_result_should_show_on_dashboard($result)) {
				$dashboard_results[$domain] = $result;
			}
		}
		return $dashboard_results;
	}

	private function domain_expiry_direct_source_types() {
		return array('home_url', 'site_url', 'constant_extra', 'multisite_domain', 'multisite_home_url', 'multisite_site_url', 'filter');
	}

	private function domain_expiry_result_should_show_on_dashboard($result) {
		return !empty(array_intersect($this->domain_expiry_result_source_types($result), $this->domain_expiry_direct_source_types()));
	}

	private function domain_expiry_result_key_for_observed_host($host, $results) {
		$host = strtolower(trim((string) $host, ". \t\n\r\0\x0B"));
		if ($host === '') {
			return '';
		}
		foreach ((array) $results as $domain => $result) {
			if (in_array($host, $this->domain_expiry_result_hosts($result), true)) {
				return (string) $domain;
			}
		}
		return '';
	}

	private function domain_expiry_remove_observed_hosts_from_results($hosts) {
		$remove = array();
		foreach ((array) $hosts as $host) {
			$host = strtolower(trim((string) $host, ". \t\n\r\0\x0B"));
			if ($host !== '') {
				$remove[$host] = true;
			}
		}
		if (empty($remove)) {
			return;
		}
		$repository = $this->domain_expiry_repository();
		$results = $repository->get_results();
		foreach ($results as $domain => $result) {
			$hosts_before = $this->domain_expiry_result_hosts($result);
			if (empty(array_intersect_key(array_flip($hosts_before), $remove))) {
				continue;
			}
			$result['source_hosts'] = array_values(array_filter($hosts_before, function ($host) use ($remove) {
				return !isset($remove[$host]);
			}));
			if (!$this->domain_expiry_result_should_show_on_dashboard($result)) {
				unset($results[$domain]);
				continue;
			}
			$remaining_observed = array_intersect($result['source_hosts'], $repository->get_observed_hosts());
			if (empty($remaining_observed) && !empty($result['source_types']) && is_array($result['source_types'])) {
				$result['source_types'] = array_values(array_diff($result['source_types'], array('observed_host')));
			}
			$results[$domain] = $result;
		}
		$repository->save_results($results);
	}

	private function domain_expiry_known_source_types() {
		return array(
			'home_url',
			'site_url',
			'current_host',
			'observed_host',
			'constant_extra',
			'multisite_domain',
			'multisite_home_url',
			'multisite_site_url',
			'filter',
		);
	}

	private function domain_expiry_result_source_types($result) {
		if (!empty($result['source_types']) && is_array($result['source_types'])) {
			return array_values(array_unique(array_filter(array_map('strval', $result['source_types']))));
		}
		if (empty($result['source_hosts']) || !is_array($result['source_hosts'])) {
			return array();
		}
		$known = $this->domain_expiry_known_source_types();
		$types = array();
		foreach ($result['source_hosts'] as $source) {
			if (is_scalar($source) && in_array((string) $source, $known, true)) {
				$types[] = (string) $source;
			}
		}
		return array_values(array_unique($types));
	}

	private function domain_expiry_result_hosts($result) {
		$hosts = array();
		$known = $this->domain_expiry_known_source_types();
		if (!empty($result['source_hosts']) && is_array($result['source_hosts'])) {
			foreach ($result['source_hosts'] as $host) {
				if (is_scalar($host) && !in_array((string) $host, $known, true)) {
					$hosts[] = (string) $host;
				}
			}
		}
		foreach (array('ascii_host', 'host', 'domain', 'input') as $field) {
			if (!empty($result[$field]) && is_scalar($result[$field])) {
				$host = $this->domain_expiry_host_from_value((string) $result[$field]);
				if ($host !== '') {
					$hosts[] = $host;
				}
			}
		}
		return array_values(array_unique($hosts));
	}

	private function domain_expiry_host_from_value($value) {
		$value = trim((string) $value);
		if ($value === '') {
			return '';
		}
		if (class_exists('\\MxpDevTools\\DomainExpiry\\DomainNormalizer')) {
			$normalizer = new \MxpDevTools\DomainExpiry\DomainNormalizer();
			$host = $normalizer->host_from_input($value);
			if (!empty($host['ok']) && !empty($host['ascii_host'])) {
				return $host['ascii_host'];
			}
		}
		$parsed = parse_url($value);
		if (is_array($parsed) && !empty($parsed['host'])) {
			return strtolower($parsed['host']);
		}
		return strtolower($value);
	}

	private function domain_expiry_display_domain($domain, $result) {
		$hosts = $this->domain_expiry_result_hosts($result);
		if (!empty($hosts)) {
			return implode(', ', $hosts);
		}
		return (string) $domain;
	}

	private function domain_expiry_result_details($result) {
		$details = !empty($result['domain_details']) && is_array($result['domain_details']) ? $result['domain_details'] : array();
		if (empty($details['domain']) && !empty($result['registrable_domain'])) {
			$details['domain'] = $result['registrable_domain'];
		}
		if (empty($details['registrar']) && !empty($result['registrar'])) {
			$details['registrar'] = $result['registrar'];
		}
		if (empty($details['whois_server']) && !empty($result['whois']['whois_server'])) {
			$details['whois_server'] = $result['whois']['whois_server'];
		}
		return $details;
	}

	private function domain_expiry_result_registrar($result) {
		$details = $this->domain_expiry_result_details($result);
		return !empty($details['registrar']) && is_scalar($details['registrar']) ? (string) $details['registrar'] : '';
	}

	private function domain_expiry_format_registrar_ids($details) {
		if (empty($details['registrar_ids']) || !is_array($details['registrar_ids'])) {
			return '';
		}
		$ids = array();
		foreach ($details['registrar_ids'] as $id) {
			if (!is_array($id) || empty($id['identifier']) || !is_scalar($id['identifier'])) {
				continue;
			}
			$type = !empty($id['type']) && is_scalar($id['type']) ? trim((string) $id['type']) : '';
			$identifier = trim((string) $id['identifier']);
			$ids[] = $type !== '' ? $type . ': ' . $identifier : $identifier;
		}
		return implode(', ', array_values(array_unique($ids)));
	}

	private function domain_expiry_format_detail_list($values, $limit = 6) {
		if (!is_array($values)) {
			return '';
		}
		$items = array();
		foreach ($values as $value) {
			if (is_scalar($value) && trim((string) $value) !== '') {
				$items[] = trim((string) $value);
			}
		}
		$items = array_values(array_unique($items));
		if (empty($items)) {
			return '';
		}
		$limit = max(1, (int) $limit);
		$visible = array_slice($items, 0, $limit);
		$suffix = count($items) > $limit ? __(' ... ', 'mxp-dev-tools') . count($items) . __(' entries total', 'mxp-dev-tools') : '';
		return implode(', ', $visible) . $suffix;
	}

	private function domain_expiry_format_dnssec($details) {
		if (!array_key_exists('dnssec', $details)) {
			return '';
		}
		if ($details['dnssec'] === true) {
			return __('Currently Enabled', 'mxp-dev-tools');
		}
		if ($details['dnssec'] === false) {
			return __('Not enabled', 'mxp-dev-tools');
		}
		return 'unknown';
	}

	private function domain_expiry_extra_domains() {
		$extra = MDT_DOMAIN_EXPIRY_EXTRA_DOMAINS;
		if (is_string($extra)) {
			$extra = array_filter(array_map('trim', explode(',', $extra)));
		}
		return is_array($extra) ? $extra : array();
	}

	private function domain_expiry_send_notices($results, $repository) {
		if (!function_exists('wp_mail')) {
			return;
		}
		$payload = $this->domain_expiry_notice_payload($results, $repository);
		if (empty($payload['message']) || empty($payload['keys'])) {
			return;
		}
		$recipient = apply_filters('mxp_domain_expiry_notice_email', get_option('admin_email'));
		$subject = sanitize_text_field((string) apply_filters('mxp_domain_expiry_notice_subject', $payload['subject'], $payload));
		$message = (string) apply_filters('mxp_domain_expiry_notice_message', $payload['message'], $payload);
		if (is_email($recipient) && wp_mail($recipient, $subject, $message, array('Content-Type: text/plain; charset=UTF-8'))) {
			$sent = $repository->get_notices_sent();
			foreach ($payload['keys'] as $key) {
				$sent[$key] = time();
			}
			$repository->save_notices_sent($sent);
		}
	}

	private function domain_expiry_notice_payload($results, $repository, $now = null) {
		$now = null === $now ? time() : (int) $now;
		$notice_days = $this->domain_expiry_notice_days();
		$sent = $repository->get_notices_sent();
		$entries = array();
		$pending_keys = array();
		$expired_count = 0;
		$expiring_count = 0;
		foreach ($results as $domain => $result) {
			if (empty($result['selected_expiration']) || (isset($result['status']) && $result['status'] !== 'ok') || !$this->domain_expiry_result_should_notify($result)) {
				continue;
			}
			$expiration = (int) $result['selected_expiration'];
			$days_left = (int) ceil(($expiration - $now) / DAY_IN_SECONDS);
			$status_key = '';
			$status_label = '';
			$status_text = '';
			$action = '';
			if ($days_left < 0) {
				$status_key = 'expired';
				$status_label = __('Expired', 'mxp-dev-tools');
				$status_text = __('Overdue by ', 'mxp-dev-tools') . abs($days_left) . __(' days', 'mxp-dev-tools');
				$action = __('Sign in to the registrar now to confirm the renewal and DNS status. If the domain was renewed but the data has not updated, verify the registry information manually.', 'mxp-dev-tools');
			} elseif ($days_left === 0) {
				$status_key = 'today';
				$status_label = __('Expires today', 'mxp-dev-tools');
				$status_text = __('Expires today', 'mxp-dev-tools');
				$action = __('Confirm now that automatic renewal succeeded and that the payment method, registrar, and DNS service are working correctly.', 'mxp-dev-tools');
			} else {
				$matched_threshold = null;
				foreach ($notice_days as $days) {
					if ($days_left <= $days) {
						$matched_threshold = $days;
					}
				}
				if (null === $matched_threshold) {
					continue;
				}
				// Keep the historical numeric key so an already-sent threshold
				// does not notify again merely because the email format changed.
				$status_key = (string) $matched_threshold;
				$status_label = __('Expiring soon', 'mxp-dev-tools');
				/* translators: 1: days remaining, 2: configured reminder threshold in days. */
				$status_text = sprintf(__('%1$d days remaining (within the %2$d-day expiry reminder window)', 'mxp-dev-tools'), $days_left, $matched_threshold);
				$action = __('Confirm automatic renewal, the payment method, and the registrar contact details. Do not wait until the last day.', 'mxp-dev-tools');
			}
			$key = $domain . ':' . $expiration . ':' . $status_key;
			if (!empty($sent[$key])) {
				continue;
			}
			if ($status_key === 'expired') {
				$expired_count++;
			} else {
				$expiring_count++;
			}
			$display_domain = $this->domain_expiry_display_domain($domain, $result);
			$checked_domain = !empty($result['registrable_domain']) ? (string) $result['registrable_domain'] : (string) $domain;
			$registrar = $this->domain_expiry_result_registrar($result);
			$provider = isset($result['provider']) ? strtoupper(sanitize_text_field((string) $result['provider'])) : 'UNKNOWN';
			$entry = array(
				'[' . $status_label . '] ' . $display_domain . ' — ' . $status_text,
				__('Recommended action: ', 'mxp-dev-tools') . $action,
				__('Expiration: ', 'mxp-dev-tools') . $this->domain_expiry_format_notice_date($expiration),
			);
			if ($registrar !== '') {
				$entry[] = __('Registrar: ', 'mxp-dev-tools') . sanitize_text_field($registrar);
			}
			$entry[] = __('Domain queried: ', 'mxp-dev-tools') . $checked_domain;
			$entry[] = __('Data source: ', 'mxp-dev-tools') . $provider;
			$entries[] = implode("\n", $entry);
			$pending_keys[] = $key;
		}
		if (empty($entries)) {
			return array('subject' => '', 'message' => '', 'keys' => array(), 'expired_count' => 0, 'expiring_count' => 0);
		}
		$site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
		if ($expired_count > 0) {
			/* translators: %d: number of expired domains. */
			$count_text = sprintf(__('%d domains have expired', 'mxp-dev-tools'), $expired_count);
			if ($expiring_count > 0) {
				/* translators: %d: number of additional domains expiring soon. */
				$count_text .= sprintf(__(', with %d more expiring soon', 'mxp-dev-tools'), $expiring_count);
			}
			/* translators: 1: domain count summary, 2: site name. */
			$subject = sprintf(__('[MXP Dev Tools][Urgent] %1$s | %2$s', 'mxp-dev-tools'), $count_text, $site);
		} else {
			/* translators: 1: number of domains expiring soon, 2: site name. */
			$subject = sprintf(__('[MXP Dev Tools] %1$d domains expiring soon | %2$s', 'mxp-dev-tools'), $expiring_count, $site);
		}
		$summary = array();
		if ($expired_count > 0) {
			$summary[] = $expired_count . __(' expired', 'mxp-dev-tools');
		}
		if ($expiring_count > 0) {
			$summary[] = $expiring_count . __(' expiring soon', 'mxp-dev-tools');
		}
		$priority_action = $expired_count > 0
			? __('Prioritize expired domains. Sign in to the registrar now to confirm the renewal, payment, and DNS status.', 'mxp-dev-tools')
			: __('Verify automatic renewal, the payment method, and registrar contact details. Do not wait until the last day.', 'mxp-dev-tools');
		$lines = array(
			__('Needs attention:', 'mxp-dev-tools') . implode(_x(', ', 'summary separator', 'mxp-dev-tools'), $summary),
			__('First action:', 'mxp-dev-tools') . $priority_action,
			'',
			implode("\n\n--------------------------------------------------\n\n", $entries),
			'',
			__('Notification Details', 'mxp-dev-tools'),
			__('Checked:', 'mxp-dev-tools') . $this->domain_expiry_format_notice_date($now),
			__('Site:', 'mxp-dev-tools') . $site,
			__('URL:', 'mxp-dev-tools') . home_url('/'),
			__('Monitoring scope: Automatic emails are sent only for home_url, site_url, or the primary Multisite URL.', 'mxp-dev-tools'),
		);
		return array(
			'subject' => $subject,
			'message' => implode("\n", $lines),
			'keys' => $pending_keys,
			'expired_count' => $expired_count,
			'expiring_count' => $expiring_count,
		);
	}

	private function domain_expiry_result_should_notify($result) {
		$source_types = $this->domain_expiry_result_source_types($result);
		return !empty(array_intersect($source_types, array('home_url', 'site_url', 'multisite_home_url', 'multisite_site_url')));
	}

	private function domain_expiry_notice_days() {
		$days = MDT_DOMAIN_EXPIRY_NOTICE_DAYS;
		if (is_string($days)) {
			$days = array_filter(array_map('trim', explode(',', $days)));
		}
		$days = array_map('intval', is_array($days) ? $days : array(90, 60, 30, 14, 7, 3, 1));
		$days = array_values(array_unique(array_filter($days)));
		rsort($days, SORT_NUMERIC);
		return $days;
	}

	private function domain_expiry_repository() {
		return new \MxpDevTools\DomainExpiry\DomainExpiryRepository();
	}

	private function domain_expiry_checker() {
		return new \MxpDevTools\DomainExpiry\DomainExpiryChecker($this->domain_expiry_repository());
	}

	private function domain_expiry_is_enabled() {
		return class_exists('\\MxpDevTools\\DomainExpiry\\DomainExpiryRepository') && \MxpDevTools\DomainExpiry\DomainExpiryRepository::feature_enabled();
	}

	private function domain_expiry_sort_results($a, $b) {
		$a_expiration = empty($a['selected_expiration']) ? PHP_INT_MAX : (int) $a['selected_expiration'];
		$b_expiration = empty($b['selected_expiration']) ? PHP_INT_MAX : (int) $b['selected_expiration'];
		if ($a_expiration === $b_expiration) {
			return 0;
		}
		return $a_expiration < $b_expiration ? -1 : 1;
	}

	private function domain_expiry_format_date($timestamp) {
		if (empty($timestamp)) {
			return 'unknown';
		}
		return function_exists('wp_date') ? wp_date('Y-m-d H:i:s', (int) $timestamp) : date('Y-m-d H:i:s', (int) $timestamp);
	}

	private function domain_expiry_format_notice_date($timestamp) {
		if (empty($timestamp)) {
			return 'unknown';
		}
		if (function_exists('wp_date') && function_exists('wp_timezone')) {
			$timezone = function_exists('wp_timezone_string') ? wp_timezone_string() : 'site timezone';
			return wp_date('Y-m-d H:i:s', (int) $timestamp, wp_timezone()) . ' (' . $timezone . ')';
		}
		return date_i18n('Y-m-d H:i:s T', (int) $timestamp);
	}

	private function domain_expiry_days_left($timestamp) {
		if (empty($timestamp)) {
			return 'unknown';
		}
		$days = (int) ceil(((int) $timestamp - time()) / DAY_IN_SECONDS);
		return $days < 0 ? __('Overdue by ', 'mxp-dev-tools') . abs($days) . __(' days', 'mxp-dev-tools') : $days . __(' days', 'mxp-dev-tools');
	}

	private function domain_expiry_json_encode($data) {
		$options = defined('JSON_PRETTY_PRINT') ? JSON_PRETTY_PRINT : 0;
		$options |= defined('JSON_UNESCAPED_UNICODE') ? JSON_UNESCAPED_UNICODE : 0;
		$options |= defined('JSON_UNESCAPED_SLASHES') ? JSON_UNESCAPED_SLASHES : 0;
		if (function_exists('wp_json_encode')) {
			return wp_json_encode($data, $options);
		}
		return json_encode($data, $options);
	}
}
