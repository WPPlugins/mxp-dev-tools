<?php
/**
 * Owned boundary for local IP database readers.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

interface MDTIPDatabaseReaderInterface {
	public function get($ip);

	public function metadata();

	public function close();
}

final class MDTMaxMindDatabaseReader implements MDTIPDatabaseReaderInterface {
	private $reader;

	public function __construct($path) {
		$this->reader = new \MaxMind\Db\Reader($path);
	}

	public function get($ip) {
		return $this->reader->get($ip);
	}

	public function metadata() {
		return $this->reader->metadata();
	}

	public function close() {
		$this->reader->close();
	}
}

final class MDTIPDatabaseReaderFactory {
	public static function open($path) {
		return new MDTMaxMindDatabaseReader($path);
	}
}
