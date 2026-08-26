(function($) {
    function download(path) {
        var iframe = document.createElement('iframe');
        iframe.setAttribute('src', path);
        document.body.appendChild(iframe);
    }

    function formatError(res) {
        return window.MxpAjaxHelpers.formatError(res, '安裝失敗');
    }

    $(document).ready(function() {
        $('.install_other').click(function() {
            $(this).prop('disabled', true);
            var id = $(this).data().id;
            var dlink = $(this).data().dlink;
            download(dlink);
        });
        $('.install_theme').click(function() {
            $(this).prop('disabled', true);
            $(this).text('下載安裝中');
            var id = $(this).data().id;
            var dlink = $(this).data().dlink;
            var data = {
                'action': 'mxp_install_theme',
                'nonce': Mxp_AJAX.nonce,
                'dlink': dlink,
            };
            var self = this;
            $(document).queue(function(next) {
                $.post(ajaxurl, data, function(res) {
                    if (res.success) {
                        $(self).text('安裝成功');
                        if (res.data && res.data.warning) {
                            $(self).after('<br/><small style="color:orange;">' + window.MxpAjaxHelpers.escapeHtml('\u26a0 ' + res.data.warning) + '</small>');
                            console.warn('[MXP Dev Tools] 主題安裝成功但有警告:', res.data.warning);
                        }
                        $('.activate_theme[data-id="' + id + '"]').show();
                    } else {
                        $(self).text(formatError(res));
                        $(self).prop('disabled', false);
                    }
                    next();
                });
            });
        });
        $('.activate_theme').click(function() {
            location.href = Mxp_AJAX.themesurl;
        });
        $('.install_plugin').click(function() {
            $(this).prop('disabled', true);
            $(this).text('下載安裝中');
            var id = $(this).data().id;
            var dlink = $(this).data().dlink;
            var name = $(this).data().name;
            var data = {
                'action': 'mxp_install_plugin',
                'nonce': Mxp_AJAX.nonce,
                'activated': false,
                'dlink': dlink,
                'slug': 'none',
                'file': 'false',
                'name': name,
                'version': 'none'
            };
            var self = this;
            $(document).queue(function(next) {
                $.post(ajaxurl, data, function(res) {
                    if (res.success) {
                        $(self).text('安裝成功');
                        if (res.data && res.data.warning) {
                            $(self).after('<br/><small style="color:orange;">' + window.MxpAjaxHelpers.escapeHtml('\u26a0 ' + res.data.warning) + '</small>');
                            console.warn('[MXP Dev Tools] 外掛安裝成功但有警告:', res.data.warning);
                        }
                        $('.activate_plugin[data-id="' + id + '"]').show();
                    } else {
                        $(self).text(formatError(res));
                        $(self).prop('disabled', false);
                    }
                    next();
                });
            });
        });
        $('.activate_plugin').click(function() {
            $(this).prop('disabled', true);
            $(this).text('啟用中');
            var name = $(this).data().name;
            var data = {
                'action': 'mxp_activate_plugin',
                'nonce': Mxp_AJAX.nonce,
                'activated': false,
                'dlink': 'none',
                'slug': 'none',
                'name': name,
                'version': 'none'
            };
            var self = this;
            $(document).queue(function(next) {
                $.post(ajaxurl, data, function(res) {
                    if (res.success) {
                        $(self).text('啟用成功');
                    } else {
                        $(self).text('啟用失敗');
                        $(self).prop('disabled', false);
                    }
                    next();
                });
            });
        });
    });
})(jQuery);
