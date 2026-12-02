<?php
/**
 * Owned boundary for serialized database value transformation.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

interface MDTSearchReplaceValueTransformerInterface {
	public function replace($search, $replacement, $value);

	public function release_errors();
}

/**
 * Limits the managed Search Replace DB dependency to its serialized-value
 * algorithm. Its constructor is deliberately bypassed so it cannot install
 * process-wide error or exception handlers or open a second database link.
 */
final class MDTSearchReplaceDBValueTransformer extends \icit_srdb implements MDTSearchReplaceValueTransformerInterface {
	public function __construct($regex = false) {
		$this->regex = (bool) $regex;
	}

	public function replace($search, $replacement, $value) {
		return parent::recursive_unserialize_replace($search, $replacement, $value);
	}

	public function release_errors() {
		$errors = $this->errors;
		$this->errors = array(
			'search'         => array(),
			'db'             => array(),
			'tables'         => array(),
			'results'        => array(),
			'exclude_tables' => array(),
			'compatibility'  => array(),
		);
		$this->error_type = 'search';
		return $errors;
	}
}
