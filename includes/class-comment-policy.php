<?php
/**
 * Default-closed comment policy with native per-post overrides.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTCommentPolicy {
	const MIGRATION_OPTION = 'mdt_comment_policy_migration_version';
	const MIGRATION_VERSION = 1;

	private $default_open_post_types;

	public function __construct($enabled, $default_open_post_types) {
		$this->default_open_post_types = $default_open_post_types;
		if (!(bool) $enabled) {
			return;
		}

		add_filter('get_default_comment_status', array($this, 'filter_default_comment_status'), 10, 3);
		add_filter('comments_open', array($this, 'guard_comments_until_migrated'), PHP_INT_MAX, 2);
		add_action('admin_init', array($this, 'maybe_migrate_existing_content'), 1);
	}

	public function filter_default_comment_status($status, $post_type, $comment_type) {
		if ('comment' !== $comment_type || !is_string($post_type)) {
			return $status;
		}
		return in_array($post_type, $this->default_open_post_types(), true) ? 'open' : 'closed';
	}

	/**
	 * Existing non-allowlisted content remains fail-closed until its one-time
	 * database normalization succeeds. Afterwards native comment_status is the
	 * sole per-item authority, including explicit opens outside the allowlist.
	 */
	public function guard_comments_until_migrated($comments_open, $post_id) {
		if (!$comments_open || $this->migration_is_complete()) {
			return (bool) $comments_open;
		}

		$post_type = get_post_type(absint($post_id));
		return is_string($post_type)
			&& in_array($post_type, $this->default_open_post_types(), true);
	}

	public function maybe_migrate_existing_content() {
		if ($this->migration_is_complete() || !current_user_can('manage_options')) {
			return;
		}
		$this->migrate_existing_content();
	}

	public function migrate_existing_content() {
		global $wpdb;

		if ($this->migration_is_complete()) {
			return true;
		}

		$post_types = $this->default_open_post_types();
		$where = "comment_status = 'open'";
		if (!empty($post_types)) {
			$placeholders = implode(', ', array_fill(0, count($post_types), '%s'));
			$where .= $wpdb->prepare(" AND post_type NOT IN ($placeholders)", $post_types);
		}

		do {
			$post_ids = $wpdb->get_col(
				"SELECT ID FROM {$wpdb->posts} WHERE {$where} ORDER BY ID ASC LIMIT 500" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			if ('' !== $wpdb->last_error) {
				return false;
			}
			$post_ids = array_filter(array_map('absint', $post_ids));
			if (empty($post_ids)) {
				break;
			}

			$id_placeholders = implode(', ', array_fill(0, count($post_ids), '%d'));
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->posts} SET comment_status = 'closed' WHERE ID IN ($id_placeholders) AND comment_status = 'open'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$post_ids
				)
			);
			if (false === $updated) {
				return false;
			}
			foreach ($post_ids as $post_id) {
				clean_post_cache($post_id);
			}
		} while (500 === count($post_ids));

		if (false === get_option(self::MIGRATION_OPTION, false)) {
			$completed = add_option(self::MIGRATION_OPTION, self::MIGRATION_VERSION, '', 'no');
		} else {
			$completed = update_option(self::MIGRATION_OPTION, self::MIGRATION_VERSION, false);
		}
		return $completed || $this->migration_is_complete();
	}

	public function default_open_post_types() {
		$value = $this->default_open_post_types;
		if (is_string($value)) {
			$value = array($value);
		}
		if (!is_array($value)) {
			$value = array();
		}

		$value = apply_filters('mxp_dev_comment_default_open_post_types', $value);
		if (!is_array($value)) {
			return array();
		}

		$post_types = array();
		foreach ($value as $post_type) {
			if (!is_string($post_type)) {
				continue;
			}
			$post_type = sanitize_key($post_type);
			if ('' !== $post_type) {
				$post_types[$post_type] = $post_type;
			}
		}
		return array_values($post_types);
	}

	private function migration_is_complete() {
		return (int) get_option(self::MIGRATION_OPTION, 0) >= self::MIGRATION_VERSION;
	}
}
