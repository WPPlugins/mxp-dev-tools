<?php
/**
 * Shared policy seam for package-owned remote HTTP requests.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTRemoteRequestPolicy {
	public static function apply($args, $context) {
		return apply_filters('mxp_dev_tools_remote_request_args', $args, $context);
	}
}
