<?php
/**
 * WordPress database adapter for the managed Search Replace DB dependency.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

require_once __DIR__ . '/dependencies/class-search-replace-value-transformer.php';

interface MDTSearchReplaceEngineInterface {
	public function get_report();

	public function get_errors();
}

/**
 * Runs serialized-data replacement through WordPress' active database
 * connection. The managed dependency is confined to value transformation and
 * cannot install process-wide handlers or open a second database connection.
 */
final class MDTWordPressSearchReplaceDB implements MDTSearchReplaceEngineInterface {
	public $dbname = '';
	public $report_change_num = 10;
	public $search = false;
	public $replace = false;
	public $tables = array();
	public $exclude_tables = array();
	public $exclude_cols = array();
	public $include_cols = array();
	public $dry_run = true;
	public $regex = false;
	public $page_size = 50000;
	public $verbose = false;
	public $debug = false;
	public $db;
	public $report = array();
	public $errors = array(
		'search'         => array(),
		'db'             => array(),
		'tables'         => array(),
		'results'        => array(),
		'exclude_tables' => array(),
		'compatibility'  => array(),
	);
	public $error_type = 'search';

	private $transformer;
	private $serialization_environment_active = false;

	public function __construct($args) {
		$args = array_merge(
			array(
				'dbname'        => '',
				'search'        => '',
				'replace'       => '',
				'tables'        => array(),
				'exclude_tables' => array(),
				'exclude_cols'  => array(),
				'include_cols'  => array(),
				'dry_run'       => true,
				'regex'         => false,
				'page_size'     => 500,
				'verbose'       => false,
				'debug'         => false,
			),
			is_array($args) ? $args : array()
		);

		foreach (array('exclude_cols', 'include_cols', 'tables', 'exclude_tables') as $maybe_string_arg) {
			if (is_string($args[$maybe_string_arg])) {
				$args[$maybe_string_arg] = array_filter(array_map('trim', explode(',', $args[$maybe_string_arg])));
			}
		}
		foreach ($args as $property => $value) {
			if (is_string($value)) {
				$value = stripcslashes($value);
			} elseif (is_array($value)) {
				$value = array_map('stripcslashes', $value);
			}
			if (property_exists($this, $property)) {
				$this->$property = $value;
			}
		}

		if (!defined('STDIN')) {
			@set_time_limit(60 * 10);
			@ini_set('memory_limit', '1024M');
		}

		$this->db_setup();
		$this->transformer = new MDTSearchReplaceDBValueTransformer($this->regex);
		$this->transformer->verbose = $this->verbose;
		$this->report = $this->with_serialization_environment(function () {
			return $this->run_search();
		});
	}

	public function get_report() {
		return $this->report;
	}

	public function get_errors() {
		return $this->errors;
	}

	public function db_setup() {
		global $wpdb;
		$this->db = $wpdb;
	}

	public function db_valid() {
		return $this->db instanceof \wpdb;
	}

	public function db_escape($string) {
		return "'" . addslashes($string) . "'";
	}

	public function db_free_result($data) {
		$this->db->flush();
	}

	public function recursive_unserialize_replace($search = '', $replacement = '', $value = '') {
		if (!$this->serialization_environment_active) {
			return $this->with_serialization_environment(function () use ($search, $replacement, $value) {
				return $this->transform_value($search, $replacement, $value);
			});
		}
		return $this->transform_value($search, $replacement, $value);
	}

	public function replacer($search = '', $replace = '', $tables = array(), $exclude_tables = array()) {
		$search = (string) $search;
		if ('' === $search) {
			$this->add_error('Search string is empty', 'search');
			return false;
		}

		$report = array(
			'tables'        => 0,
			'rows'          => 0,
			'change'        => 0,
			'updates'       => 0,
			'start'         => microtime(true),
			'end'           => microtime(true),
			'errors'        => array(),
			'table_reports' => array(),
		);
		$table_report = array(
			'rows'    => 0,
			'change'  => 0,
			'changes' => array(),
			'updates' => 0,
			'start'   => microtime(true),
			'end'     => microtime(true),
			'errors'  => array(),
		);
		$dry_run = $this->dry_run;
		$errors = $this->errors;
		$dbname = '';
		if ('' !== $this->dbname) {
			$dbname = "`{$this->dbname}`.";
		}
		if ($this->dry_run && !in_array('The dry-run option was selected. No replacements will be made.', $errors['results'])) {
			$this->add_error('The dry-run option was selected. No replacements will be made.', 'results');
		}

		if (empty($tables)) {
			$this->add_error('Table is empty', 'search');
			return false;
		}

		foreach ($tables as $table) {
			if (in_array($table, $exclude_tables)) {
				$this->add_error('Ignoring Table: ' . $table);
				continue;
			}

			$report['tables']++;
			list($primary_key, $columns) = $this->get_columns($table);
			if (null === $primary_key || empty($primary_key)) {
				$this->add_error("The table \"{$table}\" has no primary key. Changes will have to be made manually.", 'results');
				continue;
			}

			$new_table_report = $table_report;
			$new_table_report['start'] = microtime(true);
			$this->log('search_replace_table_start', $table, $search, $replace);
			$page_size = $this->page_size;
			$offset = 0;

			while (true) {
				$data = $this->db->get_results(
					$this->db->prepare("SELECT * FROM {$dbname}{$table} LIMIT %d, %d;", $offset, $page_size),
					ARRAY_A
				);
				$count = count($data);

				foreach ($data as $row) {
					$report['rows']++;
					$new_table_report['rows']++;
					$update_sql = array();
					$where_sql = array();
					$update = false;

					foreach ($columns as $column) {
						$edited_data = $data_to_fix = $row[$column];
						if (in_array($column, $primary_key)) {
							$where_sql[] = "`{$column}` = " . $this->db_escape($data_to_fix);
							continue;
						}
						if (in_array($column, $this->exclude_cols)) {
							continue;
						}
						if (!empty($this->include_cols) && !in_array($column, $this->include_cols)) {
							continue;
						}

						$edited_data = $this->recursive_unserialize_replace($search, $replace, $data_to_fix);
						if ($edited_data != $data_to_fix) {
							$report['change']++;
							$new_table_report['change']++;
							if ($new_table_report['change'] <= $this->report_change_num) {
								$new_table_report['changes'][] = array(
									'row'    => $new_table_report['rows'],
									'column' => $column,
									'from'   => $data_to_fix,
									'to'     => $edited_data,
								);
							}
							$update_sql[] = "`{$column}` = " . $this->db_escape($edited_data);
							$update = true;
						}
					}

					if (!$dry_run && $update && !empty($where_sql)) {
						$sql = 'UPDATE ' . $dbname . $table . ' SET ' . implode(', ', $update_sql) . ' WHERE ' . implode(' AND ', array_filter($where_sql));
						$this->log('SQL', $sql);
						$result = $this->db->query($sql);
						if (false === $result) {
							$this->add_error($this->db->last_error . PHP_EOL . 'Last Query:' . $this->db->last_query, 'results');
						} else {
							$report['updates']++;
							$new_table_report['updates']++;
						}
					}
				}

				$this->db_free_result($data);
				if ($count < $page_size) {
					break;
				}
				$offset += $page_size;
			}

			$new_table_report['end'] = microtime(true);
			$report['table_reports'][$table] = $new_table_report;
			$this->log('search_replace_table_end', $table, $new_table_report);
		}

		$report['end'] = microtime(true);
		$this->log('search_replace_end', $search, $replace, $report);
		return $report;
	}

	public function get_columns($table) {
		$primary_key = array();
		$columns = array();
		$dbname = '';
		if ('' !== $this->dbname) {
			$dbname = "`{$this->dbname}`.";
		}
		$table_desc = $this->db->get_results("DESCRIBE {$dbname}{$table}", ARRAY_A);
		foreach ($table_desc as $field) {
			$columns[] = $field['Field'];
			if ('PRI' === $field['Key']) {
				$primary_key[] = $field['Field'];
			}
		}
		return array($primary_key, $columns);
	}

	public function log($type = '') {
		$args = array_slice(func_get_args(), 1);
		if ($this->verbose) {
			echo "{$type}: ";
			print_r($args);
			echo "\n";
		}
		return $args;
	}

	public function add_error($error, $type = null) {
		if (null !== $type) {
			$this->error_type = $type;
		}
		$this->errors[$this->error_type][] = $error;
		$this->log('error', $this->error_type, $error);
	}

	private function transform_value($search, $replacement, $value) {
		$result = $this->transformer->replace($search, $replacement, $value);
		foreach ($this->transformer->release_errors() as $type => $errors) {
			foreach ($errors as $error) {
				$this->add_error($error, $type);
			}
		}
		return $result;
	}

	private function run_search() {
		if (!$this->db_valid()) {
			return $this->report;
		}
		if (is_array($this->search)) {
			$report = array();
			for ($index = 0; $index < count($this->search); $index++) {
				$report[$index] = $this->replacer(
					$this->search[$index],
					$this->replace[$index],
					$this->tables,
					$this->exclude_tables
				);
			}
			return $report;
		}
		return $this->replacer($this->search, $this->replace, $this->tables, $this->exclude_tables);
	}

	private function with_serialization_environment($callback) {
		$previous_encoding = function_exists('mb_regex_encoding') ? mb_regex_encoding() : null;
		$previous_callback = ini_get('unserialize_callback_func');
		$previous_active = $this->serialization_environment_active;
		if (function_exists('mb_regex_encoding')) {
			mb_regex_encoding('UTF-8');
		}
		ini_set('unserialize_callback_func', 'object_serializer');
		$this->serialization_environment_active = true;

		try {
			return $callback();
		} finally {
			$this->serialization_environment_active = $previous_active;
			ini_set('unserialize_callback_func', false === $previous_callback ? '' : (string) $previous_callback);
			if (null !== $previous_encoding) {
				mb_regex_encoding($previous_encoding);
			}
		}
	}
}

final class MDTSearchReplaceEngineFactory {
	public static function create($args) {
		return new MDTWordPressSearchReplaceDB($args);
	}
}
