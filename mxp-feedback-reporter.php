<?php
/**
 * Plugin Name: Dev Tools: Feedback Reporter - Mxp.TW
 * Plugin URI: https://www.mxp.tw/plugins/mxp-dev-tools/
 * Description: Let users capture, annotate, and securely submit front-end and admin screen reports.
 * Requires at least: 5.5
 * Requires PHP: 7.4
 * Tested up to: 7.1
 * Version: 3.6.46
 * Stable tag: 3.6.46
 * Text Domain: mxp-dev-tools
 * Domain Path: /languages
 * Author: Chun
 * Author URI: https://www.mxp.tw/contact/
 * License: GPL v3
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}
require_once __DIR__ . '/includes/class-package.php';
register_mxp_dev_tools_textdomain(__FILE__);

require_once __DIR__ . '/includes/bootstrap/feedback.php';

$GLOBALS['mxp_feedback_reporter'] = $mxp_feedback_reporter = new MDTFeedbackReporter(__FILE__);
register_activation_hook(__FILE__, array($mxp_feedback_reporter, 'activated'));
register_deactivation_hook(__FILE__, array($mxp_feedback_reporter, 'deactivated'));
register_uninstall_hook(__FILE__, array('\\MxpDevTools\\MDTFeedbackReporter', 'uninstalled'));
