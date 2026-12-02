(function($) {
    var __ = window.wp.i18n.__;
    function reload_status() {
        var list = $('.plugins_list[type="checkbox"]');
        for (var i = 0; i < list.length; ++i) {
            var p = JSON.parse($('#p_' + (i + 1)).val());
            if (p.file != '' && !p.activated) {
                $('.mxp-activate[data-id="p_' + p.id + '"]').prop('disabled', false);
            }
            if (p.status == 'install') {
                $('.mxp-install[data-id="p_' + p.id + '"]').prop('disabled', false)
            }
            if (p.status == 'update_available') {
                $('.mxp-update[data-id="p_' + p.id + '"]').prop('disabled', false)
            }
        }
    }

    function formatError(res) {
        return window.MxpAjaxHelpers.formatErrorHtml(res, __('Installation/Update Failed', 'mxp-dev-tools'));
    }

    function formatSuccess(res, defaultMsg) {
        return window.MxpAjaxHelpers.formatSuccess(res, defaultMsg, __('Install/Update', 'mxp-dev-tools'));
    }

    $(document).ajaxStop(function() {
        reload_status();
    });
    $(document).ready(function() {
        reload_status();
        $('.mxp-install').click(function() {
            var id = $(this).data('id');
            $('div.' + id).html(__('<font color=red>Installing...</font>', 'mxp-dev-tools'));
            var info = JSON.parse($('#' + id).val());
            var data = {
                'action': 'mxp_install_plugin',
                'nonce': Mxp_AJAX.nonce,
                'activated': info.activated,
                'dlink': info.dlink,
                'slug': info.slug,
                'file': info.file,
                'name': info.name,
                'version': info.version
            };
            var self = this;
            $(this).prop('disabled', true);
            $(document).queue(function(next) {
                $.post(ajaxurl, data, function(res) {
                    if (res.success) {
                        var update_info = JSON.parse(res.data.info);
                        info.file = update_info.file;
                        info.status = update_info.status;
                        $('div.' + id).html(formatSuccess(res, __('Installed successfully!', 'mxp-dev-tools')));
                        $('#' + id).val(JSON.stringify(info));
                    } else {
                        $('div.' + id).html('<font color=red>' + formatError(res) + '</font>');
                        $(self).prop('disabled', true);
                    }
                    next();
                });
            });
        });
        $('.mxp-update').click(function() {
            var id = $(this).data('id');
            $('div.' + id).html(__('<font color=red>Updating...</font>', 'mxp-dev-tools'));
            var info = JSON.parse($('#' + id).val());
            var data = {
                'action': 'mxp_install_plugin',
                'nonce': Mxp_AJAX.nonce,
                'activated': info.activated,
                'dlink': info.dlink,
                'slug': info.slug,
                'file': info.file,
                'name': info.name,
                'version': info.version,
                'update': 'true',
            };
            var self = this;
            $(this).prop('disabled', true);
            $(document).queue(function(next) {
                $.post(ajaxurl, data, function(res) {
                    if (res.success) {
                        var update_info = JSON.parse(res.data.info);
                        info.file = update_info.file;
                        info.status = update_info.status;
                        $('div.' + id).html(formatSuccess(res, __('Updated successfully!', 'mxp-dev-tools')));
                        $('#' + id).val(JSON.stringify(info));
                    } else {
                        $('div.' + id).html('<font color=red>' + formatError(res) + '</font>');
                        $(self).prop('disabled', true);
                    }
                    next();
                });
            });
        });
        $('.mxp-activate').click(function() {
            var id = $(this).data('id');
            $('div.' + id).html(__('<font color=red>Activating...</font>', 'mxp-dev-tools'));
            var info = JSON.parse($('#' + id).val());
            var data = {
                'action': 'mxp_activate_plugin',
                'nonce': Mxp_AJAX.nonce,
                'activated': info.activated,
                'dlink': info.dlink,
                'slug': info.slug,
                'file': info.file,
                'name': info.name,
                'version': info.version
            };
            var self = this;
            $(this).prop('disabled', true);
            $(document).queue(function(next) {
                $.post(ajaxurl, data, function(res) {
                    if (res.success) {
                        var update_info = res.data;
                        info.activated = update_info.activated;
                        $('div.' + id).html(__('<font color=blue>Activated successfully!</br>(Refresh the page)</font>', 'mxp-dev-tools'));
                        $('#' + id).val(JSON.stringify(info));
                    } else {
                        if (res.data && (res.data.msg || res.data.errorMessage)) {
                            var msg = res.data.errorMessage || res.data.msg;
                            $('div.' + id).html('<font color=red>' + window.MxpAjaxHelpers.escapeHtml(msg) + '</font>');
                        } else {
                            $('div.' + id).html(__('<font color=red>The plugin returned a configuration response. Refresh the page after all installations finish.</font>', 'mxp-dev-tools'));
                        }
                        $(self).prop('disabled', true);
                    }
                    next();
                });
            });
        });
        $('.button.action').click(function() {
            var id = $(this).attr('id');
            var select = '';
            if (id === 'doaction') {
                select = $('select[name="action"]');
            } else {
                select = $('select[name="action2"]');
            }
            var list = $('.plugins_list[type="checkbox"]');
            for (var i = 0; i < list.length; ++i) {
                var id = $(list[i]).data('id');
                var p = JSON.parse($('#' + id).val());
                if (p.file != '' && !p.activated && !$('.mxp-activate[data-id="p_' + p.id + '"]').prop('disabled')) {
                    if (select.val() === 'activate' && $('.plugins_list[data-id="' + id + '"]').is(":checked")) $('.mxp-activate[data-id="p_' + p.id + '"]').trigger('click');
                }
                if (p.status == 'install' && !$('.mxp-install[data-id="p_' + p.id + '"]').prop('disabled')) {
                    if (select.val() === 'install' && $('.plugins_list[data-id="' + id + '"]').is(":checked")) $('.mxp-install[data-id="p_' + p.id + '"]').trigger('click');
                }
            }
        });
    });
})(jQuery);
