(function ($) {
	'use strict';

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
			$result.html('<div class="notice notice-error"><p>檔案超過上傳限制（' + Math.round(MxpReplace.max_upload / 1024 / 1024) + 'MB）</p></div>');
			return;
		}

		var type = $('input[name="mxp_replace_type"]:checked').val();
		var fd = new FormData();
		fd.append('action', 'mxp_upload_replace_package');
		fd.append('nonce', MxpReplace.nonce);
		fd.append('type', type);
		fd.append('package', file);

		$btn.prop('disabled', true).text('上傳檢查中…');
		$result.html('');

		$.ajax({
			url: MxpReplace.ajaxurl,
			method: 'POST',
			data: fd,
			processData: false,
			contentType: false,
			success: function (resp) {
				$btn.prop('disabled', false).text('上傳並檢查');
				if (!resp.success) {
					$result.html('<div class="notice notice-error"><p>' + resp.data.msg + '</p></div>');
					return;
				}
				renderConfirm(resp.data, type);
			},
			error: function () {
				$btn.prop('disabled', false).text('上傳並檢查');
				$result.html('<div class="notice notice-error"><p>請求失敗，請重試</p></div>');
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
			html += '<tr><td>目標</td><td>' + esc(match.name) + '</td></tr>';
			html += '<tr><td>現有版本</td><td>' + esc(match.version) + '</td></tr>';
			html += '<tr><td>上傳版本</td><td>' + esc(info.version) + '</td></tr>';
			html += '<tr><td>當前狀態</td><td>' + (match.is_active ? '<span style="color:green">啟用中</span>' : '停用') + '</td></tr>';
			html += '</tbody></table>';
			html += '<p style="margin-top:1em;"><button type="button" id="mxp_do_replace" class="button button-primary">確認取代</button> ';
			html += '<button type="button" id="mxp_cancel_replace" class="button">取消</button></p>';
		} else {
			html += '<p>⚠️ 伺服器上找不到對應的 <code>' + esc(info.slug) + '</code>，無法取代。請改用一般安裝方式。</p>';
		}
		html += '</div>';
		$result.html(html);

		$('#mxp_cancel_replace').on('click', function () {
			$result.html('<p>已取消。</p>');
		});

		$('#mxp_do_replace').on('click', function () {
			$(this).prop('disabled', true).text('取代中…');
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
				$result.html('<div class="notice notice-error"><p>取代請求失敗</p></div>');
			});
		});
	}

	function renderStatus(data) {
		var html = '<div class="notice notice-success" style="padding:12px;margin-top:1em;">';
		html += '<p>✅ <strong>' + esc(data.name) + '</strong> v' + esc(data.version) + ' 取代完成！</p>';
		html += '<p style="margin-top:8px;">';

		if (data.was_active) {
			html += '此' + (data.type === 'plugin' ? '外掛' : '主題') + '取代前為<strong>啟用</strong>狀態。';
		}
		html += '</p><p>';
		html += '<button type="button" class="button button-primary mxp_set_status" data-action="activate">啟用</button> ';
		html += '<button type="button" class="button mxp_set_status" data-action="keep">保持停用</button> ';
		html += '<button type="button" class="button mxp_rollback">回滾到上一版</button>';
		html += '</p></div>';
		$result.html(html);

		$('.mxp_set_status').on('click', function () {
			var actionType = $(this).data('action');
			$('.mxp_set_status, .mxp_rollback').prop('disabled', true);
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
			$('.mxp_set_status, .mxp_rollback').prop('disabled', true);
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
