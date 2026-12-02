<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

require_once __DIR__ . '/feedback/class-protocol.php';

/**
 * Stateless, actor-bound proof-of-work for Feedback Reporter submissions.
 */
final class MDTFeedbackReporterPow {
	const TOKEN_VERSION = MDTFeedbackProtocol::TOKEN_VERSION;
	const TOKEN_FIELD = MDTFeedbackProtocol::TOKEN_FIELD;
	const COUNTER_FIELD = MDTFeedbackProtocol::COUNTER_FIELD;

	private const AUTHENTICATED_SCOPE = 'authenticated';
	private const ANONYMOUS_SCOPE = 'anonymous';
	private const SCALAR_FIELDS = MDTFeedbackProtocol::PAYLOAD_SCALAR_FIELDS;

	public function issue_challenge($is_anonymous, $actor) {
		$scope = $this->scope($is_anonymous);
		$issued_at = time();
		$expires_at = $issued_at + $this->maximum_seconds();
		$difficulty = $this->difficulty($is_anonymous);
		$actor_fingerprint = $this->actor_fingerprint($scope, $actor);
		$nonce = wp_generate_password(32, false, false);
		$payload = implode('|', array(
			self::TOKEN_VERSION,
			$scope,
			$actor_fingerprint,
			$issued_at,
			$expires_at,
			$difficulty,
			$nonce,
		));
		$signature = wp_hash($payload, 'nonce');

		return array(
			'token' => $payload . '|' . $signature,
			'scope' => $scope,
			'server_time' => $issued_at,
			'issued_at' => $issued_at,
			'min_submit_at' => $issued_at + $this->minimum_seconds(),
			'expires_at' => $expires_at,
			'pow_required' => true,
			'pow_difficulty' => $difficulty,
		);
	}

	public function validate_submission($request, $is_anonymous, $actor) {
		$token = $request->get_param(self::TOKEN_FIELD);
		if (!is_string($token) || $token === '') {
			return $this->error('feedback_pow_missing', __('Feedback security verification is missing. Please try again.', 'mxp-dev-tools'));
		}
		if (strlen($token) > 1024) {
			return $this->error('feedback_pow_token_format', __('Feedback security verification has an invalid format. Please try again.', 'mxp-dev-tools'));
		}

		$parts = explode('|', $token);
		if (count($parts) !== 8) {
			return $this->error('feedback_pow_token_format', __('Feedback security verification has an invalid format. Please try again.', 'mxp-dev-tools'));
		}

		list($version, $scope, $actor_fingerprint, $issued_at_raw, $expires_at_raw, $difficulty_raw, $nonce, $signature) = $parts;
		$expected_scope = $this->scope($is_anonymous);
		$expected_actor = $this->actor_fingerprint($expected_scope, $actor);
		if ($version !== self::TOKEN_VERSION
			|| $scope !== $expected_scope
			|| !hash_equals($expected_actor, $actor_fingerprint)) {
			return $this->error('feedback_pow_token_scope', __('Feedback security verification does not match this submission. Please try again.', 'mxp-dev-tools'));
		}
		if (preg_match('/\A[a-f0-9]{64}\z/', $actor_fingerprint) !== 1
			|| preg_match('/\A[0-9]{1,12}\z/', $issued_at_raw) !== 1
			|| preg_match('/\A[0-9]{1,12}\z/', $expires_at_raw) !== 1
			|| preg_match('/\A[0-9]{1,2}\z/', $difficulty_raw) !== 1
			|| preg_match('/\A[A-Za-z0-9]{32}\z/', $nonce) !== 1) {
			return $this->error('feedback_pow_token_format', __('Feedback security verification has an invalid format. Please try again.', 'mxp-dev-tools'));
		}

		$signed_payload = implode('|', array_slice($parts, 0, 7));
		$expected_signature = wp_hash($signed_payload, 'nonce');
		if (!hash_equals($expected_signature, $signature)) {
			return $this->error('feedback_pow_token_signature', __('The feedback security verification signature is invalid. Please try again.', 'mxp-dev-tools'));
		}

		$issued_at = (int) $issued_at_raw;
		$expires_at = (int) $expires_at_raw;
		$difficulty = (int) $difficulty_raw;
		$now = time();
		if ($issued_at > $now
			|| $now - $issued_at < $this->minimum_seconds()
			|| $expires_at < $now
			|| $expires_at <= $issued_at
			|| $expires_at - $issued_at > $this->maximum_seconds()
			|| $difficulty < 8
			|| $difficulty > 24) {
			return $this->error('feedback_pow_token_age', __('Feedback security verification has expired. Please try again.', 'mxp-dev-tools'));
		}

		$counter_raw = $request->get_param(self::COUNTER_FIELD);
		if (!is_string($counter_raw)
			|| preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $counter_raw) !== 1
			|| (float) $counter_raw > 2147483647) {
			return $this->error('feedback_pow_counter', __('The feedback security verification result has an invalid format. Please try again.', 'mxp-dev-tools'));
		}

		$payload_hash = $this->submission_payload_hash($request);
		if (is_wp_error($payload_hash)) {
			return $payload_hash;
		}
		$proof_hash = hash('sha256', $token . hex2bin($payload_hash) . pack('N', (int) $counter_raw), true);
		if (!$this->has_leading_zero_bits($proof_hash, $difficulty)) {
			return $this->error('feedback_pow_invalid', __('The feedback does not match the security verification. Please try again.', 'mxp-dev-tools'));
		}
		return true;
	}

	private function submission_payload_hash($request) {
		$entries = array();
		foreach (self::SCALAR_FIELDS as $name) {
			$value = $request->get_param($name);
			if (null === $value) {
				$value = '';
			}
			if (!is_string($value) && !is_int($value) && !is_float($value)) {
				return $this->error('feedback_pow_payload', __('The feedback format cannot be security-verified.', 'mxp-dev-tools'));
			}
			$entries[] = array($name, $this->normalize_scalar((string) $value));
		}

		$files = $request->get_file_params();
		$screenshot = isset($files[MDTFeedbackProtocol::SCREENSHOT_FIELD]) && is_array($files[MDTFeedbackProtocol::SCREENSHOT_FIELD])
			? $files[MDTFeedbackProtocol::SCREENSHOT_FIELD] : null;
		$screenshot_data = $this->file_binding($screenshot, true, MDTFeedbackProtocol::SCREENSHOT_FIELD);
		if (is_wp_error($screenshot_data)) {
			return $screenshot_data;
		}
		$entries[] = array('screenshot_sha256', $screenshot_data['sha256']);
		$entries[] = array('screenshot_size', (string) $screenshot_data['size']);

		$video = isset($files[MDTFeedbackProtocol::VIDEO_FIELD]) && is_array($files[MDTFeedbackProtocol::VIDEO_FIELD])
			? $files[MDTFeedbackProtocol::VIDEO_FIELD] : null;
		$video_data = $this->file_binding($video, false, 'video');
		if (is_wp_error($video_data)) {
			return $video_data;
		}
		$entries[] = array('video_sha256', $video_data['sha256']);
		$entries[] = array('video_size', (string) $video_data['size']);

		usort($entries, array($this, 'compare_entries'));
		$hash = hash_init('sha256');
		foreach ($entries as $entry) {
			$name = $entry[0];
			$value = $entry[1];
			hash_update($hash, strlen($name) . ':' . $name . ':' . strlen($value) . ':');
			hash_update($hash, $value);
		}
		return hash_final($hash);
	}

	private function file_binding($file, $required, $label) {
		if (!is_array($file)) {
			if ($required) {
				return $this->error('feedback_pow_payload', __('Feedback security verification requires a screenshot file.', 'mxp-dev-tools'));
			}
			return array('sha256' => '', 'size' => 0);
		}
		$error = isset($file['error']) ? (int) $file['error'] : UPLOAD_ERR_OK;
		if (!$required && $error === UPLOAD_ERR_NO_FILE) {
			return array('sha256' => '', 'size' => 0);
		}
		$path = isset($file['tmp_name']) && is_string($file['tmp_name']) ? $file['tmp_name'] : '';
		if ($error !== UPLOAD_ERR_OK || $path === '' || !is_file($path) || !is_readable($path)) {
			return $this->error('feedback_pow_payload', __('Feedback security verification could not read the ', 'mxp-dev-tools') . ($label === 'video' ? __('recording', 'mxp-dev-tools') : __('screenshot', 'mxp-dev-tools')) . __(' file.', 'mxp-dev-tools'));
		}
		$size = filesize($path);
		$digest = hash_file('sha256', $path);
		if ($size === false || $size <= 0 || !is_string($digest) || preg_match('/\A[a-f0-9]{64}\z/', $digest) !== 1) {
			return $this->error('feedback_pow_payload', __('Feedback security verification could not hash the ', 'mxp-dev-tools') . ($label === 'video' ? __('recording', 'mxp-dev-tools') : __('screenshot', 'mxp-dev-tools')) . __(' file.', 'mxp-dev-tools'));
		}
		return array('sha256' => $digest, 'size' => (int) $size);
	}

	private function compare_entries($left, $right) {
		return strcmp($left[0], $right[0]);
	}

	private function normalize_scalar($value) {
		return str_replace(array("\r\n", "\r"), "\n", $value);
	}

	private function scope($is_anonymous) {
		return $is_anonymous ? self::ANONYMOUS_SCOPE : self::AUTHENTICATED_SCOPE;
	}

	private function actor_fingerprint($scope, $actor) {
		return hash_hmac('sha256', $scope . '|' . (string) $actor, wp_salt('nonce'));
	}

	private function difficulty($is_anonymous) {
		$constant = $is_anonymous
			? MDT_FEEDBACK_REPORTER_ANON_POW_DIFFICULTY
			: MDT_FEEDBACK_REPORTER_POW_DIFFICULTY;
		$difficulty = min(24, max(8, (int) $constant));
		return min(24, max(8, (int) apply_filters('mxp_feedback_reporter_pow_difficulty', $difficulty, (bool) $is_anonymous)));
	}

	private function minimum_seconds() {
		return min(30, max(0, (int) MDT_FEEDBACK_REPORTER_POW_MIN_SECONDS));
	}

	private function maximum_seconds() {
		$configured = min(1800, max(30, (int) MDT_FEEDBACK_REPORTER_POW_MAX_SECONDS));
		return max($this->minimum_seconds() + 1, $configured);
	}

	private function has_leading_zero_bits($hash, $difficulty) {
		$full_bytes = intdiv($difficulty, 8);
		for ($index = 0; $index < $full_bytes; $index++) {
			if (ord($hash[$index]) !== 0) {
				return false;
			}
		}
		$remaining_bits = $difficulty % 8;
		if ($remaining_bits === 0) {
			return true;
		}
		$mask = (0xff << (8 - $remaining_bits)) & 0xff;
		return (ord($hash[$full_bytes]) & $mask) === 0;
	}

	private function error($code, $message) {
		return new \WP_Error($code, $message, array('status' => 403));
	}
}
