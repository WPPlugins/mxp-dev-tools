<?php
/**
 * Owned boundary for database export engines.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('WPINC')) {
	die;
}

interface MDTDatabaseExporterInterface {
	public function set_info_hook($callback);

	public function export($path);
}

final class MDTMysqldumpExporter implements MDTDatabaseExporterInterface {
	private $exporter;

	public function __construct($dsn, $username, $password, $settings) {
		$this->exporter = new \Ifsnop\Mysqldump\Mysqldump($dsn, $username, $password, $settings);
	}

	public function set_info_hook($callback) {
		$this->exporter->setInfoHook($callback);
	}

	public function export($path) {
		$this->exporter->start($path);
	}
}

final class MDTDatabaseExporterFactory {
	public static function no_compression() {
		return \Ifsnop\Mysqldump\Mysqldump::NONE;
	}

	public static function gzip_compression() {
		return \Ifsnop\Mysqldump\Mysqldump::GZIP;
	}

	public static function create($dsn, $username, $password, $settings) {
		return new MDTMysqldumpExporter($dsn, $username, $password, $settings);
	}
}
