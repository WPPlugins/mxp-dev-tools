<?php
/**
 * Shared administrative access defaults for the main plugin entry.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTAdministrativeAccessPolicy {
	const MAIN_MENU_CAPABILITY = 'administrator';

	public static function main_menu_capability() {
		$capability = apply_filters('mxp_dev_tools_main_menu_capability', self::MAIN_MENU_CAPABILITY);
		return is_string($capability) && $capability !== '' ? $capability : self::MAIN_MENU_CAPABILITY;
	}
}
