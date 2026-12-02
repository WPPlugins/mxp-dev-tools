<?php
/**
 * Main plugin filesystem, database, and configuration diagnostics pages.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('WPINC')) {
	die;
}

trait MxpDevToolsDiagnostics {
	public function recentlymodfiles_page_cb() {
		$this->page_wraper(__('Find Recently Modified Files', 'mxp-dev-tools'), function () {
			wp_enqueue_script('jquery-ui-datepicker-google');
			wp_enqueue_script('jquery-ui-datepicker-google-i18n');
			wp_enqueue_style('jquery-ui-datepicker-style');

			wp_localize_script($this->plugin_slug . '-dashboard', 'Mxp_AJAX_dashboard', array(
				'ajaxurl' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('mxp-ajax-nonce-for-recently_mod_files'),
			));
			wp_enqueue_script($this->plugin_slug . '-dashboard');

			$day_from = date('Y/m/d', strtotime("-1 days"));
			$day_to = date('Y/m/d', time());
			if (isset($_GET['day_from']) && $_GET['day_from'] != '') {
				$day_from = sanitize_text_field($_GET['day_from']);
			}
			if (isset($_GET['day_to']) && $_GET['day_to'] != '') {
				$day_to = sanitize_text_field($_GET['day_to']);
			}
			echo '<input id="search_day_from" type="text" value="' . esc_attr($day_from) . __('" placeholder="Start date"/><input id="search_day_to" type="text" value="', 'mxp-dev-tools') . esc_attr($day_to) . __('" placeholder="End date"/><button type="button" class="button button-primary" id="go_search_day">Submit</button></br>', 'mxp-dev-tools');
			$raw_data = $this->get_recently_mod_files($day_from, $day_to);
			foreach ($raw_data as $type => $rows) {
				if (count($rows) > 0) {
					if ($type === 'scan_errors') {
						echo __('<div class="notice notice-warning inline"><p><strong>Scan incomplete:</strong> ', 'mxp-dev-tools') . esc_html(number_format_i18n(count($rows))) . __(' unreadable paths were found. The tool skipped them and continued scanning other locations. Check the directory and file permissions for the PHP-FPM or site process account.</p></div>', 'mxp-dev-tools');
						usort($rows, function ($item1, $item2) {
							return strcmp($item1['full_path'], $item2['full_path']);
						});
						$error_rows = array();
						foreach ($rows as $row) {
							$error_rows[] = array(
								__('Unreadable Path', 'mxp-dev-tools') => '<code>' . esc_html($row['full_path']) . '</code>',
								__('Reason', 'mxp-dev-tools') => esc_html($row['reason']),
								__('Scan Status', 'mxp-dev-tools') => __('This path was skipped; scanning continued in other readable locations.', 'mxp-dev-tools'),
							);
						}
						echo $this->build_table($error_rows);
						continue;
					}
					$mod_rows = array();
					$type_name = '';
					switch ($type) {
					case 'dot_files':
						$type_name = __('Operating System Hidden Files', 'mxp-dev-tools');
						break;
					case 'core_files':
						$type_name = __('WordPress Core Files', 'mxp-dev-tools');
						break;
					case 'uploads_files':
						$type_name = __('User Upload Files', 'mxp-dev-tools');
						break;
					case 'uncategorized_files':
						$type_name = __('Uncategorized Files', 'mxp-dev-tools');
						break;
					case 'theme_files':
						$type_name = __('Theme Files', 'mxp-dev-tools');
						break;
					case 'plugin_files':
						$type_name = __('Plugin Files', 'mxp-dev-tools');
						break;
					default:
						break;
					}
					if ($type == 'dot_files') {
						echo __('<h3>All <font color="red">', 'mxp-dev-tools') . $type_name . '</font></h3>';
					} else {
						echo '<h3>' . $day_from . ' ~ ' . $day_to . __(' with changes to <font color="red">', 'mxp-dev-tools') . $type_name . '</font></h3>';
					}
					usort($rows, function ($item1, $item2) {
						if ($item1['mod_time'] == $item2['mod_time']) {
							return 0;
						}
						return $item1['mod_time'] > $item2['mod_time'] ? -1 : 1;
					});
					foreach ($rows as $key => $row) {
						$full_path = $row['full_path'];
						$relative_path = explode(DIRECTORY_SEPARATOR, $row['relative_path']);
						if (count($relative_path) > 1) {
							$relative_path[0] = '<strong><font color="orange">' . $relative_path[0] . '</font></strong>';
							$relative_path = implode(DIRECTORY_SEPARATOR, $relative_path);
						} else {
							$relative_path = $relative_path[0];
						}
						$_file = pathinfo($row['name']);

						$mod_time = date('Y-m-d H:i:s', $row['mod_time']);
						if (isset($_file['extension']) && in_array(strtoupper($_file['extension']), array('PHP', 'PHP4', 'PHP5', 'CGI', 'PL', 'EXE', 'SH', 'ICO'))) {
							$name = '<strong><font color="coral">' . esc_html($row['name']) . '</font></strong>';
						} else {
							$name = '<font color="blue">' . esc_html($row['name']) . '</font>';
						}
						$mxp_download_action_link = admin_url('admin-ajax.php?action=mxp_current_plugin_download&path=' . base64_encode($full_path) . '&type=file&context=recently_mod_file');
						$mxp_download_action_link = add_query_arg('_wpnonce', wp_create_nonce('mxp-download-current-plugins-' . base64_encode($full_path)), $mxp_download_action_link);
						$download_link = '<a target="_blank" href="' . esc_url($mxp_download_action_link) . __('" class="mxp_plugin_download_link" class="button">Download</a>', 'mxp-dev-tools');
						$mod_rows[] = array(
							__('Path', 'mxp-dev-tools') => $relative_path,
							__('File Name', 'mxp-dev-tools') => $name,
							__('Modified', 'mxp-dev-tools') => $mod_time,
							__('Actions', 'mxp-dev-tools') => $download_link,
						);
					}
					echo $this->build_table($mod_rows);
				}
			}

		});
	}

	public function show_highlight_string($string) {
		if (function_exists('highlight_string')) {
			highlight_string($string);
		} else {
			echo '<pre>' . $string . '</pre>';
		}
	}

	public function getwpconfig_page_cb() {
		include ABSPATH . 'wp-includes/version.php';
		/* translators: 1: WordPress version, 2: current user ID. */
		$this->page_wraper(sprintf(__('View Site Settings (WP: %1$s / User ID: %2$d)', 'mxp-dev-tools'), $wp_version, get_current_user_id()), function () {
			echo __('<h2>Network Information</h2></br>', 'mxp-dev-tools');
			$response = wp_remote_get('https://undo.im/json?v=' . self::$VERSION . '&from=' . get_site_url(), MDTRemoteRequestPolicy::apply(array('sslverify' => false, 'timeout' => 5), 'system_info'));
			if (!is_wp_error($response)) {
				if (200 == wp_remote_retrieve_response_code($response)) {
					$body = json_decode(wp_remote_retrieve_body($response), true);
					if (!is_array($body)) {
						echo __('<p>Could not parse external IP information (invalid API response format)</p>', 'mxp-dev-tools');
						$body = array();
					}
					// 相容大小寫 key（API 端可能回傳 IP/ip、UA/ua、CF/cf）
					$raw_ip = $body['IP'] ?? $body['ip'] ?? '';
					$ipv4 = '';
					$ipv6 = '';
					$ip = explode('.', $raw_ip);
					// 找不到 IPv6 的話會噴一個警告，設定這個處理捕捉警告，就不會這麼難看惹 Ref: https://stackoverflow.com/questions/1241728/can-i-try-catch-a-warning
					set_error_handler(function ($errno, $errstr, $errfile, $errline) {
						// error was suppressed with the @-operator
						if (0 === error_reporting()) {
							return false;
						}
						throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
					});

					if (count($ip) == 4) {
						$ipv4 = $raw_ip;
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
								$ipv6 = __('No IPv6 resource available!', 'mxp-dev-tools');
							}
						}
						if (function_exists('fsockopen') && 'NONE' === $ipv6 && function_exists('stream_socket_get_name')) {
							try {
								$fp = fsockopen('tcp://[2606:4700:4700::1111]', 53, $errno, $errstr, 5);
								if (!$fp) {
									$ipv6 = "fsockopen get IPv6 error: $errstr ($errno)";
								} else {
									$local_endpoint = stream_socket_get_name($fp, false); // 拿到本機請求的 socket 資源
									if (preg_match('/\[(.*?)\]/', $local_endpoint, $matches)) {
										$ipv6 = $matches[1];
									}
									fclose($fp);
								}
							} catch (\Exception $ex) {
								$ipv6 = __('No IPv6 resource available!', 'mxp-dev-tools');
							}
						}
					} else {
						$ipv6 = $raw_ip;
						$ipv4 = 'NONE';
						// 反之，如果有 v6 那就來問問看 v4
						if (function_exists('socket_create') && function_exists('socket_connect') && function_exists('socket_getsockname') && function_exists('socket_close')) {
							$sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
							try {
								socket_connect($sock, "8.8.8.8", 53);
								socket_getsockname($sock, $qname);
								socket_close($sock);
								$ipv4 = $qname;
							} catch (\Exception $ex) {
								$ipv4 = __('No IPv4 resource available!', 'mxp-dev-tools');
							}
						}
						if (function_exists('fsockopen') && 'NONE' === $ipv4 && function_exists('stream_socket_get_name')) {
							try {
								$fp = fsockopen('tcp://8.8.8.8', 53, $errno, $errstr, 5);
								if (!$fp) {
									$ipv4 = "fsockopen get IPv4 error: $errstr ($errno)";
								} else {
									$local_endpoint = stream_socket_get_name($fp, false); // 拿到本機請求的 socket 資源
									$ipv4 = current(explode(':', $local_endpoint));
									fclose($fp);
								}
							} catch (\Exception $ex) {
								$ipv4 = __('No IPv4 resource available!', 'mxp-dev-tools');
							}
						}
					}
					restore_error_handler();
					$UA = $body['UA'] ?? $body['ua'] ?? '';
					$cf_data = $body['CF'] ?? $body['cf'] ?? array();
					$asn = $cf_data['asn'] ?? $cf_data['ASN'] ?? '';
					$asOrganization = $cf_data['asOrganization'] ?? '';
					$country = $cf_data['country'] ?? '';
					$city = $cf_data['city'] ?? '';
					$timezone = $cf_data['timezone'] ?? '';
					// $headers = wp_remote_retrieve_headers( $response );
					$html = __('<table><thead><tr><th colspan="2">Current Host Resources</th></tr></thead><tbody>', 'mxp-dev-tools');
					$html .= '<tr><td><strong>IPv4</strong></td><td>' . $ipv4 . "</td></tr>";
					$html .= '<tr><td><strong>IPv6</strong></td><td>' . $ipv6 . "</td></tr>";
					$html .= '<tr><td><strong>User Agent</strong></td><td>' . $UA . "</td></tr>";
					$html .= '<tr><td><strong>ASN</strong></td><td>' . $asn . "</td></tr>";
					$html .= '<tr><td><strong>Organization</strong></td><td>' . $asOrganization . "</td></tr>";
					$html .= '<tr><td><strong>Country</strong></td><td>' . $country . "</td></tr>";
					$html .= '<tr><td><strong>City</strong></td><td>' . $city . "</td></tr>";
					$html .= '<tr><td><strong>TimeZone</strong></td><td>' . $timezone . "</td></tr>";
					$html .= '</tbody></table>';
					echo $html;
				} else {
					$error_message = wp_remote_retrieve_response_message($response);
					echo __('Query error: ', 'mxp-dev-tools') . $error_message . "<br>" . PHP_EOL;
				}
			} else {
				$error_message = $response->get_error_message();
				echo __('Request error: ', 'mxp-dev-tools') . $error_message . "<br>" . PHP_EOL;
			}
			echo '<hr></br>';
			$wp_config = '';
			$wp_config_dir_path = '';
			$file = $this->get_filename_dir_path('wp-config.php');
			if (count($file) > 0) {
				$wp_config = file_get_contents($file[0]);
				$wp_config_dir_path = $file[0];
			} else {
				$wp_config = file_get_contents(ABSPATH . 'wp-config.php');
				$wp_config_dir_path = ABSPATH . 'wp-config.php';
			}
			echo __('wp-config.php path: <strong>', 'mxp-dev-tools') . $wp_config_dir_path . '</strong></br>';
			$this->show_highlight_string($wp_config);
			echo '<hr></br>';
			echo __('Page functionality inspired by: <a href="https://tw.wordpress.org/plugins/system-dashboard/">System Dashboard</a></br>', 'mxp-dev-tools');
			echo $this->build_table($this->get_wp_all_contants());
			echo '<hr></br>';
			echo __('<h2>.htaccess File Contents</h2></br>', 'mxp-dev-tools');
			if (file_exists(ABSPATH . '.htaccess')) {
				$this->show_highlight_string(file_get_contents(ABSPATH . '.htaccess'));
			} else {
				echo __('File not found.', 'mxp-dev-tools');
			}
			echo '<hr></br>';
			echo __('<h2>.user.ini File Contents</h2></br>', 'mxp-dev-tools');
			if (file_exists(ABSPATH . '.user.ini')) {
				$this->show_highlight_string(file_get_contents(ABSPATH . '.user.ini'));
			} else {
				echo __('File not found.', 'mxp-dev-tools');
			}
		});
	}
}
