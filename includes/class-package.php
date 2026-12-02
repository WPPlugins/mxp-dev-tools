<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Package-wide metadata shared by every plugin entry.
 */
final class MDTPackage {
	const VERSION = '3.6.46';
}

/**
 * Register the bundled translations once, regardless of which package entry loads first.
 *
 * @param string $plugin_file Absolute path to one of the package plugin entries.
 */
function register_mxp_dev_tools_textdomain($plugin_file) {
	static $registered = false;

	if ($registered) {
		return;
	}
	$registered = true;

	$load_textdomain = function () use ($plugin_file) {
		load_plugin_textdomain(
			'mxp-dev-tools',
			false,
			dirname(plugin_basename($plugin_file)) . '/languages'
		);
		$locale = function_exists('determine_locale') ? determine_locale() : get_locale();
		$bundled_catalog = dirname(__DIR__) . '/languages/mxp-dev-tools-' . $locale . '.mo';
		if (is_readable($bundled_catalog)) {
			load_textdomain('mxp-dev-tools', $bundled_catalog);
		}
	};
	if (did_action('plugins_loaded')) {
		$load_textdomain();
		return;
	}
	add_action('plugins_loaded', $load_textdomain, 0);
}

/**
 * Enqueue the package-wide stylesheet for plugin-owned admin tables.
 *
 * Callers are responsible for limiting this to their own admin surfaces.
 *
 * @param string $plugin_file Absolute path to one of the package plugin entries.
 */
function enqueue_mxp_dev_tools_admin_table_styles($plugin_file) {
	wp_enqueue_style(
		'mxp-dev-tools-admin-tables',
		plugin_dir_url($plugin_file) . 'includes/assets/css/common/admin-tables.css',
		array(),
		MDTPackage::VERSION
	);
}
