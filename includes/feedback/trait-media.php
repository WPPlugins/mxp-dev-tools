<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTFeedbackMedia {
	private function get_screenshot_file($request) {
		$files = $request->get_file_params();
		if (isset($files[MDTFeedbackProtocol::SCREENSHOT_FIELD]) && is_array($files[MDTFeedbackProtocol::SCREENSHOT_FIELD])) {
			return $files[MDTFeedbackProtocol::SCREENSHOT_FIELD];
		}
		return new \WP_Error('missing_screenshot', __('Screenshot file not found.', 'mxp-dev-tools'));
	}

	private function get_video_file($request) {
		$files = $request->get_file_params();
		if (!isset($files[MDTFeedbackProtocol::VIDEO_FIELD]) || !is_array($files[MDTFeedbackProtocol::VIDEO_FIELD])) {
			return null;
		}
		$file = $files[MDTFeedbackProtocol::VIDEO_FIELD];
		$error = isset($file['error']) ? (int) $file['error'] : UPLOAD_ERR_OK;
		if ($error === UPLOAD_ERR_NO_FILE) {
			return null;
		}
		if ($error !== UPLOAD_ERR_OK) {
			return new \WP_Error('bad_video_upload', __('Recording upload failed.', 'mxp-dev-tools'));
		}
		return $file;
	}

	private function resolve_feedback_mime($detected_mime, $file, $kind, $allowed) {
		$mime = is_string($detected_mime) ? $detected_mime : '';
		$allow_client_fallback = apply_filters('mxp_feedback_reporter_allow_client_mime_fallback', true, $file, $kind);
		if ($allow_client_fallback && !isset($allowed[$mime]) && isset($file['type']) && isset($allowed[$file['type']])) {
			return $file['type'];
		}
		return $mime;
	}

	private function validate_video_file($file, $max_bytes = null, $max_seconds = null) {
		if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
			if (!isset($file['tmp_name']) || !file_exists($file['tmp_name'])) {
				return new \WP_Error('bad_video_upload', __('Recording upload failed.', 'mxp-dev-tools'));
			}
		}
		$size = isset($file['size']) ? (int) $file['size'] : filesize($file['tmp_name']);
		if ($size <= 0) {
			return new \WP_Error('bad_video_upload', __('Recording upload failed.', 'mxp-dev-tools'));
		}
		if ($size > max(1, (int) ($max_bytes === null ? MDT_FEEDBACK_REPORTER_MAX_VIDEO_BYTES : $max_bytes))) {
			return new \WP_Error('video_too_large', __('The recording file is too large.', 'mxp-dev-tools'));
		}
		$allowed = array(
			'video/webm' => 'webm',
			'video/mp4' => 'mp4',
			'video/quicktime' => 'mov',
		);
		$mime = '';
		if (class_exists('\\finfo')) {
			$finfo = new \finfo(FILEINFO_MIME_TYPE);
			$detected = $finfo->file($file['tmp_name']);
			if (is_string($detected)) {
				$mime = $detected;
			}
		}
		$mime = $this->resolve_feedback_mime($mime, $file, 'video', $allowed);
		if (!isset($allowed[$mime])) {
			return new \WP_Error('bad_video_type', __('Unsupported recording format.', 'mxp-dev-tools'));
		}
		if ($max_seconds !== null) {
			$duration = $this->video_duration_seconds($file['tmp_name'], $mime);
			if ($duration === null) {
				return new \WP_Error('video_duration_unknown', __('The server could not determine the recording duration.', 'mxp-dev-tools'));
			}
			if ($duration > (max(1, (int) $max_seconds) + 1)) {
				return new \WP_Error('video_too_long', __('The recording is too long.', 'mxp-dev-tools'));
			}
		}
		return array(
			'mime' => $mime,
			'extension' => $allowed[$mime],
			'size' => $size,
		);
	}

	private function prepare_video_file($file, $max_bytes = null, $max_seconds = null) {
		$validation = $this->validate_video_file($file, $max_bytes, $max_seconds);
		if (is_wp_error($validation)) {
			return $validation;
		}
		return array(
			'path' => $file['tmp_name'],
			'extension' => $validation['extension'],
			'mime' => $validation['mime'],
			'size' => $validation['size'],
			'temporary' => false,
		);
	}

	private function video_duration_seconds($path, $mime = '') {
		$mime = strtolower(trim((string) $mime));
		if ($mime === 'video/webm' || strtolower(pathinfo((string) $path, PATHINFO_EXTENSION)) === 'webm') {
			return $this->webm_duration_seconds($path);
		}
		if (!function_exists('wp_read_video_metadata') && defined('ABSPATH')) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		if (function_exists('wp_read_video_metadata')) {
			$metadata = @wp_read_video_metadata($path);
			if (is_array($metadata)) {
				if (isset($metadata['length']) && is_numeric($metadata['length']) && (float) $metadata['length'] > 0) {
					return (float) $metadata['length'];
				}
				if (isset($metadata['length_formatted']) && preg_match('/^(?:(\d+):)?(\d+):(\d+)$/', (string) $metadata['length_formatted'], $match)) {
					$hours = isset($match[1]) && $match[1] !== '' ? (int) $match[1] : 0;
					$seconds = (float) (($hours * 3600) + ((int) $match[2] * 60) + (int) $match[3]);
					return $seconds > 0 ? $seconds : null;
				}
			}
		}
		return $this->ffprobe_duration_seconds($path);
	}

	private function ffprobe_duration_seconds($path) {
		if (!function_exists('shell_exec')) {
			return null;
		}
		$command = 'ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 ' . escapeshellarg($path) . ' 2>/dev/null';
		$output = @shell_exec($command);
		if (!is_string($output)) {
			return null;
		}
		$duration = trim($output);
		if ($duration === '' || !is_numeric($duration)) {
			return null;
		}
		$seconds = (float) $duration;
		return $seconds > 0 ? $seconds : null;
	}

	private function webm_duration_seconds($path) {
		$data = @file_get_contents($path);
		if (!is_string($data) || $data === '') {
			return null;
		}
		$length = strlen($data);
		$segment = null;
		$offset = 0;
		while ($offset < $length) {
			$element = $this->read_ebml_element($data, $offset, $length);
			if (!$element) {
				break;
			}
			if ($element['id'] === 0x18538067) {
				$segment = $element;
				break;
			}
			$offset = $element['end'];
		}
		if (!$segment) {
			return null;
		}
		$scale = 1000000;
		$metadata_duration = null;
		$max_timecode = null;
		$offset = $segment['start'];
		while ($offset < $segment['end']) {
			$element = $this->read_ebml_element($data, $offset, $segment['end']);
			if (!$element) {
				break;
			}
			if ($element['id'] === 0x1549A966) {
				$info_offset = $element['start'];
				while ($info_offset < $element['end']) {
					$info = $this->read_ebml_element($data, $info_offset, $element['end']);
					if (!$info) {
						break;
					}
					if ($info['id'] === 0x2AD7B1 && $info['length'] > 0 && $info['length'] <= 8) {
						$scale_value = $this->read_unsigned_integer($data, $info['start'], $info['length']);
						if ($scale_value > 0) {
							$scale = $scale_value;
						}
					} elseif ($info['id'] === 0x4489 && in_array($info['length'], array(4, 8), true)) {
						$duration_value = $this->read_float($data, $info['start'], $info['length']);
						if ($duration_value !== null && $duration_value > 0) {
							$metadata_duration = (float) (($duration_value * $scale) / 1000000000);
						}
					}
					$info_offset = $info['end'];
				}
			} elseif ($element['id'] === 0x1F43B675) {
				$cluster_max = $this->webm_cluster_max_timecode($data, $element['start'], $element['end']);
				if ($cluster_max === false) {
					return null;
				}
				if ($cluster_max !== null) {
					$max_timecode = max($max_timecode === null ? 0 : $max_timecode, $cluster_max);
				}
			}
			$offset = $element['end'];
		}
		if ($max_timecode === null) {
			return null;
		}
		$seconds = ($max_timecode * $scale) / 1000000000;
		if ($seconds < 0) {
			return null;
		}
		return $metadata_duration !== null ? max((float) $seconds, $metadata_duration) : (float) $seconds;
	}

	private function webm_cluster_max_timecode($data, $start, $end) {
		$cluster_timecode = null;
		$max_timecode = null;
		$offset = $start;
		while ($offset < $end) {
			$element = $this->read_ebml_element($data, $offset, $end);
			if (!$element) {
				break;
			}
			if ($element['id'] === 0xE7 && $element['length'] > 0 && $element['length'] <= 8) {
				$cluster_timecode = $this->read_unsigned_integer($data, $element['start'], $element['length']);
			} elseif (($element['id'] === 0xA3 || $element['id'] === 0xA1) && $element['length'] >= 4) {
				if ($cluster_timecode === null) {
					return false;
				}
				$relative = $this->webm_block_relative_timecode($data, $element['start'], $element['length']);
				if ($relative !== null) {
					$max_timecode = max($max_timecode === null ? 0 : $max_timecode, $cluster_timecode + $relative);
				}
			} elseif ($element['id'] === 0xA0 && $element['length'] > 0) {
				$group_offset = $element['start'];
				while ($group_offset < $element['end']) {
					$child = $this->read_ebml_element($data, $group_offset, $element['end']);
					if (!$child) {
						break;
					}
					if ($child['id'] === 0xA1 && $child['length'] >= 4) {
						if ($cluster_timecode === null) {
							return false;
						}
						$relative = $this->webm_block_relative_timecode($data, $child['start'], $child['length']);
						if ($relative !== null) {
							$max_timecode = max($max_timecode === null ? 0 : $max_timecode, $cluster_timecode + $relative);
						}
					}
					$group_offset = $child['end'];
				}
			}
			$offset = $element['end'];
		}
		return $max_timecode;
	}

	private function webm_block_relative_timecode($data, $offset, $length) {
		$track = $this->read_ebml_vint($data, $offset, true);
		if (!$track) {
			return null;
		}
		$timecode_start = $offset + $track['length'];
		if ($timecode_start + 2 > $offset + $length) {
			return null;
		}
		$relative = unpack('n', substr($data, $timecode_start, 2));
		$relative = isset($relative[1]) ? (int) $relative[1] : 0;
		if ($relative >= 0x8000) {
			$relative -= 0x10000;
		}
		return $relative;
	}

	private function read_ebml_element($data, $offset, $limit) {
		$limit = min((int) $limit, strlen($data));
		$id = $this->read_ebml_vint($data, $offset, false);
		if (!$id) {
			return null;
		}
		$size_offset = $offset + $id['length'];
		$size = $this->read_ebml_vint($data, $size_offset, true);
		if (!$size) {
			return null;
		}
		$start = $size_offset + $size['length'];
		if ($start > $limit) {
			return null;
		}
		$length = (int) $size['value'];
		$end = $start + $length;
		if ($length < 0 || $end < $start || $end > $limit) {
			$end = $limit;
			$length = max(0, $end - $start);
		}
		return array(
			'id' => $id['value'],
			'start' => $start,
			'length' => $length,
			'end' => $end,
		);
	}

	private function read_ebml_vint($data, $offset, $strip_marker) {
		if ($offset >= strlen($data)) {
			return null;
		}
		$first = ord($data[$offset]);
		$mask = 0x80;
		$length = 1;
		while ($length <= 8 && ($first & $mask) === 0) {
			$mask >>= 1;
			$length++;
		}
		if ($length > 8 || $offset + $length > strlen($data)) {
			return null;
		}
		$value = $strip_marker ? ($first & ($mask - 1)) : $first;
		for ($i = 1; $i < $length; $i++) {
			$value = ($value << 8) | ord($data[$offset + $i]);
		}
		return array('value' => $value, 'length' => $length);
	}

	private function read_unsigned_integer($data, $offset, $length) {
		$value = 0;
		for ($i = 0; $i < $length && ($offset + $i) < strlen($data); $i++) {
			$value = ($value << 8) | ord($data[$offset + $i]);
		}
		return $value;
	}

	private function read_float($data, $offset, $length) {
		if ($offset + $length > strlen($data)) {
			return null;
		}
		if ($length === 4) {
			$value = unpack('G', substr($data, $offset, 4));
			return isset($value[1]) ? (float) $value[1] : null;
		}
		if ($length === 8) {
			$value = unpack('E', substr($data, $offset, 8));
			return isset($value[1]) ? (float) $value[1] : null;
		}
		return null;
	}

	private function validate_screenshot_file($file) {
		if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
			if (!isset($file['tmp_name']) || !file_exists($file['tmp_name'])) {
				return new \WP_Error('bad_screenshot_upload', __('Screenshot upload failed.', 'mxp-dev-tools'));
			}
		}
		$size = isset($file['size']) ? (int) $file['size'] : filesize($file['tmp_name']);
		if ($size <= 0) {
			return new \WP_Error('bad_screenshot_upload', __('Screenshot upload failed.', 'mxp-dev-tools'));
		}
		$info = function_exists('getimagesize') ? @getimagesize($file['tmp_name']) : false;
		$mime = $info && isset($info['mime']) ? $info['mime'] : '';
		$allowed = array(
			'image/png' => 'png',
			'image/jpeg' => 'jpg',
			'image/webp' => 'webp',
		);
		$mime = $this->resolve_feedback_mime($mime, $file, 'screenshot', $allowed);
		if (!isset($allowed[$mime])) {
			return new \WP_Error('bad_screenshot_type', __('Unsupported screenshot format.', 'mxp-dev-tools'));
		}
		return array(
			'mime' => $mime,
			'extension' => $allowed[$mime],
			'size' => $size,
			'width' => isset($info[0]) ? (int) $info[0] : 0,
			'height' => isset($info[1]) ? (int) $info[1] : 0,
		);
	}

	private function prepare_screenshot_file($file, $max_bytes = null) {
		$validation = $this->validate_screenshot_file($file);
		if (is_wp_error($validation)) {
			return $validation;
		}
		$max_bytes = max(1, (int) ($max_bytes === null ? MDT_FEEDBACK_REPORTER_MAX_IMAGE_BYTES : $max_bytes));
		$max_width = max(1, (int) MDT_FEEDBACK_REPORTER_MAX_CANVAS_WIDTH);
		$max_height = max(1, (int) MDT_FEEDBACK_REPORTER_MAX_CANVAS_HEIGHT);
		$needs_compression = $validation['size'] > $max_bytes || $validation['width'] > $max_width || $validation['height'] > $max_height;
		if (!$needs_compression) {
			return array(
				'path' => $file['tmp_name'],
				'extension' => $validation['extension'],
				'mime' => $validation['mime'],
				'size' => $validation['size'],
				'temporary' => false,
			);
		}
		return $this->compress_screenshot_file($file['tmp_name'], $validation, $max_bytes, $max_width, $max_height);
	}

	private function compress_screenshot_file($source, $validation, $max_bytes, $max_width, $max_height) {
		if (!function_exists('wp_get_image_editor') && defined('ABSPATH')) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if (!function_exists('wp_get_image_editor')) {
			return new \WP_Error('screenshot_compression_unavailable', __('The server cannot compress the screenshot.', 'mxp-dev-tools'));
		}
		$width = max(1, (int) $validation['width']);
		$height = max(1, (int) $validation['height']);
		$fit_ratio = min(1, $max_width / $width, $max_height / $height);
		$scales = array(1, 0.85, 0.72, 0.6, 0.5, 0.42);
		$qualities = array(82, 72, 62, 52, 44);
		foreach ($scales as $scale) {
			$editor = wp_get_image_editor($source);
			if (is_wp_error($editor)) {
				return new \WP_Error('screenshot_compression_failed', __('The server cannot read the screenshot for compression.', 'mxp-dev-tools'));
			}
			$ratio = min(1, $fit_ratio * $scale);
			if ($ratio < 1) {
				$resize = $editor->resize(max(1, (int) floor($width * $ratio)), max(1, (int) floor($height * $ratio)), false);
				if (is_wp_error($resize)) {
					continue;
				}
			}
			foreach ($qualities as $quality) {
				$editor->set_quality($quality);
				$tmp = wp_tempnam('mxp-feedback-screenshot.jpg');
				if (!$tmp) {
					return new \WP_Error('screenshot_compression_failed', __('Could not create a temporary screenshot file.', 'mxp-dev-tools'));
				}
				$saved = $editor->save($tmp, 'image/jpeg');
				if (is_wp_error($saved) || empty($saved['path']) || !file_exists($saved['path'])) {
					@unlink($tmp);
					continue;
				}
				$output = $saved['path'];
				$size = filesize($output);
				if ($size > 0 && $size <= $max_bytes) {
					if ($output !== $tmp) {
						@unlink($tmp);
					}
					return array(
						'path' => $output,
						'extension' => 'jpg',
						'mime' => 'image/jpeg',
						'size' => $size,
						'temporary' => true,
					);
				}
				@unlink($output);
				if ($output !== $tmp) {
					@unlink($tmp);
				}
			}
		}
		return new \WP_Error('screenshot_too_large', __('The screenshot is still too large after server compression.', 'mxp-dev-tools'));
	}

	private function store_screenshot($source_path, $trace_id, $extension) {
		$dir = $this->current_log_report_dir();
		if (is_wp_error($dir)) {
			return $dir;
		}
		$storage_id = $dir['storage_id'];
		$screenshot_filename = sanitize_file_name($storage_id . '-screenshot.' . $extension);
		$log_filename = sanitize_file_name($storage_id . '-log.json');
		$absolute = trailingslashit($dir['absolute']) . $screenshot_filename;
		$relative = trailingslashit($dir['relative']) . $screenshot_filename;
		$log_absolute = trailingslashit($dir['absolute']) . $log_filename;
		$log_relative = trailingslashit($dir['relative']) . $log_filename;
		if (!@copy($source_path, $absolute)) {
			return new \WP_Error('store_failed', __('Could not save the screenshot.', 'mxp-dev-tools'));
		}
		@chmod($absolute, 0640);
		return array(
			'absolute' => $absolute,
			'relative' => $relative,
			'log_absolute' => $log_absolute,
			'log_relative' => $log_relative,
			'storage_id' => $storage_id,
		);
	}

	private function store_report_attachment($source_path, $paths, $kind, $extension) {
		$kind = sanitize_key((string) $kind);
		$extension = strtolower(sanitize_key((string) $extension));
		if ($kind === '' || $extension === '' || empty($paths['log_absolute']) || empty($paths['storage_id'])) {
			return new \WP_Error('store_failed', __('Could not save the attachment.', 'mxp-dev-tools'));
		}
		$dir_absolute = dirname($paths['log_absolute']);
		$dir_relative = dirname(isset($paths['log_relative']) ? $paths['log_relative'] : '');
		$filename = sanitize_file_name($paths['storage_id'] . '-' . $kind . '.' . $extension);
		$absolute = trailingslashit($dir_absolute) . $filename;
		$relative = trailingslashit($dir_relative) . $filename;
		if (!@copy($source_path, $absolute)) {
			return new \WP_Error('store_failed', __('Could not save the attachment.', 'mxp-dev-tools'));
		}
		@chmod($absolute, 0640);
		return array(
			'absolute' => $absolute,
			'relative' => $relative,
		);
	}


}
