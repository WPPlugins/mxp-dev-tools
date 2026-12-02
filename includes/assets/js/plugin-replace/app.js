(function ($) {
	'use strict';
	var __ = window.wp.i18n.__;
	var setControlDisabled = window.MxpAjaxHelpers.setControlDisabled;

	var $file = $('#mxp_replace_file');
	var $btn = $('#mxp_replace_upload');
	var $result = $('#mxp_replace_result');

	$file.on('change', function () {
		$btn.prop('disabled', !this.files.length);
	});

	$btn.on('click', function () {
		var file = $file[0].files[0];
		if (!file) return;
		if (file.size > MxpReplace.max_upload) {
			$result.html(__('<div class="notice notice-error"><p>File exceeds the upload limit (', 'mxp-dev-tools') + Math.round(MxpReplace.max_upload / 1024 / 1024) + __(' MB)</p></div>', 'mxp-dev-tools'));
			return;
		}

		var type = $('input[name="mxp_replace_type"]:checked').val();
		var fd = new FormData();
		fd.append('action', 'mxp_upload_replace_package');
		fd.append('nonce', MxpReplace.nonce);
		fd.append('type', type);
		fd.append('package', file);

		setControlDisabled($btn, true).text(__('Checking Upload…', 'mxp-dev-tools'));
		$result.html('');

		$.ajax({
			url: MxpReplace.ajaxurl,
			method: 'POST',
			data: fd,
			processData: false,
			contentType: false,
			success: function (resp) {
				setControlDisabled($btn, false).text(__('Upload and Check', 'mxp-dev-tools'));
				if (!resp.success) {
					$result.html('<div class="notice notice-error"><p>' + resp.data.msg + '</p></div>');
					return;
				}
				renderConfirm(resp.data, type);
			},
			error: function () {
				setControlDisabled($btn, false).text(__('Upload and Check', 'mxp-dev-tools'));
				$result.html(__('<div class="notice notice-error"><p>Request failed. Please try again.</p></div>', 'mxp-dev-tools'));
			}
		});
	});

	function renderConfirm(data, type) {
		var info = data.info;
		var match = data.match;
		var html = '<div class="card" style="max-width:600px;margin-top:1em;">';
		html += '<h3>📦 ' + esc(info.name) + ' v' + esc(info.version) + '</h3>';

		if (match.slug) {
			html += '<table class="widefat striped"><tbody>';
			html += __('<tr><td>Target</td><td>', 'mxp-dev-tools') + esc(match.name) + '</td></tr>';
			html += __('<tr><td>Installed Version</td><td>', 'mxp-dev-tools') + esc(match.version) + '</td></tr>';
			html += __('<tr><td>Uploaded Version</td><td>', 'mxp-dev-tools') + esc(info.version) + '</td></tr>';
			html += __('<tr><td>Current Status</td><td>', 'mxp-dev-tools') + (match.is_active ? __('<span style="color:green">Active</span>', 'mxp-dev-tools') : __('Inactive', 'mxp-dev-tools')) + '</td></tr>';
			html += '</tbody></table>';
			html += __('<p style="margin-top:1em;"><button type="button" id="mxp_do_replace" class="button button-primary">Confirm Replacement</button> ', 'mxp-dev-tools');
			html += __('<button type="button" id="mxp_cancel_replace" class="button">Cancel</button></p>', 'mxp-dev-tools');
		} else {
			html += __('<p>⚠️ No matching <code>', 'mxp-dev-tools') + esc(info.slug) + __('</code> was found on the server, so it cannot be replaced. Use the standard installation method instead.</p>', 'mxp-dev-tools');
		}
		html += '</div>';
		$result.html(html);

		$('#mxp_cancel_replace').on('click', function () {
			$result.html(__('<p>Canceled.</p>', 'mxp-dev-tools'));
		});

		$('#mxp_do_replace').on('click', function () {
			setControlDisabled($(this), true).text(__('Replacing…', 'mxp-dev-tools'));
			$.post(MxpReplace.ajaxurl, {
				action: 'mxp_confirm_replace',
				nonce: MxpReplace.nonce
			}, function (resp) {
				if (!resp.success) {
					$result.html('<div class="notice notice-error"><p>' + resp.data.msg + '</p></div>');
					return;
				}
				renderStatus(resp.data);
			}).fail(function () {
				$result.html(__('<div class="notice notice-error"><p>Replacement request failed.</p></div>', 'mxp-dev-tools'));
			});
		});
	}

	function renderStatus(data) {
		var html = '<div class="notice notice-success" style="padding:12px;margin-top:1em;">';
		html += '<p>✅ <strong>' + esc(data.name) + '</strong> v' + esc(data.version) + __(' Replacement complete!</p>', 'mxp-dev-tools');
		html += '<p style="margin-top:8px;">';

		if (data.was_active) {
			html += __('This ', 'mxp-dev-tools') + (data.type === 'plugin' ? __('Plugin', 'mxp-dev-tools') : __('Theme', 'mxp-dev-tools')) + __(' was <strong>active</strong> before replacement.', 'mxp-dev-tools');
		}
		html += '</p><p>';
		html += __('<button type="button" class="button button-primary mxp_set_status" data-action="activate">Activate</button> ', 'mxp-dev-tools');
		html += __('<button type="button" class="button mxp_set_status" data-action="keep">Keep Inactive</button> ', 'mxp-dev-tools');
		html += __('<button type="button" class="button mxp_rollback">Roll Back to Previous Version</button>', 'mxp-dev-tools');
		html += '</p></div>';
		$result.html(html);

		$('.mxp_set_status').on('click', function () {
			var actionType = $(this).data('action');
			setControlDisabled($('.mxp_set_status, .mxp_rollback'), true);
			$.post(MxpReplace.ajaxurl, {
				action: 'mxp_replace_set_status',
				nonce: MxpReplace.nonce,
				action_type: actionType,
				type: data.type,
				file: data.file,
				slug: data.file
			}, function (resp) {
				if (resp.success) {
					$result.html('<div class="notice notice-success"><p>' + resp.data.msg + '</p></div>');
				} else {
					$result.html('<div class="notice notice-error"><p>' + resp.data.msg + '</p></div>');
				}
			});
		});

		$('.mxp_rollback').on('click', function () {
			setControlDisabled($('.mxp_set_status, .mxp_rollback'), true);
			var slug = data.file.split('/')[0] || data.file.replace('.php', '');
			$.post(MxpReplace.ajaxurl, {
				action: 'mxp_replace_rollback',
				nonce: MxpReplace.nonce,
				type: data.type,
				slug: slug
			}, function (resp) {
				if (resp.success) {
					$result.html('<div class="notice notice-warning"><p>' + resp.data.msg + '</p></div>');
				} else {
					$result.html('<div class="notice notice-error"><p>' + resp.data.msg + '</p></div>');
				}
			});
		});
	}

	function esc(str) {
		var div = document.createElement('div');
		div.textContent = str || '';
		return div.innerHTML;
	}
})(jQuery);
