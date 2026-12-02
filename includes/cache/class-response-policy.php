<?php
/**
 * Final response eligibility for anonymous page caching.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTPageCacheResponsePolicy {
	public function evaluate($status_code, array $headers, $body, array $context = array()) {
		if (200 !== (int) $status_code) {
			return $this->rejected('status');
		}
		foreach (array('donotcachepage', 'is_404', 'is_search', 'is_feed', 'is_preview', 'is_password_protected', 'is_user_logged_in') as $flag) {
			if (!empty($context[$flag])) {
				return $this->rejected($flag);
			}
		}

		$headers = $this->normalize_headers($headers);
		if (!empty($headers['set-cookie'])) {
			return $this->rejected('set-cookie');
		}
		$cache_control = implode(',', isset($headers['cache-control']) ? $headers['cache-control'] : array());
		if (preg_match('/(?:^|,)\s*(?:no-store|no-cache|private)(?:\s|,|=|$)/i', $cache_control)) {
			return $this->rejected('cache-control');
		}
		$content_disposition = implode(',', isset($headers['content-disposition']) ? $headers['content-disposition'] : array());
		if (false !== stripos($content_disposition, 'attachment')) {
			return $this->rejected('attachment');
		}
		$content_type = isset($headers['content-type'][0]) ? strtolower($headers['content-type'][0]) : '';
		if (0 !== strpos($content_type, 'text/html')) {
			return $this->rejected('content-type');
		}
		if (!$this->vary_is_supported(isset($headers['vary']) ? $headers['vary'] : array())) {
			return $this->rejected('vary');
		}

		$body = (string) $body;
		if (strlen($body) < 128 || false === stripos($body, '</html>')) {
			return $this->rejected('incomplete-html');
		}
		return array(
			'eligible' => true,
			'reason' => '',
			'content_type' => isset($headers['content-type'][0]) ? $headers['content-type'][0] : 'text/html; charset=UTF-8',
		);
	}

	private function normalize_headers(array $headers) {
		$normalized = array();
		foreach ($headers as $name => $value) {
			if (is_int($name)) {
				$separator = strpos((string) $value, ':');
				if (false === $separator) {
					continue;
				}
				$name = substr((string) $value, 0, $separator);
				$value = trim(substr((string) $value, $separator + 1));
			}
			$name = strtolower(trim((string) $name));
			if ('' === $name) {
				continue;
			}
			$values = is_array($value) ? $value : array($value);
			foreach ($values as $header_value) {
				$normalized[$name][] = trim((string) $header_value);
			}
		}
		return $normalized;
	}

	private function vary_is_supported(array $values) {
		foreach ($values as $value) {
			foreach (explode(',', strtolower((string) $value)) as $dimension) {
				$dimension = trim($dimension);
				if ('' !== $dimension && 'accept-encoding' !== $dimension) {
					return false;
				}
			}
		}
		return true;
	}

	private function rejected($reason) {
		return array('eligible' => false, 'reason' => (string) $reason);
	}
}
