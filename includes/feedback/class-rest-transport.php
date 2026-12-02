<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

/**
 * WordPress REST transport mechanics for Feedback Reporter.
 */
final class MDTFeedbackRestTransport {
	public static function register_routes($owner, $permission_callback) {
		register_rest_route(MDTFeedbackProtocol::REST_NAMESPACE, MDTFeedbackProtocol::REPORT_ROUTE, array(
			'methods' => 'POST',
			'callback' => array($owner, 'handle_feedback_report'),
			'permission_callback' => $permission_callback,
		));
		register_rest_route(MDTFeedbackProtocol::REST_NAMESPACE, MDTFeedbackProtocol::POW_CHALLENGE_ROUTE, array(
			'methods' => 'POST',
			'callback' => array($owner, 'handle_pow_challenge'),
			'permission_callback' => $permission_callback,
		));
	}

	public static function no_cache_response($data) {
		$response = rest_ensure_response($data);
		$response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
		$response->header('Pragma', 'no-cache');
		$response->header('Vary', 'Cookie');
		return $response;
	}
}
