(function($) {
    var __ = window.wp.i18n.__;
    var setControlDisabled = window.MxpAjaxHelpers.setControlDisabled;
    function download(path) {
        var iframe = document.createElement('iframe');
        iframe.setAttribute('src', path);
        document.body.appendChild(iframe);
    }

    function formatError(res) {
        return window.MxpAjaxHelpers.formatError(res, __('Installation failed', 'mxp-dev-tools'));
    }

    $(document).ready(function() {
        $('.install_other').click(function() {
            setControlDisabled($(this), true);
            var id = $(this).data().id;
            var dlink = $(this).data().dlink;
            download(dlink);
        });
        $('.install_theme').click(function() {
            setControlDisabled($(this), true).text(__('Downloading and installing…', 'mxp-dev-tools'));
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
                        $(self).text(__('Installed successfully', 'mxp-dev-tools'));
                        if (res.data && res.data.warning) {
                            $(self).after('<br/><small style="color:orange;">' + window.MxpAjaxHelpers.escapeHtml('\u26a0 ' + res.data.warning) + '</small>');
                            console.warn(__('[MXP Dev Tools] Theme installed with warnings:', 'mxp-dev-tools'), res.data.warning);
                        }
                        $('.activate_theme[data-id="' + id + '"]').show();
                    } else {
                        $(self).text(formatError(res));
                        setControlDisabled($(self), false);
                    }
                    next();
                });
            });
        });
        $('.activate_theme').click(function() {
            location.href = Mxp_AJAX.themesurl;
        });
        $('.install_plugin').click(function() {
            setControlDisabled($(this), true).text(__('Downloading and installing…', 'mxp-dev-tools'));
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
                        $(self).text(__('Installed successfully', 'mxp-dev-tools'));
                        if (res.data && res.data.warning) {
                            $(self).after('<br/><small style="color:orange;">' + window.MxpAjaxHelpers.escapeHtml('\u26a0 ' + res.data.warning) + '</small>');
                            console.warn(__('[MXP Dev Tools] Plugin installed with warnings:', 'mxp-dev-tools'), res.data.warning);
                        }
                        $('.activate_plugin[data-id="' + id + '"]').show();
                    } else {
                        $(self).text(formatError(res));
                        setControlDisabled($(self), false);
                    }
                    next();
                });
            });
        });
        $('.activate_plugin').click(function() {
            setControlDisabled($(this), true).text(__('Activating…', 'mxp-dev-tools'));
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
                        $(self).text(__('Activated successfully', 'mxp-dev-tools'));
                    } else {
                        $(self).text(__('Activation failed', 'mxp-dev-tools'));
                        setControlDisabled($(self), false);
                    }
                    next();
                });
            });
        });
    });
})(jQuery);
