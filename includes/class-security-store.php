<?php
/**
 * Bounded persistence for security signals and incidents.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTSecurityStore {
	const SCHEMA_VERSION = '1.2.0';
	const SCHEMA_OPTION = 'mxp_security_schema_version';

	private $tables;

	public function table_names() {
		if (is_array($this->tables)) {
			return $this->tables;
		}
		global $wpdb;
		$this->tables = array(
			'login' => $wpdb->base_prefix . 'mxp_security_login_buckets',
			'incidents' => $wpdb->base_prefix . 'mxp_security_incidents',
		);
		return $this->tables;
	}

	public function maybe_install() {
		if ((string) get_site_option(self::SCHEMA_OPTION, '') !== self::SCHEMA_VERSION) {
			$this->install();
		}
	}

	public function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$tables = $this->table_names();
		$charset_collate = $wpdb->get_charset_collate();
		dbDelta("CREATE TABLE {$tables['login']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			blog_id bigint(20) unsigned NOT NULL,
			bucket_start datetime NOT NULL,
			account_hash char(64) NOT NULL,
			ip_hash char(64) NOT NULL,
			attempts int(10) unsigned NOT NULL DEFAULT 1,
			last_attempt_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY bucket_identity (blog_id,bucket_start,account_hash,ip_hash),
			KEY account_window (blog_id,account_hash,bucket_start),
			KEY ip_window (blog_id,ip_hash,bucket_start),
			KEY bucket_start (bucket_start)
		) $charset_collate;");
		dbDelta("CREATE TABLE {$tables['incidents']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			blog_id bigint(20) unsigned NOT NULL,
			fingerprint char(64) NOT NULL,
			rule_id varchar(64) NOT NULL,
			severity varchar(16) NOT NULL,
			status varchar(16) NOT NULL DEFAULT 'open',
			actor_user_id bigint(20) unsigned NULL,
			target_user_id bigint(20) unsigned NULL,
			source varchar(24) NOT NULL DEFAULT 'web',
			event_count int(10) unsigned NOT NULL DEFAULT 1,
			details longtext NULL,
			first_seen_at datetime NOT NULL,
			last_seen_at datetime NOT NULL,
			notified_at datetime NULL,
			notification_count int(10) unsigned NOT NULL DEFAULT 0,
			notification_claimed_at datetime NULL,
			notification_payload longtext NULL,
			notification_pending_recipients longtext NULL,
			notification_attempts int(10) unsigned NOT NULL DEFAULT 0,
			notification_next_attempt_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY fingerprint (fingerprint),
			KEY rule_window (blog_id,rule_id,last_seen_at),
			KEY notification_queue (blog_id,notification_next_attempt_at),
			KEY last_seen_at (last_seen_at)
		) $charset_collate;");
		update_site_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION);
	}

	public function hash_account($account) {
		$account = strtolower(trim((string) $account));
		return hash_hmac('sha256', $account !== '' ? $account : '(empty)', wp_salt('auth'));
	}

	public function hash_ip($ip) {
		$ip = trim((string) $ip);
		return hash_hmac('sha256', $ip !== '' ? $ip : '(unknown)', wp_salt('auth'));
	}

	public function record_login_failure($account_hash, $ip_hash) {
		global $wpdb;
		$tables = $this->table_names();
		$blog_id = get_current_blog_id();
		$bucket_timestamp = (int) floor(time() / 300) * 300;
		$bucket = gmdate('Y-m-d H:i:s', $bucket_timestamp);
		$now = current_time('mysql', true);

		$row_exists = (int) $wpdb->get_var($wpdb->prepare(
			"SELECT COUNT(*) FROM {$tables['login']} WHERE blog_id = %d AND bucket_start = %s AND account_hash = %s AND ip_hash = %s",
			$blog_id,
			$bucket,
			$account_hash,
			$ip_hash
		));
		if (!$row_exists) {
			$ip_rows = (int) $wpdb->get_var($wpdb->prepare(
				"SELECT COUNT(*) FROM {$tables['login']} WHERE blog_id = %d AND bucket_start = %s AND ip_hash = %s",
				$blog_id,
				$bucket,
				$ip_hash
			));
			if ($ip_rows >= 100) {
				$account_hash = $this->hash_account('(overflow)');
			}
		}

		$sql = $wpdb->prepare(
			"INSERT INTO {$tables['login']} (blog_id,bucket_start,account_hash,ip_hash,attempts,last_attempt_at)
			VALUES (%d,%s,%s,%s,1,%s)
			ON DUPLICATE KEY UPDATE attempts = attempts + 1, last_attempt_at = VALUES(last_attempt_at)",
			$blog_id,
			$bucket,
			$account_hash,
			$ip_hash,
			$now
		);
		$wpdb->query($sql);
	}

	public function login_failure_stats($account_hash, $ip_hash) {
		global $wpdb;
		$tables = $this->table_names();
		$blog_id = get_current_blog_id();
		$ten_minutes_ago = gmdate('Y-m-d H:i:s', (int) floor((time() - 600) / 300) * 300);
		$fifteen_minutes_ago = gmdate('Y-m-d H:i:s', (int) floor((time() - 900) / 300) * 300);
		$account = $wpdb->get_row($wpdb->prepare(
			"SELECT COALESCE(SUM(CASE WHEN bucket_start >= %s THEN attempts ELSE 0 END),0) AS attempts_10,
				COALESCE(SUM(attempts),0) AS attempts_15,
				COUNT(DISTINCT CASE WHEN bucket_start >= %s THEN ip_hash ELSE NULL END) AS ips_10
			FROM {$tables['login']}
			WHERE blog_id = %d AND account_hash = %s AND bucket_start >= %s",
			$ten_minutes_ago,
			$ten_minutes_ago,
			$blog_id,
			$account_hash,
			$fifteen_minutes_ago
		), ARRAY_A);
		$ip = $wpdb->get_row($wpdb->prepare(
			"SELECT COALESCE(SUM(attempts),0) AS attempts_10, COUNT(DISTINCT account_hash) AS accounts_10
			FROM {$tables['login']}
			WHERE blog_id = %d AND ip_hash = %s AND bucket_start >= %s",
			$blog_id,
			$ip_hash,
			$ten_minutes_ago
		), ARRAY_A);
		return array(
			'account_attempts_10' => isset($account['attempts_10']) ? (int) $account['attempts_10'] : 0,
			'account_attempts_15' => isset($account['attempts_15']) ? (int) $account['attempts_15'] : 0,
			'account_ips_10' => isset($account['ips_10']) ? (int) $account['ips_10'] : 0,
			'ip_attempts_10' => isset($ip['attempts_10']) ? (int) $ip['attempts_10'] : 0,
			'ip_accounts_10' => isset($ip['accounts_10']) ? (int) $ip['accounts_10'] : 0,
		);
	}

	public function recent_failure_count($account_hash, $ip_hash, $minutes = 15) {
		global $wpdb;
		$tables = $this->table_names();
		$cutoff = gmdate('Y-m-d H:i:s', (int) floor((time() - max(1, (int) $minutes) * 60) / 300) * 300);
		return (int) $wpdb->get_var($wpdb->prepare(
			"SELECT COALESCE(SUM(attempts),0) FROM {$tables['login']}
			WHERE blog_id = %d AND bucket_start >= %s AND (account_hash = %s OR ip_hash = %s)",
			get_current_blog_id(),
			$cutoff,
			$account_hash,
			$ip_hash
		));
	}

	public function record_incident($fingerprint, $rule_id, $severity, $actor_user_id, $target_user_id, $source, $details) {
		global $wpdb;
		$tables = $this->table_names();
		$now = current_time('mysql', true);
		$encoded = wp_json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!is_string($encoded)) {
			$encoded = '{}';
		}
		if (strlen($encoded) > 16000) {
			$encoded = wp_json_encode(array('summary' => 'Event details exceeded the storage limit.'));
		}
		$sql = $wpdb->prepare(
			"INSERT INTO {$tables['incidents']}
			(blog_id,fingerprint,rule_id,severity,status,actor_user_id,target_user_id,source,event_count,details,first_seen_at,last_seen_at)
			VALUES (%d,%s,%s,%s,'open',NULLIF(%d,0),NULLIF(%d,0),%s,1,%s,%s,%s)
			ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), severity = VALUES(severity), actor_user_id = VALUES(actor_user_id),
				target_user_id = VALUES(target_user_id), source = VALUES(source), event_count = event_count + 1,
				details = VALUES(details), last_seen_at = VALUES(last_seen_at)",
			get_current_blog_id(),
			$fingerprint,
			$rule_id,
			$severity,
			(int) $actor_user_id,
			(int) $target_user_id,
			$source,
			$encoded,
			$now,
			$now
		);
		$wpdb->query($sql);
		$id = (int) $wpdb->insert_id;
		if (!$id) {
			$id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$tables['incidents']} WHERE fingerprint = %s", $fingerprint));
		}
		return $id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$tables['incidents']} WHERE id = %d", $id), ARRAY_A) : array();
	}
	public function incident($incident_id) {
		global $wpdb;
		$tables = $this->table_names();
		return $wpdb->get_row($wpdb->prepare(
			"SELECT * FROM {$tables['incidents']} WHERE id = %d AND blog_id = %d",
			(int) $incident_id,
			get_current_blog_id()
		), ARRAY_A);
	}


	public function claim_notification($incident_id) {
		global $wpdb;
		$tables = $this->table_names();
		return 1 === (int) $wpdb->query($wpdb->prepare(
			"UPDATE {$tables['incidents']} SET notification_count = 1, notification_claimed_at = %s WHERE id = %d AND notification_count = 0",
			current_time('mysql', true),
			(int) $incident_id
		));
	}

	public function queue_notification($incident_id, $payload, $recipients) {
		global $wpdb;
		$tables = $this->table_names();
		$payload = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$recipients = wp_json_encode(array_values($recipients), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!is_string($payload) || strlen($payload) > 32000 || !is_string($recipients) || strlen($recipients) > 8000) {
			return false;
		}
		return 1 === (int) $wpdb->query($wpdb->prepare(
			"UPDATE {$tables['incidents']}
			SET notification_payload = %s, notification_pending_recipients = %s, notification_attempts = 0,
				notification_next_attempt_at = %s
			WHERE id = %d AND blog_id = %d AND notification_count = 1 AND notified_at IS NULL",
			$payload,
			$recipients,
			current_time('mysql', true),
			(int) $incident_id,
			get_current_blog_id()
		));
	}

	public function lock_queued_notification($incident_id) {
		global $wpdb;
		$tables = $this->table_names();
		$now = current_time('mysql', true);
		$lock_until = gmdate('Y-m-d H:i:s', time() + 10 * MINUTE_IN_SECONDS);
		return 1 === (int) $wpdb->query($wpdb->prepare(
			"UPDATE {$tables['incidents']} SET notification_next_attempt_at = %s
			WHERE id = %d AND blog_id = %d AND notification_count = 1 AND notified_at IS NULL
				AND notification_payload IS NOT NULL
				AND (notification_next_attempt_at IS NULL OR notification_next_attempt_at <= %s)",
			$lock_until,
			(int) $incident_id,
			get_current_blog_id(),
			$now
		));
	}

	public function retry_queued_notification($incident_id, $pending_recipients, $next_attempt_at) {
		global $wpdb;
		$tables = $this->table_names();
		$pending_recipients = wp_json_encode(array_values($pending_recipients), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!is_string($pending_recipients) || strlen($pending_recipients) > 8000) {
			return false;
		}
		return false !== $wpdb->query($wpdb->prepare(
			"UPDATE {$tables['incidents']}
			SET notification_pending_recipients = %s, notification_attempts = notification_attempts + 1,
				notification_next_attempt_at = %s, notification_claimed_at = %s
			WHERE id = %d AND blog_id = %d AND notification_count = 1 AND notified_at IS NULL",
			$pending_recipients,
			gmdate('Y-m-d H:i:s', (int) $next_attempt_at),
			current_time('mysql', true),
			(int) $incident_id,
			get_current_blog_id()
		));
	}

	public function pending_notifications($limit = 50) {
		global $wpdb;
		$tables = $this->table_names();
		$limit = min(100, max(1, (int) $limit));
		return $wpdb->get_results($wpdb->prepare(
			"SELECT id, notification_next_attempt_at FROM {$tables['incidents']}
			WHERE blog_id = %d AND notification_count = 1 AND notified_at IS NULL AND notification_payload IS NOT NULL
			ORDER BY notification_next_attempt_at ASC LIMIT %d",
			get_current_blog_id(),
			$limit
		), ARRAY_A);
	}

	public function cancel_queued_notification($incident_id) {
		global $wpdb;
		$tables = $this->table_names();
		return false !== $wpdb->query($wpdb->prepare(
			"UPDATE {$tables['incidents']}
			SET notification_payload = NULL, notification_pending_recipients = NULL,
				notification_attempts = 0, notification_next_attempt_at = NULL
			WHERE id = %d AND blog_id = %d AND notified_at IS NULL",
			(int) $incident_id,
			get_current_blog_id()
		));
	}

	public function mark_notified($incident_id) {
		global $wpdb;
		$tables = $this->table_names();
		return false !== $wpdb->query($wpdb->prepare(
			"UPDATE {$tables['incidents']}
			SET notified_at = %s, notification_claimed_at = NULL, notification_payload = NULL,
				notification_pending_recipients = NULL, notification_next_attempt_at = NULL
			WHERE id = %d",
			current_time('mysql', true),
			(int) $incident_id
		));
	}
	public function release_notification($incident_id) {
		global $wpdb;
		$tables = $this->table_names();
		$wpdb->query($wpdb->prepare(
			"UPDATE {$tables['incidents']}
			SET notification_count = 0, notification_claimed_at = NULL, notification_payload = NULL,
				notification_pending_recipients = NULL, notification_attempts = 0, notification_next_attempt_at = NULL
			WHERE id = %d AND notified_at IS NULL",
			(int) $incident_id
		));
	}



	public function append_incident_escalation($incident_id, $rule_id) {
		global $wpdb;
		$tables = $this->table_names();
		$row = $wpdb->get_row($wpdb->prepare(
			"SELECT details FROM {$tables['incidents']} WHERE id = %d AND blog_id = %d",
			(int) $incident_id,
			get_current_blog_id()
		), ARRAY_A);
		if (!is_array($row)) {
			return false;
		}
		$details = json_decode((string) $row['details'], true);
		$details = is_array($details) ? $details : array();
		$escalations = isset($details['escalations']) && is_array($details['escalations']) ? $details['escalations'] : array();
		$escalations[] = array('rule' => sanitize_key($rule_id), 'at' => time());
		$details['escalations'] = array_slice($escalations, -20);
		return false !== $wpdb->query($wpdb->prepare(
			"UPDATE {$tables['incidents']} SET severity = 'critical', event_count = event_count + 1, details = %s, last_seen_at = %s WHERE id = %d AND blog_id = %d",
			wp_json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
			current_time('mysql', true),
			(int) $incident_id,
			get_current_blog_id()
		));
	}

	public function cleanup($retention_days) {
		global $wpdb;
		$tables = $this->table_names();
		$login_cutoff = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
		$incident_cutoff = gmdate('Y-m-d H:i:s', time() - max(1, (int) $retention_days) * DAY_IN_SECONDS);
		$claim_cutoff = gmdate('Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS);
		$wpdb->query($wpdb->prepare(
			"UPDATE {$tables['incidents']} SET notification_count = 0, notification_claimed_at = NULL
			WHERE notification_count = 1 AND notified_at IS NULL AND notification_payload IS NULL AND notification_claimed_at < %s LIMIT 100",
			$claim_cutoff
		));
		$login_deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$tables['login']} WHERE bucket_start < %s LIMIT 5000", $login_cutoff));
		$incidents_deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$tables['incidents']} WHERE last_seen_at < %s LIMIT 5000", $incident_cutoff));
		return array(
			'login' => false === $login_deleted ? 0 : (int) $login_deleted,
			'incidents' => false === $incidents_deleted ? 0 : (int) $incidents_deleted,
		);
	}
}
