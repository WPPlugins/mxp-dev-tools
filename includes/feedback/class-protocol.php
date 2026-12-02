<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Stable browser/server field and route names for Feedback Reporter.
 */
final class MDTFeedbackProtocol {
	const REST_NAMESPACE = 'mxp-dev-tools/v1';
	const REPORT_ROUTE = '/feedback-report';
	const POW_CHALLENGE_ROUTE = '/feedback-pow-challenge';

	const TOKEN_VERSION = 'feedback-v1';
	const TOKEN_FIELD = 'feedback_pow_token';
	const COUNTER_FIELD = 'feedback_pow_counter';
	const NONCE_FIELD = 'nonce';
	const MESSAGE_FIELD = 'message';
	const PAGE_URL_FIELD = 'page_url';
	const PAGE_TITLE_FIELD = 'page_title';
	const VIEWPORT_WIDTH_FIELD = 'viewport_width';
	const VIEWPORT_HEIGHT_FIELD = 'viewport_height';
	const SCREEN_WIDTH_FIELD = 'screen_width';
	const SCREEN_HEIGHT_FIELD = 'screen_height';
	const DEVICE_PIXEL_RATIO_FIELD = 'device_pixel_ratio';
	const CLIENT_CONTEXT_FIELD = 'client_context_json';
	const SCREENSHOT_FIELD = 'screenshot';
	const VIDEO_FIELD = 'screen_recording';

	const PAYLOAD_SCALAR_FIELDS = array(
		self::MESSAGE_FIELD,
		self::PAGE_URL_FIELD,
		self::PAGE_TITLE_FIELD,
		self::VIEWPORT_WIDTH_FIELD,
		self::VIEWPORT_HEIGHT_FIELD,
		self::SCREEN_WIDTH_FIELD,
		self::SCREEN_HEIGHT_FIELD,
		self::DEVICE_PIXEL_RATIO_FIELD,
		self::CLIENT_CONTEXT_FIELD,
	);
}
