/**
 * Plugin for using queue for multiple ajax requests.
 *
 * @autor Pavel Máca
 * @github https://github.com/PavelMaca
 * @license MIT
 * @Gist https://gist.github.com/pavelmaca/942485
 */
(function($) {
    var __ = window.wp.i18n.__;
    var AjaxQueue = function(options) {
        this.options = options || {};
        var oldComplete = options.complete || function() {};
        var completeCallback = function(XMLHttpRequest, textStatus) {
            (function() {
                oldComplete(XMLHttpRequest, textStatus);
            })();
            $.ajaxQueue.currentRequest = null;
            $.ajaxQueue.startNextRequest();
        };
        this.options.complete = completeCallback;
    };
    AjaxQueue.prototype = {
        options: {},
        perform: function() {
            $.ajax(this.options);
        }
    }
    $.ajaxQueue = {
        queue: [],
        currentRequest: null,
        stopped: false,
        stop: function() {
            $.ajaxQueue.stopped = true;
        },
        run: function() {
            $.ajaxQueue.stopped = false;
            $.ajaxQueue.startNextRequest();
        },
        clear: function() {
            $.ajaxQueue.queue = [];
            $.ajaxQueue.currentRequest = null;
        },
        addRequest: function(options) {
            var request = new AjaxQueue(options);
            $.ajaxQueue.queue.push(request);
            $.ajaxQueue.startNextRequest();
        },
        startNextRequest: function() {
            if ($.ajaxQueue.currentRequest) {
                return false;
            }
            var request = $.ajaxQueue.queue.shift();
            if (request) {
                $.ajaxQueue.currentRequest = request;
                request.perform();
            }
        }
    }
})(jQuery);
(function($) {
    function escape(htmlStr) {
        return htmlStr.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#39;");
    }

    function get_select_tables() {
        var get_select_tables = [];
        $("input.select_tables:checked").each(function() {
            get_select_tables.push(this.value);
        });;
        return get_select_tables;
    }
    $(document).ready(function() {
        $('#check_all').click(function() {
            var checkBoxes = $("input.select_tables");
            checkBoxes.prop("checked", !checkBoxes.prop("checked"));
        });
        $('#select_dbname').change(function() {
            if ('URLSearchParams' in window) {
                var searchParams = new URLSearchParams(window.location.search);
                searchParams.set("dbname", $(this).val());
                window.location.search = searchParams.toString();
            } else {
                alert(__('Your browser is too old. Please manually add the selected dbname= parameter.', 'mxp-dev-tools'));
            }
        });
        $('#replace_preview').click(function() {
            var dbname = $('#select_dbname').val();
            var tables = get_select_tables();
            var replace_from = $('#replace_from').val().split('\n');
            var replace_to = $('#replace_to').val().split('\n');
            console.log(tables, replace_from, replace_to);
            if (tables.length == 0) {
                alert(__('Select at least one database table!', 'mxp-dev-tools'));
                return;
            }
            if (replace_from.length != replace_to.length) {
                alert(__('Search and replacement counts must match!', 'mxp-dev-tools'));
                return;
            }
            var err = '';
            for (var i = replace_from.length - 1; i >= 0; i--) {
                if (replace_from[i] == replace_to[i]) {
                    err += __('Entry ', 'mxp-dev-tools') + (i + 1) + __(' must have different search and replacement values!\n', 'mxp-dev-tools');
                }
            }
            if (err != '') {
                alert(err);
                return;
            }
            // preview_result 
            $('#preview_result').html(__('<strong><font color="blue">Running. This may take longer if many tables are being modified. Please wait.</font></strong', 'mxp-dev-tools'));
            $('#replace_preview').prop('disabled', true);
            var pendingRequests = tables.length * replace_from.length;
            //重置「操作」資訊
            $('.table_result').each(function(i, e) {
                $(e).html('');
            });
            // 從 table 開始拆
            for (var t_index = tables.length - 1; t_index >= 0; t_index--) {
                for (var r_index = replace_from.length - 1; r_index >= 0; r_index--) {
                    var ajax_options = {
                        method: "POST",
                        url: MXP.ajaxurl,
                        cache: false,
                        context: {
                            t_index: t_index,
                            r_index: r_index,
                            table: tables[t_index],
                            replace_from: replace_from[r_index],
                            replace_to: replace_to[r_index],
                            total_replace_count: replace_from.length
                        },
                        error: function(res) {
                            console.log('Error', res);
                            $('#preview_result').html(__('<strong><font color="red">An error occurred during preview. Check the browser console for details.</font></strong>', 'mxp-dev-tools'));
                        },
                        success: function(res) {
                            var _self = this;
                            if (res.success) {
                                console.log(_self, res.data);
                                var str = '';
                                var changed = [];
                                var changed_str = '';
                                for (var i = res.data.report.length - 1; i >= 0; i--) {
                                    changed[i] = [];
                                    var current_report = res.data.report[i];
                                    str += __('Table (', 'mxp-dev-tools') + _self.table + __('), replacement set ', 'mxp-dev-tools') + (_self.r_index + 1) + __(' (', 'mxp-dev-tools') + _self.replace_from + ' -> ' + _self.replace_to + __(') preview: ', 'mxp-dev-tools') + current_report.change + '/' + current_report.rows + __(' records will change. Time: ', 'mxp-dev-tools') + (Math.round((current_report.end - current_report.start) * 100) / 100) + __(' seconds.</br>\n', 'mxp-dev-tools');
                                    var tables = current_report.table_reports;
                                    Object.keys(tables).forEach(function(key) {
                                        $('#' + key).html(__('Table (', 'mxp-dev-tools') + _self.table + __('), replacement set ', 'mxp-dev-tools') + (_self.r_index + 1) + __(' group <font color="blue">', 'mxp-dev-tools') + tables[key].change + __(' records will be changed (preview)</font></br>', 'mxp-dev-tools') + $('#' + key).html());
                                        if (tables[key].change > 0 && tables[key].changes.length > 0) {
                                            var show_change = tables[key].changes[0];
                                            console.log(key, show_change);
                                            changed[i].push(__('<strong>Replacement preview (one record)</strong></br>Field:', 'mxp-dev-tools') + show_change.column + __('</br>Before:<pre><code>', 'mxp-dev-tools') + escape(show_change.from) + __('</code></pre></br>After:<pre><code>', 'mxp-dev-tools') + escape(show_change.to) + '</code></pre></br>\n');
                                        }
                                    });
                                    if (changed[i][0] !== undefined) {
                                        changed_str += changed[i][0];
                                    }
                                }
                                str += changed_str;
                                $('#preview_result').html('<font color="blue">' + str + '</font>' + $('#preview_result').html());
                                if ($('#' + _self.table).html() == '') {
                                    $('#' + _self.table).html(__('<strong><font color="red">Search and replace cannot be performed on this table.</font></strong>', 'mxp-dev-tools'));
                                }
                            } else {
                                console.log(res.data);
                            }
                        },
                        complete: function() {
                            pendingRequests--;
                            if (pendingRequests === 0) {
                                $('#replace_preview').prop('disabled', false);
                            }
                        },
                        data: {
                            'action': 'mxp_ajax_search_replace_db',
                            'nonce': MXP.nonce,
                            'tables': [tables[t_index]],
                            'replace_from': [replace_from[r_index]],
                            'replace_to': [replace_to[r_index]],
                            'dbname': dbname,
                            'dry_run': true
                        }
                    };
                    $.ajaxQueue.addRequest(ajax_options);
                }
            }
        });
        $('#go_replace').click(function() {
            var yes = confirm(__('This will perform the actual database search and replace. Make sure you have a backup before proceeding!', 'mxp-dev-tools'));
            if (yes == false) {
                return;
            }
            var dbname = $('#select_dbname').val();
            var tables = get_select_tables();
            var replace_from = $('#replace_from').val().split('\n');
            var replace_to = $('#replace_to').val().split('\n');
            console.log(tables, replace_from, replace_to);
            if (tables.length == 0) {
                alert(__('Select at least one database table!', 'mxp-dev-tools'));
                return;
            }
            if (replace_from.length != replace_to.length) {
                alert(__('Search and replacement counts must match!', 'mxp-dev-tools'));
                return;
            }
            var err = '';
            for (var i = replace_from.length - 1; i >= 0; i--) {
                if (replace_from[i] == replace_to[i]) {
                    err += __('Entry ', 'mxp-dev-tools') + (i + 1) + __(' must have different search and replacement values!\n', 'mxp-dev-tools');
                }
            }
            if (err != '') {
                alert(err);
                return;
            }
            $('#replace_result').html(__('<strong><font color="red">Running. This may take some time if many tables are being modified. Please wait.</font></strong', 'mxp-dev-tools'));
            $('#go_replace').prop('disabled', true);
            var pendingRequests = tables.length * replace_from.length;
            $('.table_result').each(function(i, e) {
                $(e).html('');
            });
            // 從 table 開始拆
            for (var t_index = tables.length - 1; t_index >= 0; t_index--) {
                for (var r_index = replace_from.length - 1; r_index >= 0; r_index--) {
                    var ajax_options = {
                        method: "POST",
                        url: MXP.ajaxurl,
                        cache: false,
                        context: {
                            t_index: t_index,
                            r_index: r_index,
                            table: tables[t_index],
                            replace_from: replace_from[r_index],
                            replace_to: replace_to[r_index],
                            total_replace_count: replace_from.length
                        },
                        error: function(res) {
                            console.log('Error', res);
                            $('#replace_result').html(__('<strong><font color="red">An error occurred during replacement. Check the browser console for details.</font></strong>', 'mxp-dev-tools'));
                            // Button is restored after every queued request completes.
                        },
                        success: function(res) {
                            var _self = this;
                            if (res.success) {
                                console.log(_self, res.data);
                                var str = '';
                                var changed = [];
                                var changed_str = '';
                                for (var i = res.data.report.length - 1; i >= 0; i--) {
                                    changed[i] = [];
                                    var current_report = res.data.report[i];
                                    str += __('Table (', 'mxp-dev-tools') + _self.table + __('), replacement set ', 'mxp-dev-tools') + (_self.r_index + 1) + __(' (', 'mxp-dev-tools') + _self.replace_from + ' -> ' + _self.replace_to + __('): ', 'mxp-dev-tools') + current_report.change + '/' + current_report.rows + __(' records changed. Time: ', 'mxp-dev-tools') + (Math.round((current_report.end - current_report.start) * 100) / 100) + __(' seconds.</br>\n', 'mxp-dev-tools');
                                    var tables = current_report.table_reports;
                                    Object.keys(tables).forEach(function(key) {
                                        $('#' + key).html(__('Table (', 'mxp-dev-tools') + _self.table + __('), replacement set ', 'mxp-dev-tools') + (_self.r_index + 1) + __(' group <font color="red">', 'mxp-dev-tools') + tables[key].change + __(' records changed</font></br>', 'mxp-dev-tools') + $('#' + key).html());
                                        if (tables[key].change > 0 && tables[key].changes.length > 0) {
                                            var show_change = tables[key].changes[0];
                                            console.log(key, show_change);
                                            changed[i].push(__('<strong>Replacement preview (one record)</strong></br>Field:', 'mxp-dev-tools') + show_change.column + __('</br>Before:<pre><code>', 'mxp-dev-tools') + escape(show_change.from) + __('</code></pre></br>After:<pre><code>', 'mxp-dev-tools') + escape(show_change.to) + '</code></pre></br>\n');
                                        }
                                    });
                                    if (changed[i][0] !== undefined) {
                                        changed_str += changed[i][0];
                                    }
                                }
                                str += changed_str;
                                $('#replace_result').html('<font color="red">' + str + '</font>' + $('#replace_result').html());
                                if ($('#' + _self.table).html() == '') {
                                    $('#' + _self.table).html(__('<strong><font color="red">Search and replace cannot be performed on this table.</font></strong>', 'mxp-dev-tools'));
                                }
                            } else {
                                console.log(res.data);
                            }
                        },
                        complete: function() {
                            pendingRequests--;
                            if (pendingRequests === 0) {
                                $('#go_replace').prop('disabled', false);
                            }
                        },
                        data: {
                            'action': 'mxp_ajax_search_replace_db',
                            'nonce': MXP.nonce,
                            'tables': [tables[t_index]],
                            'replace_from': [replace_from[r_index]],
                            'replace_to': [replace_to[r_index]],
                            'dbname': dbname
                        }
                    };
                    $.ajaxQueue.addRequest(ajax_options);
                }
            }
        });
    });
})(jQuery);