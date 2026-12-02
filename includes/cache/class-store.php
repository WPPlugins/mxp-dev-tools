<?php
/**
 * Atomic immutable-response file store for page caching.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTPageCacheStore {
	private const FILE_PREFIX = "MXPC1 ";
	private const MAX_HEADER_BYTES = 4096;

	private $root;

	public function __construct($root) {
		$this->root = rtrim((string) $root, '/\\');
	}

	public function write($generation, $key, $body, array $metadata) {
		$path = $this->cache_path($generation, $key);
		if (false === $path || !$this->ensure_directory(dirname($path))) {
			return false;
		}
		$body = (string) $body;
		$metadata['schema'] = 1;
		$metadata['length'] = strlen($body);
		$encoded = json_encode($metadata, JSON_UNESCAPED_SLASHES);
		if (!is_string($encoded)) {
			return false;
		}
		$header = self::FILE_PREFIX . $encoded . "\n";
		if (strlen($header) > self::MAX_HEADER_BYTES) {
			return false;
		}

		$temporary = tempnam(dirname($path), 'mxp-cache-');
		if (false === $temporary) {
			return false;
		}
		$handle = @fopen($temporary, 'wb');
		if (false === $handle) {
			@unlink($temporary);
			return false;
		}
		$written = false;
		if (flock($handle, LOCK_EX)) {
			$written = $this->write_all($handle, $header) && $this->write_all($handle, $body) && fflush($handle);
			flock($handle, LOCK_UN);
		}
		fclose($handle);
		if (!$written) {
			@unlink($temporary);
			return false;
		}
		@chmod($temporary, 0644);
		if (!@rename($temporary, $path)) {
			@unlink($temporary);
			return false;
		}
		return true;
	}

	public function open($generation, $key, $now = null) {
		$path = $this->cache_path($generation, $key);
		if (false === $path || !is_file($path)) {
			return array('hit' => false, 'reason' => 'missing');
		}
		$handle = @fopen($path, 'rb');
		if (false === $handle) {
			return array('hit' => false, 'reason' => 'unreadable');
		}
		$header = fgets($handle, self::MAX_HEADER_BYTES + 1);
		if (!is_string($header) || 0 !== strpos($header, self::FILE_PREFIX) || strlen($header) > self::MAX_HEADER_BYTES) {
			fclose($handle);
			return array('hit' => false, 'reason' => 'format');
		}
		$metadata = json_decode(trim(substr($header, strlen(self::FILE_PREFIX))), true);
		$offset = ftell($handle);
		$stat = fstat($handle);
		if (!is_array($metadata)
			|| 1 !== (isset($metadata['schema']) ? (int) $metadata['schema'] : 0)
			|| !isset($metadata['expires_at'], $metadata['length'])
			|| !is_array($stat)
			|| (int) $metadata['length'] !== (int) $stat['size'] - (int) $offset) {
			fclose($handle);
			return array('hit' => false, 'reason' => 'metadata');
		}
		$now = null === $now ? time() : (int) $now;
		if ((int) $metadata['expires_at'] <= $now) {
			fclose($handle);
			return array('hit' => false, 'reason' => 'expired');
		}
		return array(
			'hit' => true,
			'reason' => '',
			'handle' => $handle,
			'metadata' => $metadata,
			'path' => $path,
		);
	}

	public function close(array $entry) {
		if (isset($entry['handle']) && is_resource($entry['handle'])) {
			fclose($entry['handle']);
		}
	}
	public function delete($generation, $key) {
		$path = $this->cache_path($generation, $key);
		if (false === $path || !is_file($path)) {
			return false;
		}
		return @unlink($path);
	}

	public function acquire_lock($generation, $key, $timeout_milliseconds = 200) {
		$path = $this->cache_path($generation, $key);
		if (false === $path || !$this->ensure_directory(dirname($path))) {
			return false;
		}
		$handle = @fopen($path . '.lock', 'c');
		if (false === $handle) {
			return false;
		}
		$deadline = microtime(true) + max(0, (int) $timeout_milliseconds) / 1000;
		do {
			if (flock($handle, LOCK_EX | LOCK_NB)) {
				return $handle;
			}
			usleep(10000);
		} while (microtime(true) < $deadline);
		fclose($handle);
		return false;
	}

	public function release_lock($handle) {
		if (!is_resource($handle)) {
			return;
		}
		flock($handle, LOCK_UN);
		fclose($handle);
	}

	public function garbage_collect($current_generation, $limit = 500, $now = null) {
		$current_generation = (string) $current_generation;
		$limit = max(1, (int) $limit);
		$now = null === $now ? time() : (int) $now;
		$result = array('deleted' => 0, 'remaining' => false);
		if (!is_dir($this->root)) {
			return $result;
		}
		try {
			$generations = new \FilesystemIterator($this->root, \FilesystemIterator::SKIP_DOTS);
		} catch (\UnexpectedValueException $error) {
			return $result;
		}
		foreach ($generations as $generation) {
			if ($generation->isLink()) {
				if (@unlink($generation->getPathname())) {
					$result['deleted']++;
				}
				continue;
			}
			if (!$generation->isDir()) {
				continue;
			}
			$is_current = $generation->getFilename() === $current_generation;
			try {
				$entries = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator($generation->getPathname(), \FilesystemIterator::SKIP_DOTS),
					\RecursiveIteratorIterator::CHILD_FIRST
				);
			} catch (\UnexpectedValueException $error) {
				continue;
			}
			foreach ($entries as $entry) {
				if ( $entry->isDir() && ! $entry->isLink() ) {
					if ( ! $is_current ) {
						@rmdir( $entry->getPathname() );
					}
					continue;
				}
				$delete = !$is_current;
				if ($is_current && 'cache' === strtolower($entry->getExtension())) {
					$delete = $this->cache_file_is_expired_or_invalid($entry->getPathname(), $now);
				} elseif ($is_current && 'lock' === strtolower($entry->getExtension())) {
					$delete = $entry->getMTime() < $now - 3600;
				}
				if ($delete && @unlink($entry->getPathname())) {
					$result['deleted']++;
					if ($result['deleted'] >= $limit) {
						$result['remaining'] = true;
						return $result;
					}
				}
			}
			if (!$is_current) {
				@rmdir($generation->getPathname());
			}
		}
		return $result;
	}


	public function cache_path($generation, $key) {
		$generation = (string) $generation;
		$key = strtolower((string) $key);
		if ('' === $this->root
			|| 1 !== preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $generation)
			|| 1 !== preg_match('/\A[a-f0-9]{64}\z/', $key)) {
			return false;
		}
		return $this->root . DIRECTORY_SEPARATOR . $generation . DIRECTORY_SEPARATOR . substr($key, 0, 2) . DIRECTORY_SEPARATOR . $key . '.cache';
	}

	private function ensure_directory($directory) {
		if (is_dir($directory)) {
			return true;
		}
		return @mkdir($directory, 0755, true) || is_dir($directory);
	}
	private function cache_file_is_expired_or_invalid($path, $now) {
		$handle = @fopen($path, 'rb');
		if (false === $handle) {
			return true;
		}
		$header = fgets($handle, self::MAX_HEADER_BYTES + 1);
		fclose($handle);
		if (!is_string($header) || 0 !== strpos($header, self::FILE_PREFIX) || strlen($header) > self::MAX_HEADER_BYTES) {
			return true;
		}
		$metadata = json_decode(trim(substr($header, strlen(self::FILE_PREFIX))), true);
		return !is_array($metadata)
			|| !isset($metadata['expires_at'])
			|| (int) $metadata['expires_at'] <= (int) $now;
	}


	private function write_all($handle, $content) {
		$length = strlen($content);
		$offset = 0;
		while ($offset < $length) {
			$written = fwrite($handle, substr($content, $offset));
			if (false === $written || 0 === $written) {
				return false;
			}
			$offset += $written;
		}
		return true;
	}
}
