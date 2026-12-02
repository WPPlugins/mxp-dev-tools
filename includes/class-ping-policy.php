<?php
/**
 * Runtime Trackback blocking and external Pingback policy.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTPingPolicy {
	private $trackbacks_disabled;
	private $allow_external_pingbacks;

	public function __construct($trackbacks_disabled, $allow_external_pingbacks) {
		$this->trackbacks_disabled = (bool) $trackbacks_disabled;
		$this->allow_external_pingbacks = (bool) $allow_external_pingbacks;

		if ($this->trackbacks_disabled) {
			add_action('pre_trackback_post', array($this, 'reject_trackback_request'), 0, 6);
		}
		add_filter('pingback_ping_source_uri', array($this, 'filter_pingback_source'), 0, 2);
		add_filter('pre_comment_approved', array($this, 'filter_comment_approval'), 10, 2);
	}

	/**
	 * Return the native Trackback protocol error before duplicate queries or writes.
	 */
	public function reject_trackback_request() {
		if (function_exists('trackback_response')) {
			trackback_response(1, __('Trackbacks are disabled by this site.'));
		}
	}

	/**
	 * External Pingbacks follow the constant default and may be narrowed per request.
	 * When disabled, only published posts on this exact WordPress origin may interact.
	 */
	public function filter_pingback_source($source_url, $target_url) {
		$allow_external = apply_filters(
			'mxp_dev_allow_external_pingbacks',
			$this->allow_external_pingbacks,
			$source_url,
			$target_url
		);
		if ((bool) $allow_external) {
			return $source_url;
		}

		return $this->is_internal_pingback($source_url, $target_url) ? $source_url : '';
	}

	/**
	 * Defense in depth for callers that insert comments without the public endpoints.
	 */
	public function filter_comment_approval($approved, $commentdata) {
		if (is_wp_error($approved) || !is_array($commentdata)) {
			return $approved;
		}

		$comment_type = isset($commentdata['comment_type']) ? $commentdata['comment_type'] : '';
		if ($this->trackbacks_disabled && 'trackback' === $comment_type) {
			return new \WP_Error('mdt_trackbacks_disabled', __('Trackbacks are disabled by this site.'));
		}
		if ('pingback' !== $comment_type) {
			return $approved;
		}

		$source_url = isset($commentdata['comment_author_url']) ? $commentdata['comment_author_url'] : '';
		$post_id = isset($commentdata['comment_post_ID']) ? absint($commentdata['comment_post_ID']) : 0;
		$target_url = $post_id ? get_permalink($post_id) : '';
		if ('' === $this->filter_pingback_source($source_url, $target_url)) {
			return new \WP_Error('mdt_external_pingbacks_disabled', __('External Pingbacks are disabled by this site.'));
		}

		return $approved;
	}

	private function is_internal_pingback($source_url, $target_url) {
		$source_id = $this->published_post_id_for_url($source_url);
		$target_id = $this->published_post_id_for_url($target_url);
		return $source_id > 0 && $target_id > 0 && $source_id !== $target_id;
	}

	private function published_post_id_for_url($url) {
		if (!is_string($url) || !$this->has_site_origin($url)) {
			return 0;
		}

		$post_id = url_to_postid($url);
		if (!$post_id || 'publish' !== get_post_status($post_id)) {
			return 0;
		}
		return (int) $post_id;
	}

	private function has_site_origin($url) {
		$url_parts = wp_parse_url($url);
		$home_parts = wp_parse_url(home_url('/'));
		if (!is_array($url_parts) || !is_array($home_parts)
			|| empty($url_parts['scheme']) || empty($url_parts['host'])
			|| empty($home_parts['scheme']) || empty($home_parts['host'])
			|| isset($url_parts['user']) || isset($url_parts['pass'])) {
			return false;
		}

		$url_scheme = strtolower($url_parts['scheme']);
		$home_scheme = strtolower($home_parts['scheme']);
		if (!in_array($url_scheme, array('http', 'https'), true) || $url_scheme !== $home_scheme) {
			return false;
		}

		$url_host = strtolower(rtrim($url_parts['host'], '.'));
		$home_host = strtolower(rtrim($home_parts['host'], '.'));
		return $url_host === $home_host
			&& $this->effective_port($url_parts, $url_scheme) === $this->effective_port($home_parts, $home_scheme);
	}

	private function effective_port($parts, $scheme) {
		if (isset($parts['port'])) {
			return (int) $parts['port'];
		}
		return 'https' === $scheme ? 443 : 80;
	}
}
