<?php
/**
 * Early anonymous page-cache runtime.
 *
 * This file executes before normal plugins when the owned drop-in is active.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

(static function ($config_path) {
	if (!is_string($config_path) || !is_readable($config_path)) {
		return;
	}
	$config = require $config_path;
	if (!is_array($config)
		|| empty($config['enabled'])
		|| !isset($config['owner'])
		|| 'MXP_PAGE_CACHE_DROPIN_V1' !== $config['owner']) {
		return;
	}

	$required = array(
		__DIR__ . '/class-request-policy.php',
		__DIR__ . '/class-key-builder.php',
		__DIR__ . '/class-response-policy.php',
		__DIR__ . '/class-store.php',
	);
	foreach ($required as $file) {
		if (!is_readable($file)) {
			return;
		}
		require_once $file;
	}

	$request = (new MDTPageCacheRequestPolicy())->evaluate($_SERVER, $_COOKIE, $config);
	$debug = !empty($config['debug_header']);
	$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : '';
	$send_status = static function ($value) use ($debug, $method) {
		if ($debug && in_array($method, array('GET', 'HEAD'), true) && !headers_sent()) {
			header('X-MXP-Cache: ' . $value, true);
		}
	};
	if (empty($request['eligible'])) {
		$send_status('BYPASS; reason=' . (isset($request['reason']) ? $request['reason'] : 'request'));
		return;
	}

	$key = (new MDTPageCacheKeyBuilder())->build(
		isset($config['generation']) ? $config['generation'] : '',
		isset($config['scheme']) ? $config['scheme'] : '',
		$request['host'],
		$request['path'],
		$request['query']
	);
	if (false === $key || empty($config['cache_root'])) {
		$send_status('BYPASS; reason=config');
		return;
	}

	$store = new MDTPageCacheStore($config['cache_root']);
	$now = time();
	$serve_entry = static function (array $entry, $lock = null) use ($store, $request, $send_status, $now) {
		$metadata = $entry['metadata'];
		$etag = isset($metadata['etag']) ? (string) $metadata['etag'] : '';
		$last_modified = isset($metadata['created_at']) ? (int) $metadata['created_at'] : $now;
		$not_modified = '' !== $etag
			&& isset($_SERVER['HTTP_IF_NONE_MATCH'])
			&& trim((string) $_SERVER['HTTP_IF_NONE_MATCH']) === $etag;
		if (!$not_modified && !empty($_SERVER['HTTP_IF_MODIFIED_SINCE'])) {
			$modified_since = strtotime((string) $_SERVER['HTTP_IF_MODIFIED_SINCE']);
			$not_modified = false !== $modified_since && $modified_since >= $last_modified;
		}
		if (!headers_sent()) {
			header('Content-Type: ' . (isset($metadata['content_type']) ? $metadata['content_type'] : 'text/html; charset=UTF-8'), true);
			header('Cache-Control: private, no-cache, must-revalidate, max-age=0', true);
			header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $last_modified) . ' GMT', true);
			if ('' !== $etag) {
				header('ETag: ' . $etag, true);
			}
			header('Age: ' . max(0, $now - $last_modified), true);
			header('Content-Length: ' . (int) $metadata['length'], true);
		}
		$send_status('HIT');
		if ($not_modified) {
			http_response_code(304);
			$store->close($entry);
			$store->release_lock($lock);
			exit;
		}
		if ('HEAD' !== $request['method']) {
			fpassthru($entry['handle']);
		}
		$store->close($entry);
		$store->release_lock($lock);
		exit;
	};

	$entry = $store->open($config['generation'], $key, $now);
	if (!empty($entry['hit'])) {
		$serve_entry($entry);
	}
	if (empty($request['write_allowed'])) {
		$send_status('MISS');
		return;
	}

	$lock = $store->acquire_lock($config['generation'], $key, 200);
	if (false === $lock) {
		$send_status('BYPASS; reason=busy');
		return;
	}
	$entry = $store->open($config['generation'], $key, time());
	if (!empty($entry['hit'])) {
		$serve_entry($entry, $lock);
	}

	$send_status('MISS');
	$response_policy = new MDTPageCacheResponsePolicy();
	$generation = $config['generation'];
	$ttl = max(60, isset($config['ttl']) ? (int) $config['ttl'] : 3600);
	ob_start(static function ($body, $phase) use ($response_policy, $store, $generation, $key, $ttl, $lock) {
		if (0 === ($phase & PHP_OUTPUT_HANDLER_FINAL)) {
			return $body;
		}
		$status_code = http_response_code();
		$context = array(
			'donotcachepage' => defined('DONOTCACHEPAGE') && DONOTCACHEPAGE,
			'is_404' => function_exists('is_404') && is_404(),
			'is_search' => function_exists('is_search') && is_search(),
			'is_feed' => function_exists('is_feed') && is_feed(),
			'is_preview' => function_exists('is_preview') && is_preview(),
			'is_password_protected' => function_exists('post_password_required') && post_password_required(),
			'is_user_logged_in' => function_exists('is_user_logged_in') && is_user_logged_in(),
		);
		$decision = $response_policy->evaluate((int) $status_code, headers_list(), $body, $context);
		if (!empty($decision['eligible'])) {
			$created_at = time();
			$store->write($generation, $key, $body, array(
				'created_at' => $created_at,
				'expires_at' => $created_at + $ttl,
				'content_type' => $decision['content_type'],
				'etag' => '"' . substr(hash('sha256', $key . '|' . $created_at), 0, 32) . '"',
			));
		}
		$store->release_lock($lock);
		return $body;
	});
})(isset($mdt_page_cache_config_path) ? $mdt_page_cache_config_path : null);
