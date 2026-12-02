<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

trait MDTSiteManagerTransport {
	public function get_whois($domain) {
		$site_url = esc_url_raw((string) $domain, array('http', 'https'));
		if (!$this->is_valid_site_url($site_url)) {
			return false;
		}
		$args = array(
			'headers' => array(
				'Authorization' => 'Bearer MXP_DEV:' . self::get_current_time(),
			),
			'sslverify' => true,
			'timeout' => 5,
		);
		$url = add_query_arg('site_url', $site_url, 'https://api.undo.im/wp-json/mxp_knockers/v1/app/whois');
		$response = wp_remote_post($url, $args);
		if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
			return false;
		}
		$body = json_decode(wp_remote_retrieve_body($response), true);
		return json_last_error() === JSON_ERROR_NONE && is_array($body) ? $body : false;
	}

	public static function get_server_ipv6() {
		set_error_handler(function ($errno, $errstr, $errfile, $errline) {
			// error was suppressed with the @-operator
			if (0 === error_reporting()) {
				return false;
			}
			throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
		});
		$ipv6 = 'NONE';
		// 如果有 v4 那就來問問看 v6
		if (function_exists('socket_create') && function_exists('socket_connect') && function_exists('socket_getsockname') && function_exists('socket_close')) {
			$sock = socket_create(AF_INET6, SOCK_DGRAM, SOL_UDP);
			try {
				//cloudflare ipv6 dns
				socket_connect($sock, "2606:4700:4700::1111", 53);
				socket_getsockname($sock, $qname);
				socket_close($sock);
				$ipv6 = $qname;
			} catch (\Exception $ex) {
				$ipv6 = 'NONE';
			}
		}
		if (function_exists('fsockopen') && 'NONE' === $ipv6 && function_exists('stream_socket_get_name')) {
			try {
				$fp = fsockopen('tcp://[2606:4700:4700::1111]', 53, $errno, $errstr, 5);
				if (!$fp) {
					$ipv6 = "NONE";
				} else {
					$local_endpoint = stream_socket_get_name($fp, false); // 拿到本機請求的 socket 資源
					if (preg_match('/\[(.*?)\]/', $local_endpoint, $matches)) {
						$ipv6 = $matches[1];
					}
					fclose($fp);
				}
			} catch (\Exception $ex) {
				$ipv6 = 'NONE';
			}
		}
		restore_error_handler();
		return $ipv6;
	}

	public static function get_current_time_via_http() {
		$response = wp_remote_get('http://google.com',
			array(
				'timeout' => 3,
				'redirection' => 0,
				'httpversion' => '1.1',
			)
		);
		if (!is_wp_error($response)) {
			$header = wp_remote_retrieve_headers($response);
			if (isset($header['date'])) {
				return array('status' => 200, 'success' => true, 'msg' => '', 'data' => strtotime($header['date']));
			} else {
				return array('status' => 500, 'success' => false, 'msg' => 'Header not found.');
			}
		} else {
			$error_message = $response->get_error_message();
			return array('status' => 500, 'success' => false, 'msg' => $error_message);
		}
	}

	public static function get_current_time_via_ntp() {
		if (!function_exists('socket_create') || !function_exists('socket_strerror') || !function_exists('socket_last_error') || !function_exists('socket_sendto') || !function_exists('socket_recvfrom') || !function_exists('socket_close')) {
			return array('status' => 500, 'success' => false, 'msg' => 'socket method not found.');
		}
		$ntpServer = 'time.google.com';
		$ntpPort = 123;
		$ntpPacket = "\x1b" . str_repeat("\0", 47);
		$socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		if ($socket === false) {
			return array('status' => 500, 'success' => false, 'msg' => socket_strerror(socket_last_error()));
		}
		if (function_exists('socket_set_option')) {
			socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, array('sec' => 3, 'usec' => 0));
		}
		if (!socket_sendto($socket, $ntpPacket, strlen($ntpPacket), 0, $ntpServer, $ntpPort)) {
			$message = socket_strerror(socket_last_error($socket));
			socket_close($socket);
			return array('status' => 500, 'success' => false, 'msg' => $message);
		}
		$fromNtpServer = '';
		$bytes = socket_recvfrom($socket, $fromNtpServer, 1024, 0, $ntpServer, $ntpPort);
		socket_close($socket);
		if ($bytes === false || strlen($fromNtpServer) < 44) {
			return array('status' => 500, 'success' => false, 'msg' => 'Invalid NTP response.');
		}
		$timestamp = ord($fromNtpServer[40]) * pow(2, 24) +
		ord($fromNtpServer[41]) * pow(2, 16) +
		ord($fromNtpServer[42]) * pow(2, 8) +
		ord($fromNtpServer[43]) - 2208988800;
		return array('status' => 200, 'success' => true, 'msg' => '', 'data' => $timestamp);
	}

	public static function get_current_time() {
		$current = self::get_current_time_via_ntp();
		if ($current['success']) {
			return $current['data'];
		} else {
			$current = self::get_current_time_via_http();
			if ($current['success']) {
				return $current['data'];
			} else {
				return time();
			}
		}
	}

	// 產生 32 bytes 的隨機密碼
	public static function generate_random_password() {
		$length = 32;
		return bin2hex(random_bytes($length));
	}

	public static function crypto_version() {
		return function_exists('sodium_crypto_secretbox') && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES') ? 2 : 1;
	}

	private static function normalize_crypto_key($password) {
		$password = (string) $password;
		if (preg_match('/^[a-f0-9]{64}$/i', $password)) {
			$key = hex2bin($password);
			if ($key !== false && strlen($key) === 32) {
				return $key;
			}
		}
		return hash('sha256', $password, true);
	}

	// 加密
	public static function encryp($message, $password = MDT_SITE_PASSKEY) {
		$message = (string) $message;
		$key = self::normalize_crypto_key($password);
		if (function_exists('sodium_crypto_secretbox') && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) {
			$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			$encrypted = sodium_crypto_secretbox($message, $nonce, $key);
			return 'v2:' . base64_encode($nonce . $encrypted);
		}
		return self::encryp_for_crypto_version($message, $password, 1);
	}

	private static function encryp_for_crypto_version($message, $password = MDT_SITE_PASSKEY, $crypto_version = 2) {
		$message = (string) $message;
		$key = self::normalize_crypto_key($password);
		if (intval($crypto_version) >= 2 && function_exists('sodium_crypto_secretbox') && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) {
			$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			$encrypted = sodium_crypto_secretbox($message, $nonce, $key);
			return 'v2:' . base64_encode($nonce . $encrypted);
		}
		if (!function_exists('openssl_encrypt')) {
			return false;
		}
		$iv_length = openssl_cipher_iv_length('aes-256-cbc');
		if ($iv_length === false) {
			return false;
		}
		$iv = random_bytes($iv_length);
		$encrypted = openssl_encrypt($message, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
		if ($encrypted === false) {
			return false;
		}
		$mac = hash_hmac('sha256', $iv . $encrypted, $key, true);
		return 'v1:' . base64_encode($iv . $mac . $encrypted);
	}

	private static function encryp_legacy($message, $password = MDT_SITE_PASSKEY) {
		$ivLength = openssl_cipher_iv_length('aes-256-cbc');
		if ($ivLength === false) {
			return false;
		}
		$iv = random_bytes($ivLength);
		$encrypted = openssl_encrypt((string) $message, 'aes-256-cbc', (string) $password, OPENSSL_RAW_DATA, $iv);
		if ($encrypted === false) {
			return false;
		}
		return base64_encode($encrypted . '::' . base64_encode($iv));
	}

	// 解密
	public static function decryp($message, $password = MDT_SITE_PASSKEY) {
		$message = (string) $message;
		$key = self::normalize_crypto_key($password);
		if (strpos($message, 'v2:') === 0) {
			if (!function_exists('sodium_crypto_secretbox_open') || !defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) {
				return false;
			}
			$decoded = base64_decode(substr($message, 3), true);
			if ($decoded === false || strlen($decoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
				return false;
			}
			$nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			$ciphertext = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			return sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
		}
		if (strpos($message, 'v1:') === 0) {
			if (!function_exists('openssl_decrypt')) {
				return false;
			}
			$decoded = base64_decode(substr($message, 3), true);
			$iv_length = openssl_cipher_iv_length('aes-256-cbc');
			if ($decoded === false || $iv_length === false || strlen($decoded) <= $iv_length + 32) {
				return false;
			}
			$iv = substr($decoded, 0, $iv_length);
			$mac = substr($decoded, $iv_length, 32);
			$ciphertext = substr($decoded, $iv_length + 32);
			$expected_mac = hash_hmac('sha256', $iv . $ciphertext, $key, true);
			if (!hash_equals($expected_mac, $mac)) {
				return false;
			}
			return openssl_decrypt($ciphertext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
		}
		return self::decryp_legacy($message, $password);
	}

	private static function decryp_legacy($message, $password = MDT_SITE_PASSKEY) {
		$decodedData = base64_decode((string) $message, true);
		if ($decodedData === false || strpos($decodedData, '::') === false) {
			return false;
		}
		list($ciphertext, $ivBase64) = explode('::', $decodedData, 2);
		$iv = base64_decode($ivBase64, true);
		if ($iv === false) {
			return false;
		}
		return openssl_decrypt($ciphertext, 'aes-256-cbc', (string) $password, OPENSSL_RAW_DATA, $iv);
	}

}
