<?php
/**
 * Security notification composition and delivery.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSecurityMonitorNotifications {
	public function send_queued_notification($incident_id) {
		$incident = $this->store->incident((int) $incident_id);
		if (!is_array($incident) || empty($incident['id']) || !empty($incident['notified_at']) || !$this->store->lock_queued_notification((int) $incident_id)) {
			return;
		}
		$payload = json_decode((string) $incident['notification_payload'], true);
		$pending = json_decode((string) $incident['notification_pending_recipients'], true);
		if (!is_array($payload) || !is_array($pending) || empty($payload['rule_id'])) {
			$this->store->release_notification((int) $incident['id']);
			return;
		}
		$recipients = $this->sanitize_recipient_list($pending);
		if (empty($recipients)) {
			$this->store->release_notification((int) $incident['id']);
			return;
		}
		$failed = $this->deliver_notification(
			sanitize_key($payload['rule_id']),
			isset($payload['severity']) ? (string) $payload['severity'] : 'warning',
			isset($payload['actor_user_id']) ? (int) $payload['actor_user_id'] : 0,
			isset($payload['target_user_id']) ? (int) $payload['target_user_id'] : 0,
			isset($payload['source']) ? (string) $payload['source'] : 'web',
			isset($payload['details']) && is_array($payload['details']) ? $payload['details'] : array(),
			$recipients,
			true,
			isset($payload['detected_at']) ? (int) $payload['detected_at'] : time()
		);
		if (empty($failed)) {
			$this->store->mark_notified((int) $incident['id']);
			return;
		}
		$attempt = isset($incident['notification_attempts']) ? (int) $incident['notification_attempts'] + 1 : 1;
		$delay = min(6 * HOUR_IN_SECONDS, MINUTE_IN_SECONDS * (2 ** min(8, max(0, $attempt - 1))));
		$next_attempt = time() + $delay;
		if ($this->store->retry_queued_notification((int) $incident['id'], $failed, $next_attempt)) {
			$this->schedule_notification((int) $incident['id'], $delay);
		}
	}


	private function notify_privileged_user($user_id, $reason) {
		$user = get_userdata($user_id);
		if (!$this->is_privileged_user($user)) {
			return;
		}
		$key = 'privileged:' . $user_id;
		if (isset($this->privilege_notified[$key])) {
			return;
		}
		$this->privilege_notified[$key] = true;
		$actor = get_current_user_id();
		$details = array_merge(array(
			'target_user_id' => $user_id,
			'target_login' => $this->safe_account_label($user->user_login),
			'roles' => array_values($user->roles),
			'reason' => $reason,
		), $this->request_ip_details($actor));
		$severity = $this->actor_is_risky($actor) ? 'critical' : 'high';
		$this->event('privileged_user_granted', $severity, 'privileged-user|' . $user_id . '|' . time(), $actor, $user_id, $details, true);
		if ($severity === 'critical') {
			$this->escalate_actor_incident($actor, 'privileged_user_granted');
		}
	}

	private function send_notification($rule_id, $severity, $actor_user_id, $target_user_id, $source, $details, $allow_remote_intelligence = true, $detected_at = null) {
		$recipients = $this->notification_recipients($rule_id, $severity, $target_user_id);
		if (empty($recipients)) {
			return false;
		}
		return empty($this->deliver_notification(
			$rule_id,
			$severity,
			$actor_user_id,
			$target_user_id,
			$source,
			$details,
			$recipients,
			$allow_remote_intelligence,
			null === $detected_at ? time() : (int) $detected_at
		));
	}

	private function deliver_notification($rule_id, $severity, $actor_user_id, $target_user_id, $source, $details, $recipients, $allow_remote_intelligence, $detected_at) {
		$details = $this->notification_ip_intelligence($details, $allow_remote_intelligence);
		$site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
		$profile = $this->notification_profile($rule_id, $details);
		$severity_label = $this->notification_severity_label($severity);
		/* translators: 1: severity label, 2: incident title, 3: site name. */
		$subject = sprintf(__('[MDT Security][%1$s] %2$s | %3$s', 'mxp-dev-tools'), $severity_label, $profile['title'], $site);
		$message = $this->notification_html_message(
			$rule_id,
			$severity,
			$severity_label,
			$actor_user_id,
			$target_user_id,
			$source,
			$site,
			$profile,
			$details,
			$detected_at
		);
		$subject = sanitize_text_field((string) apply_filters('mxp_security_notification_subject', $subject, $rule_id, $severity, $details));
		$message = (string) apply_filters('mxp_security_notification_message', $message, $rule_id, $severity, $details);
		$failed = array();
		foreach ($this->sanitize_recipient_list($recipients) as $recipient) {
			if (!wp_mail($recipient, $subject, $message, array('Content-Type: text/html; charset=UTF-8'))) {
				$failed[] = $recipient;
			}
		}
		return $failed;
	}

	private function notification_html_message($rule_id, $severity, $severity_label, $actor_user_id, $target_user_id, $source, $site, $profile, $details, $detected_at) {
		$detail_rows = $this->notification_detail_rows($details);
		$highlight_rows = $this->notification_highlight_rows($rule_id, $actor_user_id, $target_user_id, $detail_rows, $detected_at);
		$highlight_keys = array();
		foreach ($highlight_rows as $row) {
			if (!empty($row['key'])) {
				$highlight_keys[] = $row['key'];
			}
		}
		$detail_rows = array_values(array_filter($detail_rows, function($row) use ($highlight_keys) {
			return empty($row['key']) || !in_array($row['key'], $highlight_keys, true);
		}));

		$meta_rows = array(
			array('label' => __('Website', 'mxp-dev-tools'), 'value' => $site),
			array('label' => __('Site URL', 'mxp-dev-tools'), 'value' => home_url('/'), 'url' => true),
			array('label' => __('Event environment', 'mxp-dev-tools'), 'value' => $this->notification_source_label($source)),
		);
		if ((int) $actor_user_id > 0 && (int) $target_user_id > 0 && (int) $actor_user_id !== (int) $target_user_id) {
			$meta_rows[] = array('label' => __('Acting user', 'mxp-dev-tools'), 'value' => $this->notification_user_label($actor_user_id));
		}
		$incident_rows = array(
			array('label' => __('Event code', 'mxp-dev-tools'), 'value' => $rule_id),
			array('label' => __('Severity', 'mxp-dev-tools'), 'value' => $severity_label . ' (' . $severity . ')'),
		);
		$severity_colors = array(
			'info' => '#2563eb',
			'warning' => '#b45309',
			'high' => '#c2410c',
			'critical' => '#b91c1c',
		);
		$accent = isset($severity_colors[$severity]) ? $severity_colors[$severity] : $severity_colors['warning'];
		/* translators: 1: security notification title, 2: security notification summary. */
		$preheader = sprintf(__('%1$s: %2$s', 'mxp-dev-tools'), $profile['title'], $profile['summary']);
		$html = '<!doctype html><html lang="' . esc_attr(str_replace('_', '-', determine_locale())) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html($profile['title']) . '</title></head><body style="margin:0;padding:0;background:#f3f4f6;color:#111827;font-family:-apple-system,BlinkMacSystemFont,&quot;Segoe UI&quot;,&quot;Noto Sans TC&quot;,Arial,sans-serif;line-height:1.6;">';
		$html .= '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">' . esc_html($preheader) . '</div>';
		$html .= '<div style="max-width:720px;margin:0 auto;padding:20px 10px;">';
		$html .= '<div style="background:#ffffff;border:1px solid #d1d5db;border-top:5px solid ' . esc_attr($accent) . ';border-radius:8px;overflow:hidden;">';
		$html .= '<div style="padding:22px 24px 18px;border-bottom:1px solid #e5e7eb;">';
		$html .= '<div style="font-size:13px;font-weight:700;color:' . esc_attr($accent) . __(';letter-spacing:.04em;">MDT Security · ', 'mxp-dev-tools') . esc_html($severity_label) . '</div>';
		$html .= '<h1 style="margin:6px 0 14px;font-size:24px;line-height:1.35;color:#111827;">' . esc_html($profile['title']) . '</h1>';
		$html .= __('<div style="margin:0 0 5px;font-size:13px;font-weight:700;color:#4b5563;">Why you\'re receiving this</div>', 'mxp-dev-tools');
		$html .= '<p style="margin:0;font-size:16px;color:#1f2937;">' . esc_html($profile['summary']) . '</p>';
		$html .= '</div><div style="padding:20px 24px 26px;">';
		$html .= $this->notification_summary_table($highlight_rows, $accent);
		if (!empty($profile['actions'])) {
			$html .= __('<h2 style="margin:24px 0 8px;font-size:18px;color:#111827;">What to do first</h2>', 'mxp-dev-tools');
			$html .= '<ol style="margin:0;padding:13px 18px 13px 36px;background:#fff7ed;border:1px solid #fed7aa;border-radius:6px;color:#7c2d12;">';
			foreach ($profile['actions'] as $action) {
				$html .= '<li style="margin:4px 0;">' . esc_html($action) . '</li>';
			}
			$html .= '</ol>';
		}
		if (!empty($detail_rows)) {
			$html .= __('<h2 style="margin:28px 0 4px;font-size:18px;color:#111827;">More event details</h2>', 'mxp-dev-tools');
			$html .= __('<p style="margin:0 0 10px;font-size:13px;color:#6b7280;">Review this only if you need to investigate further; key details shown above are not repeated here.</p>', 'mxp-dev-tools');
			$html .= $this->notification_table('', $detail_rows);
		}
		$html .= $this->notification_table(__('Notification source', 'mxp-dev-tools'), $meta_rows);
		$html .= $this->notification_table(__('Event identification', 'mxp-dev-tools'), $incident_rows);
		$html .= '</div></div>';
		$footer = __('This notification was generated automatically by MDT Security Monitor.', 'mxp-dev-tools');
		if (array_key_exists('ip', $details)) {
			$footer .= __(' IP, geolocation, and User-Agent are for verification only and should not be treated as proof of compromise on their own.', 'mxp-dev-tools');
		}
		$html .= '<p style="margin:12px 4px 0;font-size:12px;color:#6b7280;">' . esc_html($footer) . '</p>';
		$html .= '</div></body></html>';
		return $html;
	}

	private function notification_table($heading, $rows) {
		if (empty($rows)) {
			return '';
		}
		$html = '';
		if ((string) $heading !== '') {
			$html .= '<h2 style="margin:28px 0 8px;font-size:18px;color:#111827;">' . esc_html($heading) . '</h2>';
		}
		$html .= '<table role="presentation" cellspacing="0" cellpadding="0" style="width:100%;border-collapse:collapse;border:1px solid #d1d5db;font-size:14px;table-layout:fixed;">';
		foreach ($rows as $row) {
			$label = isset($row['label']) ? (string) $row['label'] : '';
			$value = isset($row['value']) ? (string) $row['value'] : '';
			$note = isset($row['note']) ? (string) $row['note'] : '';
			$value_html = nl2br(esc_html($value), false);
			if (!empty($row['url']) && wp_http_validate_url($value)) {
				$value_html = '<a href="' . esc_url($value) . '" style="color:#1d4ed8;word-break:break-all;">' . esc_html($value) . '</a>';
			}
			if ($note !== '') {
				$value_html .= '<div style="margin-top:3px;font-size:12px;line-height:1.45;color:#6b7280;">' . esc_html($note) . '</div>';
			}
			$html .= '<tr>';
			$html .= '<th scope="row" style="width:30%;padding:9px 10px;border:1px solid #d1d5db;text-align:left;vertical-align:top;color:#374151;background:#f9fafb;word-break:break-word;">' . esc_html($label) . '</th>';
			$html .= '<td style="padding:9px 10px;border:1px solid #d1d5db;vertical-align:top;color:#111827;word-break:break-word;">' . $value_html . '</td>';
			$html .= '</tr>';
		}
		$html .= '</table>';
		return $html;
	}

	private function notification_summary_table($rows, $accent) {
		if (empty($rows)) {
			return '';
		}
		$html = '<table role="presentation" cellspacing="0" cellpadding="0" style="width:100%;border-collapse:collapse;border:1px solid ' . esc_attr($accent) . ';font-size:14px;table-layout:fixed;">';
		foreach ($rows as $row) {
			$label = isset($row['label']) ? (string) $row['label'] : '';
			$value = isset($row['value']) ? (string) $row['value'] : '';
			$note = isset($row['note']) ? (string) $row['note'] : '';
			$html .= '<tr>';
			$html .= '<th scope="row" style="width:30%;padding:9px 10px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:top;color:#374151;background:#f9fafb;word-break:break-word;">' . esc_html($label) . '</th>';
			$html .= '<td style="padding:9px 10px;border-bottom:1px solid #e5e7eb;vertical-align:top;color:#111827;font-weight:600;word-break:break-word;">' . nl2br(esc_html($value), false);
			if ($note !== '') {
				$html .= '<div style="margin-top:2px;font-size:12px;font-weight:400;line-height:1.45;color:#6b7280;">' . esc_html($note) . '</div>';
			}
			$html .= '</td></tr>';
		}
		$html .= '</table>';
		return $html;
	}

	private function notification_highlight_rows($rule_id, $actor_user_id, $target_user_id, $detail_rows, $detected_at) {
		$rows = array(
			array(
				'key' => 'detected_at',
				'label' => __('Time occurred', 'mxp-dev-tools'),
				'value' => $this->notification_time((int) $detected_at),
				'note' => __('Site time zone', 'mxp-dev-tools'),
			),
		);
		if ((int) $target_user_id > 0) {
			$rows[] = array('key' => 'target_user', 'label' => __('Affected account', 'mxp-dev-tools'), 'value' => $this->notification_user_label($target_user_id));
		} elseif ((int) $actor_user_id > 0) {
			$rows[] = array('key' => 'actor_user', 'label' => __('Acting account', 'mxp-dev-tools'), 'value' => $this->notification_user_label($actor_user_id));
		}
		$priority_keys = array(
			'admin_login' => array('ip', 'login_source_status', 'ip_intel_organization'),
			'login_bruteforce_account' => array('account', 'account_attempts_15', 'ip', 'ip_attempts_10'),
			'login_password_spray' => array('ip', 'ip_accounts_10', 'ip_attempts_10'),
			'login_distributed_admin_attack' => array('account_ips_10', 'account_attempts_10', 'ip'),
			'admin_login_after_failures' => array('recent_failures', 'ip', 'login_source_status'),
			'login_after_failures' => array('recent_failures', 'ip', 'login_source_status'),
			'privileged_user_granted' => array('roles', 'reason', 'ip'),
			'admin_application_password_created' => array('application_name', 'ip', 'login_source_status'),
			'uploaded_plugin_activated' => array('plugin', 'uploaded_at', 'ip'),
			'core_checksum_anomaly' => array('finding_count', 'version', 'verification_method'),
			'core_checksum_recovered' => array('version', 'verification_method'),
			'core_checksum_unavailable' => array('consecutive_failures', 'error_codes', 'version'),
		);
		$keys = isset($priority_keys[$rule_id]) ? $priority_keys[$rule_id] : array('ip', 'login_source_status', 'plugin');
		$indexed = array();
		foreach ($detail_rows as $row) {
			if (!empty($row['key']) && !isset($indexed[$row['key']])) {
				$indexed[$row['key']] = $row;
			}
		}
		$account_keys = array('account', 'target_login', 'user_login');
		foreach ($keys as $key) {
			if ((int) $target_user_id > 0 && in_array($key, $account_keys, true)) {
				continue;
			}
			if (isset($indexed[$key])) {
				$rows[] = $indexed[$key];
			}
			if (count($rows) >= 5) {
				break;
			}
		}
		return $rows;
	}

	private function notification_profile($rule_id, $details) {
		$failures = isset($details['recent_failures']) ? (int) $details['recent_failures'] : 0;
		$finding_count = isset($details['finding_count']) ? (int) $details['finding_count'] : 0;
		$version = isset($details['version']) ? preg_replace('/[^0-9A-Za-z._-]/', '', (string) $details['version']) : '';
		$account_attempts = isset($details['account_attempts_15']) ? (int) $details['account_attempts_15'] : 0;
		$ip_attempts = isset($details['ip_attempts_10']) ? (int) $details['ip_attempts_10'] : 0;
		$ip_accounts = isset($details['ip_accounts_10']) ? (int) $details['ip_accounts_10'] : 0;
		$account_ips = isset($details['account_ips_10']) ? (int) $details['account_ips_10'] : 0;
		$source_assessment = isset($details['login_source_status']) && $details['login_source_status'] === 'new'
			? __(' No successful login from this source was recorded for this account in the past 360 days.', 'mxp-dev-tools')
			: '';
		$profiles = array(
			'admin_login' => array(
				'title' => __('Administrator login', 'mxp-dev-tools'),
				'summary' => __('An account with administrative privileges logged in to the site.', 'mxp-dev-tools') . $source_assessment,
				'actions' => array(__('Verify that the account, source IP, connection path, and time are expected.', 'mxp-dev-tools'), __('If unauthorized, reset the password immediately, revoke sessions, and review the administrator list.', 'mxp-dev-tools')),
			),
			'login_bruteforce_account' => array(
				'title' => __('Repeated login attempts against account', 'mxp-dev-tools'),
				/* translators: 1: failed attempts against the account, 2: failures from the current source. */
				'summary' => sprintf(__('The same account had %1$d failed login attempts in the past 15 minutes; the current source had %2$d failures in the past 10 minutes. The system has temporarily increased the login PoW difficulty.', 'mxp-dev-tools'), $account_attempts, $ip_attempts),
				'actions' => array(__('Verify whether the target account has elevated privileges.', 'mxp-dev-tools'), __('Review the source IP, connection path, and login records. If needed, require the user to set a strong password and enable MFA.', 'mxp-dev-tools')),
			),
			'login_password_spray' => array(
				'title' => __('Suspected password spraying attack', 'mxp-dev-tools'),
				/* translators: 1: accounts targeted by the source, 2: login attempts from the source. */
				'summary' => sprintf(__('In the past 10 minutes, the same source targeted %1$d accounts with %2$d login attempts. The system has temporarily increased login PoW difficulty for this source.', 'mxp-dev-tools'), $ip_accounts, $ip_attempts),
				'actions' => array(__('Review the source IP, connection path, and targeted accounts.', 'mxp-dev-tools'), __('Ensure administrator accounts use unique, strong passwords and prioritize enabling MFA.', 'mxp-dev-tools')),
			),
			'login_distributed_admin_attack' => array(
				'title' => __('Distributed login attempts against administrator account', 'mxp-dev-tools'),
				/* translators: 1: distinct sources, 2: total failed attempts. */
				'summary' => sprintf(__('In the past 10 minutes, %1$d sources attempted to access the same privileged account, with at least %2$d failures in total. The system has temporarily strengthened login PoW.', 'mxp-dev-tools'), $account_ips, isset($details['account_attempts_10']) ? (int) $details['account_attempts_10'] : 0),
				'actions' => array(__('Contact the administrator immediately to verify the account status.', 'mxp-dev-tools'), __('Reset weak passwords, revoke unknown sessions, and enable MFA. Do not rely solely on blocking a single IP.', 'mxp-dev-tools')),
			),
			'admin_login_after_failures' => array(
				'title' => __('Administrator logged in after multiple failures', 'mxp-dev-tools'),
				/* translators: %d: number of recent failed login attempts. */
				'summary' => sprintf(__('A privileged account logged in after %d recent failed attempts, triggering a critical security incident.', 'mxp-dev-tools'), $failures) . $source_assessment,
				'actions' => array(__('Contact the account owner immediately to verify this login.', 'mxp-dev-tools'), __('If unexpected, revoke all sessions, reset the password, and review recent plugin, user, and file changes.', 'mxp-dev-tools')),
			),
			'login_after_failures' => array(
				'title' => __('Account logged in after multiple failures', 'mxp-dev-tools'),
				/* translators: %d: number of recent failed login attempts. */
				'summary' => sprintf(__('The account logged in after %d recent failed attempts, possibly indicating a successful brute-force attack.', 'mxp-dev-tools'), $failures) . $source_assessment,
				'actions' => array(__('Contact the account owner to verify this login.', 'mxp-dev-tools'), __('If unexpected, revoke sessions, reset the password, and review recent activity on the account.', 'mxp-dev-tools')),
			),
			'privileged_user_granted' => array(
				'title' => __('High-risk privileges granted', 'mxp-dev-tools'),
				'summary' => __('A user was granted administrator privileges or high-risk privileges equivalent to manage_options.', 'mxp-dev-tools') . $source_assessment,
				'actions' => array(__('Verify that the grantor, target account, source IP, and role match the approved change request.', 'mxp-dev-tools'), __('If unexpected, remove the privileges first, then review the acting account and recent login events.', 'mxp-dev-tools')),
			),
			'admin_application_password_created' => array(
				'title' => __('Administrator Application Password created', 'mxp-dev-tools'),
				'summary' => __('A privileged account added an Application Password for API or external application access.', 'mxp-dev-tools') . $source_assessment,
				'actions' => array(__('Verify that the name, creator, and source IP match an approved integration.', 'mxp-dev-tools'), __('If unexpected, revoke the Application Password immediately and review the account\'s sessions.', 'mxp-dev-tools')),
			),
			'uploaded_plugin_activated' => array(
				'title' => __('Uploaded plugin activated', 'mxp-dev-tools'),
				'summary' => __('A plugin installed via upload was activated. This is a high-risk action that can execute arbitrary PHP code.', 'mxp-dev-tools') . $source_assessment,
				'actions' => array(__('Verify that the plugin source, filename, hash, acting account, and source IP are trusted.', 'mxp-dev-tools'), __('If unexpected, deactivate and quarantine the plugin, then review the acting account and site files.', 'mxp-dev-tools')),
			),
			'core_checksum_anomaly' => array(
				'title' => __('WordPress core file verification issue', 'mxp-dev-tools'),
				/* translators: 1: WordPress version, 2: number of integrity findings. */
				'summary' => sprintf(__('WordPress %1$s core file verification found %2$d issues.', 'mxp-dev-tools'), $version !== '' ? $version : __('Current version', 'mxp-dev-tools'), $finding_count),
				'actions' => array(
					__('Preserve backups and host access logs first. Do not overwrite files that may require forensic analysis.', 'mxp-dev-tools'),
					__('If WP-CLI is available on the host, run `wp core verify-checksums', 'mxp-dev-tools') . ($version !== '' ? ' --version=' . $version : '') . __('` to verify manually; MDT\'s automatic check does not depend on WP-CLI.', 'mxp-dev-tools'),
					__('Check the source and modification time of the files below. Quarantine unknown extra PHP files before inspection; do not run them directly.', 'mxp-dev-tools'),
				),
			),
			'core_checksum_recovered' => array(
				'title' => __('WordPress core file verification restored', 'mxp-dev-tools'),
				'summary' => __('The previous core file anomalies are no longer present, and this full verification passed.', 'mxp-dev-tools'),
				'actions' => array(__('Confirm that the repair source and change log are as expected.', 'mxp-dev-tools'), __('If the cause of the previous anomalies is unknown, review administrator accounts, plugins, and host access logs.', 'mxp-dev-tools')),
			),
			'core_checksum_unavailable' => array(
				'title' => __('WordPress core verification service temporarily unavailable', 'mxp-dev-tools'),
				'summary' => __('Official checksums could not be retrieved from WordPress.org after multiple attempts, so core integrity has not yet been verified.', 'mxp-dev-tools'),
				'actions' => array(__('Check the host\'s DNS and HTTPS connectivity and the availability of the WordPress.org API.', 'mxp-dev-tools'), __('MDT will retry automatically when the service recovers. If WP-CLI is available on the host, you can also run `wp core verify-checksums` to verify manually.', 'mxp-dev-tools')),
			),
		);
		if (isset($profiles[$rule_id])) {
			return $profiles[$rule_id];
		}
		return array(
			'title' => __('Security event detected', 'mxp-dev-tools'),
			'summary' => __('MDT Security Monitor detected an event that requires administrator review.', 'mxp-dev-tools'),
			'actions' => array(__('Review the event details below to confirm whether the action was expected.', 'mxp-dev-tools'), __('If you cannot confirm it, preserve the records and restrict access to the affected accounts or files.', 'mxp-dev-tools')),
		);
	}

	private function notification_detail_rows($details) {
		$rows = array();
		$labels = array(
			'version' => __('WordPress version', 'mxp-dev-tools'),
			'verification_method' => __('Verification method', 'mxp-dev-tools'),
			'finding_count' => __('Finding count', 'mxp-dev-tools'),
			'user_login' => __('Login username', 'mxp-dev-tools'),
			'account' => __('Target account', 'mxp-dev-tools'),
			'target_login' => __('Target account', 'mxp-dev-tools'),
			'ip' => __('Source IP', 'mxp-dev-tools'),
			'ip_network_type' => __('IP type', 'mxp-dev-tools'),
			'ip_route' => __('Connection path', 'mxp-dev-tools'),
			'ip_country' => __('Trusted proxy country hint', 'mxp-dev-tools'),
			'user_agent' => 'User-Agent',
			'ip_intel_status' => __('Basic IP intelligence', 'mxp-dev-tools'),
			'ip_intel_provider' => __('IP intelligence source', 'mxp-dev-tools'),
			'ip_intel_country' => __('Estimated country/region', 'mxp-dev-tools'),
			'ip_intel_region' => __('Estimated region', 'mxp-dev-tools'),
			'ip_intel_city' => __('Estimated network egress city', 'mxp-dev-tools'),
			'ip_intel_asn' => 'ASN',
			'ip_intel_organization' => __('Network organization', 'mxp-dev-tools'),
			'ip_intel_isp' => 'ISP',
			'ip_intel_domain' => __('Network domain', 'mxp-dev-tools'),
			'ip_intel_timezone' => __('Estimated time zone', 'mxp-dev-tools'),
			'ip_intel_checked_at' => __('Intelligence lookup time', 'mxp-dev-tools'),
			'ip_intel_database_version' => __('Local database version', 'mxp-dev-tools'),
			'login_source_status' => __('Account source assessment', 'mxp-dev-tools'),
			'login_source_previous_seen_at' => __('Previous successful login from this source', 'mxp-dev-tools'),
			'login_source_seen_count' => __('Successful logins from this source in the past 360 days', 'mxp-dev-tools'),
			'recent_failures' => __('Recent failed logins', 'mxp-dev-tools'),
			'account_attempts_10' => __('Account failures in the past 10 minutes', 'mxp-dev-tools'),
			'account_attempts_15' => __('Account failures in the past 15 minutes', 'mxp-dev-tools'),
			'account_ips_10' => __('Source IPs in the past 10 minutes', 'mxp-dev-tools'),
			'ip_attempts_10' => __('Source IP failures in the past 10 minutes', 'mxp-dev-tools'),
			'ip_accounts_10' => __('Accounts attempted by source IP', 'mxp-dev-tools'),
			'roles' => __('Assigned roles', 'mxp-dev-tools'),
			'reason' => __('Permission change source', 'mxp-dev-tools'),
			'application_name' => __('Application Password name', 'mxp-dev-tools'),
			'plugin' => __('Plugin', 'mxp-dev-tools'),
			'network_wide' => __('Network activated', 'mxp-dev-tools'),
			'uploaded_by' => __('Uploader user ID', 'mxp-dev-tools'),
			'uploaded_at' => __('Upload time', 'mxp-dev-tools'),
			'consecutive_failures' => __('Consecutive failures', 'mxp-dev-tools'),
			'error_codes' => __('Error codes', 'mxp-dev-tools'),
		);
		$notes = array(
			'verification_method' => __('MDT automatic verification does not require WP-CLI on the host', 'mxp-dev-tools'),
			'ip' => __('Client source resolved using trusted proxy rules', 'mxp-dev-tools'),
			'ip_network_type' => __('Public IP intelligence is usually unavailable for private or reserved addresses', 'mxp-dev-tools'),
			'ip_route' => __('Indicates whether the source IP was obtained directly or forwarded by a trusted proxy', 'mxp-dev-tools'),
			'ip_country' => __('A proxy-provided hint that should not be used as the sole basis for a decision', 'mxp-dev-tools'),
			'user_agent' => __('Self-reported by the client and may be modified or spoofed', 'mxp-dev-tools'),
			'ip_intel_status' => __('Intelligence lookup failures do not interrupt logins, notifications, or WP-CLI', 'mxp-dev-tools'),
			'ip_intel_provider' => __('Local data takes precedence; supplemental details such as city may come from a remote service', 'mxp-dev-tools'),
			'ip_intel_country' => __('Estimated location of the IP allocation or network egress', 'mxp-dev-tools'),
			'ip_intel_region' => __('Estimated region of the IP allocation or network egress', 'mxp-dev-tools'),
			'ip_intel_city' => __('Indicates only a possible network egress location, not the user\'s actual location', 'mxp-dev-tools'),
			'ip_intel_asn' => __('Identifies the autonomous system carrying this IP', 'mxp-dev-tools'),
			'ip_intel_organization' => __('Usually more useful than the city for identifying an ISP, data center, or corporate network', 'mxp-dev-tools'),
			'ip_intel_isp' => __('May be an upstream or reseller network; for investigation only', 'mxp-dev-tools'),
			'ip_intel_domain' => __('A domain associated with the network operator, not necessarily the user\'s company', 'mxp-dev-tools'),
			'ip_intel_timezone' => __('Derived from the estimated location; it may not match the user\'s device time zone', 'mxp-dev-tools'),
			'login_source_status' => __('Compared with HMAC digests of successful login sources from the past 360 days', 'mxp-dev-tools'),
			'recent_failures' => __('Aggregated failures in the 15 minutes before the successful login', 'mxp-dev-tools'),
			'account_attempts_10' => __('Aggregated failures for the same account', 'mxp-dev-tools'),
			'account_attempts_15' => __('Aggregated failures for the same account', 'mxp-dev-tools'),
			'account_ips_10' => __('Distinct sources attempting the same account', 'mxp-dev-tools'),
			'ip_attempts_10' => __('Aggregated failures from the same source', 'mxp-dev-tools'),
			'ip_accounts_10' => __('Distinct accounts attempted from the same source', 'mxp-dev-tools'),
		);
		$reason_labels = array(
			'created' => __('User created', 'mxp-dev-tools'),
			'role_set' => __('Role set', 'mxp-dev-tools'),
			'role_added' => __('Role added', 'mxp-dev-tools'),
			'capabilities_changed' => __('Capabilities changed directly', 'mxp-dev-tools'),
			'super_admin_granted' => __('Super Admin granted', 'mxp-dev-tools'),
		);
		foreach ($labels as $key => $label) {
			if (!array_key_exists($key, $details)) {
				continue;
			}
			if ($key === 'ip_country' && !empty($details['ip_intel_country'])) {
				continue;
			}
			$value = $details[$key];
			if ($key === 'reason' && isset($reason_labels[$value])) {
				$value = $reason_labels[$value];
			} elseif ($key === 'verification_method' && $value === 'mdt_internal') {
				$value = __('MDT built-in batch verifier (no WP-CLI required)', 'mxp-dev-tools');
			} elseif ($key === 'ip_network_type') {
				$value = $this->ip_network_type_label($value);
			} elseif ($key === 'ip_route') {
				$value = $this->ip_route_label($value);
			} elseif ($key === 'ip_country') {
				$value = $value === 'T1'
					? __('T1 (Cloudflare indicates the Tor network; supplemental only)', 'mxp-dev-tools')
					: $this->bounded_text($value, 8) . __('(provided by a verified Cloudflare edge node)', 'mxp-dev-tools');
			} elseif ($key === 'ip_intel_status') {
				$intel_source = isset($details['ip_intel_source']) ? (string) $details['ip_intel_source'] : 'remote';
				if ($value === 'available' && $intel_source === 'local_with_remote_enrichment') {
					$value = __('Retrieved (local country/ASN + remote location data)', 'mxp-dev-tools');
				} elseif ($value === 'available' && $intel_source === 'local') {
					$value = __('Retrieved (estimated from the local database)', 'mxp-dev-tools');
				} elseif ($value === 'available' && $intel_source === 'remote_fallback') {
					$value = __('Retrieved (local data unavailable; using remote fallback)', 'mxp-dev-tools');
				} elseif ($value === 'available') {
					$value = __('Retrieved (estimated by the remote service)', 'mxp-dev-tools');
				} elseif ($intel_source === 'local') {
					$value = __('Local database is not yet available; the IP was not sent to a third party', 'mxp-dev-tools');
				} elseif ($intel_source === 'remote_fallback') {
					$value = __('Local database and remote fallback are temporarily unavailable', 'mxp-dev-tools');
				} else {
					$value = __('Remote service is temporarily unavailable', 'mxp-dev-tools');
				}
			} elseif (($key === 'ip_intel_checked_at') && (int) $value > 0) {
				$value = $this->notification_time((int) $value);
			} elseif ($key === 'login_source_status') {
				$value = $this->login_source_status_label($value);
			} elseif (($key === 'uploaded_at' || $key === 'login_source_previous_seen_at') && (int) $value > 0) {
				$value = $this->notification_time((int) $value);
			} elseif (is_bool($value)) {
				$value = $value ? __('Yes', 'mxp-dev-tools') : __('No', 'mxp-dev-tools');
			} elseif (is_array($value)) {
				$value = implode(_x(', ', 'item separator', 'mxp-dev-tools'), array_map('strval', $value));
			}
			if ((string) $value !== '') {
				$rows[] = array(
					'key' => $key,
					'label' => $label,
					'value' => (string) $value,
					'note' => isset($notes[$key]) ? $notes[$key] : '',
				);
			}
		}
		if (!empty($details['ip_investigation_urls']) && is_array($details['ip_investigation_urls'])) {
			foreach ($details['ip_investigation_urls'] as $service => $url) {
				if (is_scalar($service) && is_scalar($url) && wp_http_validate_url((string) $url)) {
					$rows[] = array(
						'label' => __('IP investigation · ', 'mxp-dev-tools') . $this->bounded_text($service, 40),
						'value' => esc_url_raw((string) $url),
						'note' => __('External investigation link; cross-check results against login time and account activity', 'mxp-dev-tools'),
						'url' => true,
					);
				}
			}
		}
		if (array_key_exists('ip', $details)) {
			$rows[] = array(
				'label' => __('Interpretation limitations', 'mxp-dev-tools'),
				'value' => __('IP geolocation, ISP, ASN, and User-Agent may be inaccurate or spoofed.', 'mxp-dev-tools'),
				'note' => __('Use only as an incident correlation clue; do not use alone to confirm an intrusion or trigger blocking', 'mxp-dev-tools'),
			);
		}
		if (array_key_exists('extra_scan_complete', $details)) {
			$rows[] = array(
				'label' => __('Additional PHP file scan', 'mxp-dev-tools'),
				'value' => !empty($details['extra_scan_complete']) ? __('Complete', 'mxp-dev-tools') : __('Incomplete', 'mxp-dev-tools'),
				'note' => !empty($details['extra_scan_complete']) ? __('The additional file scope was fully scanned', 'mxp-dev-tools') : __('Existing anomalies will not be considered resolved in this scan', 'mxp-dev-tools'),
			);
		}
		if (!empty($details['findings']) && is_array($details['findings'])) {
			$type_labels = array(
				'missing' => __('Missing core file', 'mxp-dev-tools'),
				'modified' => __('Core file content differs', 'mxp-dev-tools'),
				'unexpected_php' => __('Additional PHP file', 'mxp-dev-tools'),
			);
			foreach ($details['findings'] as $finding) {
				if (!is_array($finding) || empty($finding['file'])) {
					continue;
				}
				$type = isset($finding['type']) && isset($type_labels[$finding['type']]) ? $type_labels[$finding['type']] : __('Unknown anomaly', 'mxp-dev-tools');
				$rows[] = array(
					'label' => __('Affected file', 'mxp-dev-tools'),
					'value' => $this->bounded_text($finding['file'], 500),
					'note' => $type,
				);
			}
		}
		return $rows;
	}

	private function notification_severity_label($severity) {
		$labels = array('info' => __('Info', 'mxp-dev-tools'), 'warning' => __('Warning', 'mxp-dev-tools'), 'high' => __('High risk', 'mxp-dev-tools'), 'critical' => __('Critical', 'mxp-dev-tools'));
		return isset($labels[$severity]) ? $labels[$severity] : __('Warning', 'mxp-dev-tools');
	}

	private function notification_source_label($source) {
		$labels = array(
			'wp-cli' => __('WP-CLI runtime (event triggered by the command line or a hosting scheduler)', 'mxp-dev-tools'),
			'wp-cron' => __('WP-Cron runtime', 'mxp-dev-tools'),
			'ajax' => __('WordPress AJAX request', 'mxp-dev-tools'),
			'rest' => __('WordPress REST API request', 'mxp-dev-tools'),
			'web' => __('Standard web request', 'mxp-dev-tools'),
		);
		return isset($labels[$source]) ? $labels[$source] : $this->bounded_text($source, 50);
	}

	private function notification_time($timestamp = null) {
		$timestamp = null === $timestamp ? time() : (int) $timestamp;
		if (function_exists('wp_date') && function_exists('wp_timezone')) {
			$timezone = function_exists('wp_timezone_string') ? wp_timezone_string() : 'site timezone';
			return wp_date('Y-m-d H:i:s', $timestamp, wp_timezone()) . ' (' . $timezone . ')';
		}
		return date_i18n('Y-m-d H:i:s T', $timestamp);
	}

	private function notification_user_label($user_id) {
		$user = get_userdata((int) $user_id);
		if (!$user instanceof \WP_User) {
			return 'ID ' . (int) $user_id;
		}
		$name = trim((string) $user->display_name);
		return ($name !== '' ? $name . ' ' : '') . '(' . $user->user_login . ', ID ' . (int) $user->ID . ')';
	}
	private function notification_recipients($rule_id, $severity, $target_user_id = 0) {
		$primary = MDT_SECURITY_NOTIFICATION_EMAIL !== '' ? MDT_SECURITY_NOTIFICATION_EMAIL : get_option('admin_email');
		$primary = apply_filters('mxp_security_notification_email', $primary, $rule_id, $severity);
		$candidates = is_array($primary) ? $primary : explode(',', (string) $primary);

		if (defined('MDT_DISALLOW_FILE_MODS_ADMINS') && is_array(MDT_DISALLOW_FILE_MODS_ADMINS)) {
			foreach (MDT_DISALLOW_FILE_MODS_ADMINS as $user_id) {
				$user = get_userdata((int) $user_id);
				if ($user instanceof \WP_User) {
					$candidates[] = $user->user_email;
				}
			}
		}

		$notify_login_user = defined('MDT_SECURITY_NOTIFY_LOGIN_USER') && MDT_SECURITY_NOTIFY_LOGIN_USER;
		$notify_login_user = (bool) apply_filters('mxp_security_notify_login_user', $notify_login_user, $rule_id, $severity, (int) $target_user_id);
		if ($notify_login_user && $this->is_login_notification_rule($rule_id) && (int) $target_user_id > 0) {
			$target_user = get_userdata((int) $target_user_id);
			if ($this->is_privileged_user($target_user)) {
				$candidates[] = $target_user->user_email;
			}
		}

		$recipients = $this->sanitize_recipient_list($candidates);
		$filtered = apply_filters('mxp_security_notification_recipients', $recipients, $rule_id, $severity, (int) $target_user_id);
		return $this->sanitize_recipient_list(is_array($filtered) ? $filtered : array());
	}

	private function sanitize_recipient_list($candidates) {
		$recipients = array();
		foreach (is_array($candidates) ? $candidates : array() as $candidate) {
			$email = sanitize_email(trim((string) $candidate));
			if ($email !== '' && is_email($email)) {
				$recipients[strtolower($email)] = $email;
			}
		}
		return array_values($recipients);
	}

	private function is_login_notification_rule($rule_id) {
		return in_array($rule_id, array(
			'admin_login',
			'login_bruteforce_account',
			'login_distributed_admin_attack',
			'admin_login_after_failures',
			'login_after_failures',
		), true);
	}
}
