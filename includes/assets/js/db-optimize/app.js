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
    var search_op = [];
    $(document).ready(function() {
        $('.autoload_off_btn').click(function() {
            var yes = confirm(__('Warning! This will modify the database and cannot be undone. Make sure you have a backup before proceeding!', 'mxp-dev-tools'));
            if (yes == false) {
                return;
            }
            var self = $(this);
            var data = {
                'action': 'mxp_ajax_set_autoload_no',
                'nonce': MXP.nonce,
                'name': self.data('option_name'),
            };
            $.post(MXP.ajaxurl, data, function(res) {
                if (res.success) {
                    console.log(res.data);
                    self.text(__('Cancelled', 'mxp-dev-tools'));
                    self.prop('disabled', true);
                }
            });
        });
        $('#go_clean_orphan_postmeta').click(function() {
            var yes = confirm(__('Warning! This will modify the database and cannot be undone. Make sure you have a backup before proceeding!', 'mxp-dev-tools'));
            if (yes == false) {
                return;
            }
            var data = {
                'action': 'mxp_ajax_clean_orphan',
                'nonce': MXP.nonce,
                'type': 'post',
            };
            $.post(MXP.ajaxurl, data, function(res) {
                if (res.success) {
                    console.log(res.data);
                    $('#go_clean_orphan_postmeta').text(__('Cleanup complete!', 'mxp-dev-tools'));
                    $('#go_clean_orphan_postmeta').prop('disabled', true);
                }
            });
        });
        $('#go_clean_orphan_commentmeta').click(function() {
            var yes = confirm(__('Warning! This will modify the database and cannot be undone. Make sure you have a backup before proceeding!', 'mxp-dev-tools'));
            if (yes == false) {
                return;
            }
            var data = {
                'action': 'mxp_ajax_clean_orphan',
                'nonce': MXP.nonce,
                'type': 'comment',
            };
            $.post(MXP.ajaxurl, data, function(res) {
                if (res.success) {
                    console.log(res.data);
                    $('#go_clean_orphan_commentmeta').text(__('Cleanup complete!', 'mxp-dev-tools'));
                    $('#go_clean_orphan_commentmeta').prop('disabled', true);
                }
            });
        });
        $('#go_reset_user_metabox').click(function() {
            var yes = confirm(__('Warning! This will modify the database and cannot be undone. Make sure you have a backup before proceeding!', 'mxp-dev-tools'));
            if (yes == false) {
                return;
            }
            var data = {
                'action': 'mxp_ajax_reset_user_metabox',
                'nonce': MXP.nonce,
            };
            $.post(MXP.ajaxurl, data, function(res) {
                if (res.success) {
                    console.log(res.data);
                    $('#go_reset_user_metabox').text(__('Cleanup complete!', 'mxp-dev-tools'));
                    $('#go_reset_user_metabox').prop('disabled', true);
                }
            });
        });
        $('#go_clean_options').click(function() {
            var yes = confirm(__('Warning! This will modify the database. Make sure you have a backup before proceeding!\nThis removes settings left by unused plugins and themes.\nIf you no longer use a plugin or theme, deactivate and delete it to speed up the cleanup scan.', 'mxp-dev-tools'));
            if (yes == false) {
                return;
            }
            $(this).text(__('Processing! Please wait and do not refresh this page!', 'mxp-dev-tools'));
            var step = $('#go_clean_options').data('step');
            $('#go_clean_options').prop('disabled', true);
            if (step == 1) {
                var data = {
                    'action': 'mxp_ajax_db_optimize',
                    'nonce': MXP.nonce,
                    'step': step,
                };
                $.post(MXP.ajaxurl, data, function(res) {
                    if (res.success) {
                        console.log(res.data);
                        var str = __('<table><thead><tr><th colspan="3">Fields to clean. Order: 1. Delete 2. Force delete </th></tr></thead><tbody>', 'mxp-dev-tools');
                        str += __('<tr><td><input type="checkbox" id="del_all" name="del_all" checked><label for="del_all">Delete all</label> | <input type="checkbox" id="force_all" name="force_all" ><label for="force_all">Force delete all</label></td><td><span id="res_">Global options</span></td></tr>', 'mxp-dev-tools');
                        if (res.data !== undefined && res.data.length > 0) {
                            for (var i = 0; i < res.data.length; i++) {
                                // str += '<span id="res_' + res.data[i].replaceAll('/', '_').replaceAll('.','_') + '">' + res.data[i] + '</span></br>';
                                str += '<tr><td><input type="checkbox" class="del_chk" id="del_' + res.data[i] + '" name="del_' + res.data[i] + '" checked><label for="del_' + res.data[i] + __('">Delete field</label> | <input type="checkbox" class="force_chk" id="force_', 'mxp-dev-tools') + res.data[i] + '" name="force_' + res.data[i] + '" ><label for="force_' + res.data[i] + __('">Force delete</label></td><td><span id="res_', 'mxp-dev-tools') + res.data[i] + '">' + res.data[i] + '</span></td></tr>';
                            }
                            str += '</tbody></table>';
                        }
                        if (str != '') {
                            search_op = res.data;
                            $('#go_clean_options_result').html('</br>' + str);
                            $('#del_all').click(function() {
                                var checkBoxes = $("input.del_chk");
                                checkBoxes.prop("checked", !checkBoxes.prop("checked"));
                            });
                            $('#force_all').click(function() {
                                var checkBoxes = $("input.force_chk");
                                checkBoxes.prop("checked", !checkBoxes.prop("checked"));
                            });
                            $('#go_clean_options').data('step', 2);
                            $('#go_clean_options').text(__('Clean Up Now', 'mxp-dev-tools'));
                        } else {
                            $('#go_clean_options_result').html(__('Great! The system is clean.', 'mxp-dev-tools'));
                        }
                    } else {
                        console.log(res.data);
                    }
                    $('#go_clean_options').prop('disabled', false);
                });
            }
            if (step == 2) {
                // for (var i = search_op.length - 1; i >= 0; i--) {
                for (var i = 0; i < search_op.length; i++) {
                    var del = $('#del_' + $.escapeSelector(search_op[i])).is(":checked");
                    var force = $('#force_' + $.escapeSelector(search_op[i])).is(":checked");
                    if (del) {
                        var tmp = [];
                        tmp.push(search_op[i]);
                        var ajax_options = {
                            method: "POST",
                            url: MXP.ajaxurl,
                            cache: false,
                            context: { option_names: tmp },
                            error: function(jqXHR, textStatus, errorThrown) {
                                console.log('Error', textStatus, errorThrown);
                                for (var j = 0; j < this.option_names.length; j++) {
                                    $('#res_' + $.escapeSelector(this.option_names[j])).html(this.option_names[j] + __('<font color="red"> » Operation failed (', 'mxp-dev-tools') + textStatus + __('). Please try again later.</font>', 'mxp-dev-tools'));
                                }
                            },
                            success: function(res) {
                                if (res.success) {
                                    console.log('success', res.data);
                                    if (res.data !== undefined && res.data.length > 0) {
                                        for (var i = 0; i < res.data.length; i++) {
                                            var force = $('#force_' + $.escapeSelector(res.data[i])).is(":checked");
                                            var action = force == true ? __('Forced', 'mxp-dev-tools') : __('Attempted', 'mxp-dev-tools');
                                            $('#res_' + $.escapeSelector(res.data[i])).html('<del>' + res.data[i] + __('</del><font color="red"> » ', 'mxp-dev-tools') + action + __(' cleanup complete!</font>', 'mxp-dev-tools'));
                                        }
                                    } else {
                                        var el_id = this.option_names[0];
                                        $('#res_' + $.escapeSelector(el_id)).html('<del>' + el_id + __('</del><font color="blue"> » Active parameter; not removed.</font>', 'mxp-dev-tools'));
                                    }
                                }
                            },
                            data: {
                                'action': 'mxp_ajax_db_optimize',
                                'nonce': MXP.nonce,
                                'step': step,
                                'force': force == true ? '1' : '0',
                                'search_op': tmp
                            }
                        };
                        $.ajaxQueue.addRequest(ajax_options);
                        $('#res_' + $.escapeSelector(search_op[i])).html(search_op[i] + __('<font color="blue"> (<strong>Processing! Please wait and do not refresh this page!</strong>)</font>', 'mxp-dev-tools'));
                    } else {
                        $('#res_' + $.escapeSelector(search_op[i])).html(search_op[i] + __('<font color="orange"> (<strong>Skipped for this operation!</strong>)</font>', 'mxp-dev-tools'));
                    }
                }
                $.ajaxQueue.run();
                $('#go_clean_options').text(__('Cleaning... Do not refresh the page.', 'mxp-dev-tools'));
                // $('#go_clean_options').prop('disabled', false);
            }
        });
        $('#go_clean_postmeta').click(function() {
            var yes = confirm(__('Warning! This will modify the database. Make sure you have a backup before proceeding!\nThis removes duplicate meta_key records from the _postmeta table.', 'mxp-dev-tools'));
            if (yes == false) {
                return;
            }
            $(this).text(__('Processing! Please wait and do not refresh this page!', 'mxp-dev-tools'));
            var step = $('#go_clean_postmeta').data('step');
            $('#go_clean_postmeta').prop('disabled', true);
            if (step == 1) {
                var data = {
                    'action': 'mxp_ajax_db_optimize_postmeta',
                    'nonce': MXP.nonce,
                    'step': step,
                };
                $.post(MXP.ajaxurl, data, function(res) {
                    if (res.success) {
                        console.log(res.data);
                        var str = '';
                        if (res.data !== undefined && res.data.length > 0) {
                            str = __('<table><thead><tr><th colspan="4">Remove duplicate Post Meta records. The older record is removed by default.</th></tr></thead><tbody>', 'mxp-dev-tools');
                            str += __('<tr><td><input type="checkbox" id="del_all_postmeta" name="del_all_postmeta" checked><label for="del_all_postmeta">Delete all / Meta ID</label></td><td>Post ID</td><td>Meta Key</td><td>Meta Value</td></tr>', 'mxp-dev-tools');
                            for (var i = 0; i < res.data.length; i++) {
                                str += '<tr><td><input type="checkbox" class="del_postmeta_id_chk" id="del_meta_id_' + res.data[i].meta_id + '" value="' + res.data[i].meta_id + '" checked>' + res.data[i].meta_id + '</td><td>' + res.data[i].post_id + '</td><td>' + res.data[i].meta_key + '</td><td>' + res.data[i].meta_value + '<span id="res_postmeta_' + res.data[i].meta_id + '"></span></td></tr>';
                            }
                            str += '</tbody></table>';
                        }
                        if (str != '') {
                            $('#go_clean_postmeta_result').html('</br>' + str);
                            $('#del_all_postmeta').click(function() {
                                var checkBoxes = $("input.del_postmeta_id_chk");
                                checkBoxes.prop("checked", !checkBoxes.prop("checked"));
                            });
                            $('#go_clean_postmeta').data('step', 2);
                            $('#go_clean_postmeta').text(__('Delete Selected Items', 'mxp-dev-tools'));
                            $('#go_clean_postmeta').prop('disabled', false);
                        } else {
                            $('#go_clean_postmeta').text(__('No Records to Clean', 'mxp-dev-tools'));
                            $('#go_clean_postmeta').prop('disabled', true);
                        }
                    } else {
                        console.log(res.data);
                        $('#go_clean_postmeta').prop('disabled', false);
                    }
                });
            }
            if (step == 2) {
                var meta_ids = [];
                $('input.del_postmeta_id_chk:checked').each(function() {
                    meta_ids.push($(this).val());
                });
                console.log(meta_ids);
                for (var i = 0; i < meta_ids.length; i++) {
                    var del = $('#del_meta_id_' + meta_ids[i]).is(":checked");
                    if (del) {
                        var tmp = [];
                        tmp.push(meta_ids[i]);
                        var ajax_options = {
                            method: "POST",
                            url: MXP.ajaxurl,
                            cache: false,
                            context: { meta_ids: tmp, prefix: 'postmeta' },
                            error: function(jqXHR, textStatus, errorThrown) {
                                console.log('Error', textStatus, errorThrown);
                                for (var j = 0; j < this.meta_ids.length; j++) {
                                    $('#res_postmeta_' + $.escapeSelector(this.meta_ids[j])).html(__('<font color="red"> » Operation failed (', 'mxp-dev-tools') + textStatus + __(')</font>', 'mxp-dev-tools'));
                                }
                            },
                            success: function(res) {
                                if (res.success) {
                                    console.log('success', res.data);
                                    if (res.data !== undefined && res.data.length > 0) {
                                        for (var i = 0; i < res.data.length; i++) {
                                            $('#res_postmeta_' + $.escapeSelector(res.data[i])).html(__('<font color="red"> » Removed!</font>', 'mxp-dev-tools'));
                                        }
                                    }
                                }
                            },
                            data: {
                                'action': 'mxp_ajax_db_optimize_postmeta',
                                'nonce': MXP.nonce,
                                'step': step,
                                'meta_ids': tmp
                            }
                        };
                        $.ajaxQueue.addRequest(ajax_options);
                        $('#res_postmeta_' + $.escapeSelector(meta_ids[i])).html(meta_ids[i] + __('<font color="blue"> (<strong>Processing! Please wait and do not refresh this page!</strong>)</font>', 'mxp-dev-tools'));
                    } else {
                        $('#res_postmeta_' + $.escapeSelector(meta_ids[i])).html(meta_ids[i] + __('<font color="orange"> (<strong>Skipped for this operation!</strong>)</font>', 'mxp-dev-tools'));
                    }
                }
                $.ajaxQueue.run();
                $('#go_clean_postmeta').text(__('Cleaning... Do not refresh the page.', 'mxp-dev-tools'));
            }
        });
        $('#go_clean_usermeta').click(function() {
            var yes = confirm(__('Warning! This will modify the database. Make sure you have a backup before proceeding!\nThis removes duplicate meta_key records from the _usermeta table.', 'mxp-dev-tools'));
            if (yes == false) {
                return;
            }
            $(this).text(__('Processing! Please wait and do not refresh this page!', 'mxp-dev-tools'));
            var step = $('#go_clean_usermeta').data('step');
            $('#go_clean_usermeta').prop('disabled', true);
            if (step == 1) {
                var data = {
                    'action': 'mxp_ajax_db_optimize_usermeta',
                    'nonce': MXP.nonce,
                    'step': step,
                };
                $.post(MXP.ajaxurl, data, function(res) {
                    if (res.success) {
                        console.log(res.data);
                        var str = '';
                        if (res.data !== undefined && res.data.length > 0) {
                            str = __('<table><thead><tr><th colspan="4">Remove duplicate User Meta records. The older record is removed by default.</th></tr></thead><tbody>', 'mxp-dev-tools');
                            str += __('<tr><td><input type="checkbox" id="del_all_usermeta" name="del_all_usermeta" checked><label for="del_all_usermeta">Delete all / Meta ID</label></td><td>User ID</td><td>Meta Key</td><td>Meta Value</td></tr>', 'mxp-dev-tools');
                            for (var i = 0; i < res.data.length; i++) {
                                str += '<tr><td><input type="checkbox" class="del_usermeta_id_chk" id="del_meta_id_' + res.data[i].umeta_id + '" value="' + res.data[i].umeta_id + '" checked>' + res.data[i].umeta_id + '</td><td>' + res.data[i].user_id + '</td><td>' + res.data[i].meta_key + '</td><td>' + res.data[i].meta_value + '<span id="res_usermeta_' + res.data[i].umeta_id + '"></span></td></tr>';
                            }
                            str += '</tbody></table>';
                        }
                        if (str != '') {
                            $('#go_clean_usermeta_result').html('</br>' + str);
                            $('#del_all_usermeta').click(function() {
                                var checkBoxes = $("input.del_usermeta_id_chk");
                                checkBoxes.prop("checked", !checkBoxes.prop("checked"));
                            });
                            $('#go_clean_usermeta').data('step', 2);
                            $('#go_clean_usermeta').text(__('Delete Selected Items', 'mxp-dev-tools'));
                            $('#go_clean_usermeta').prop('disabled', false);
                        } else {
                            $('#go_clean_usermeta').text(__('No Records to Clean', 'mxp-dev-tools'));
                            $('#go_clean_usermeta').prop('disabled', true);
                        }
                    } else {
                        console.log(res.data);
                        $('#go_clean_usermeta').prop('disabled', false);
                    }
                });
            }
            if (step == 2) {
                var meta_ids = [];
                $('input.del_usermeta_id_chk:checked').each(function() {
                    meta_ids.push($(this).val());
                });
                console.log(meta_ids);
                for (var i = 0; i < meta_ids.length; i++) {
                    var del = $('#del_meta_id_' + meta_ids[i]).is(":checked");
                    if (del) {
                        var tmp = [];
                        tmp.push(meta_ids[i]);
                        var ajax_options = {
                            method: "POST",
                            url: MXP.ajaxurl,
                            cache: false,
                            context: { meta_ids: tmp, prefix: 'usermeta' },
                            error: function(jqXHR, textStatus, errorThrown) {
                                console.log('Error', textStatus, errorThrown);
                                for (var j = 0; j < this.meta_ids.length; j++) {
                                    $('#res_usermeta_' + $.escapeSelector(this.meta_ids[j])).html(__('<font color="red"> » Operation failed (', 'mxp-dev-tools') + textStatus + __(')</font>', 'mxp-dev-tools'));
                                }
                            },
                            success: function(res) {
                                if (res.success) {
                                    console.log('success', res.data);
                                    if (res.data !== undefined && res.data.length > 0) {
                                        for (var i = 0; i < res.data.length; i++) {
                                            $('#res_usermeta_' + $.escapeSelector(res.data[i])).html(__('<font color="red"> » Removed!</font>', 'mxp-dev-tools'));
                                        }
                                    }
                                }
                            },
                            data: {
                                'action': 'mxp_ajax_db_optimize_usermeta',
                                'nonce': MXP.nonce,
                                'step': step,
                                'meta_ids': tmp
                            }
                        };
                        $.ajaxQueue.addRequest(ajax_options);
                        $('#res_usermeta_' + $.escapeSelector(meta_ids[i])).html(meta_ids[i] + __('<font color="blue"> (<strong>Processing! Please wait and do not refresh this page!</strong>)</font>', 'mxp-dev-tools'));
                    } else {
                        $('#res_usermeta_' + $.escapeSelector(meta_ids[i])).html(meta_ids[i] + __('<font color="orange"> (<strong>Skipped for this operation!</strong>)</font>', 'mxp-dev-tools'));
                    }
                }
                $.ajaxQueue.run();
                $('#go_clean_usermeta').text(__('Cleaning... Do not refresh the page.', 'mxp-dev-tools'));
            }
        });
        $('#go_reset_wp').click(function() {
            var yes = confirm(__('Are you sure you want to erase all site content and rebuild the site?', 'mxp-dev-tools'));
            if (yes == false) {
                return;
            }
            $('#go_reset_wp').text(__('Resetting the site... Please wait and do not leave this page!', 'mxp-dev-tools'));
            $('#go_reset_wp').prop('disabled', true);
            var del_uploads = confirm(__('Delete the uploads directory?', 'mxp-dev-tools'));
            var clean_all_tables = confirm(__('Delete other tables not built into WordPress?', 'mxp-dev-tools'));
            var keep_options_reset = confirm(__('Keep the site settings?', 'mxp-dev-tools'));
            var password = prompt(__('Enter a new administrator password. (Leave blank to use the current user\'s password.)', 'mxp-dev-tools'), "");
            var domain = prompt(__('Final confirmation: enter this site\'s domain name ', 'mxp-dev-tools') + window.location.hostname, "");
            if (domain != window.location.hostname) {
                alert(__('Domain mismatch. Operation aborted.', 'mxp-dev-tools'));
                $('#go_reset_wp').prop('disabled', false);
                return;
            }
            var data = {
                'action': 'mxp_ajax_reset_wp',
                'nonce': MXP.nonce,
                'del_uploads': del_uploads == true ? '1' : '0',
                'clean_all_tables': clean_all_tables == true ? '1' : '0',
                'keep_options_reset': keep_options_reset == true ? '1' : '0',
                'password': password
            };
            $.post(MXP.ajaxurl, data, function(res) {
                if (res.success) {
                    console.log(res.data);
                    if (res.data.password != '') {
                        var newpassword = prompt(__('Site reset successful! Copy the new password below, then confirm to go to the login page.', 'mxp-dev-tools'), res.data.password);
                    } else {
                        alert(__('Site reset successful! You will now be redirected to the login page. Use your existing password to log in.', 'mxp-dev-tools'));
                    }
                    location.href = res.data.url + '/wp-admin/';
                } else {
                    console.log(res.data);
                    alert(__('Site reset failed!', 'mxp-dev-tools'))
                }
                $('#go_reset_wp').prop('disabled', false);
            });
        });
        var mysqldump_step = 1;
        var dump_dbname = '';
        var dump_file_name = '';
        var dump_file_path = '';
        $('.mxp_mysqldump').click(function() {
            mysqldump_step = parseInt($(this).data('step'));
            if (MXP.mysqldump_process.length != 0 && mysqldump_step == 1) {
                if (confirm(__('A database package is being created in the background. Continuing will interrupt the previous operation. Proceed?', 'mxp-dev-tools')) == false) {
                    return;
                }
            }
            var self = this;
            if ($(this).data('database') == '') {
                alert(__('No database selected for export!', 'mxp-dev-tools'));
                return;
            } else {
                dump_dbname = $(this).data('database');
            }
            $('.mxp_mysqldump').prop('disabled', true);
            if (mysqldump_step == 1) {
                var ajax_options = {
                    method: "POST",
                    dataType: "json",
                    url: MXP.ajaxurl,
                    cache: false,
                    error: function(res) {
                        console.log('Error', res);
                    },
                    success: function(res) {
                        if (res.success) {
                            console.log('success', res.msg);
                            dump_file_name = res.data['dump_file_name'];
                            dump_file_path = res.data['dump_file_path'];
                            $(self).text(__('Exporting and creating the package in the background!', 'mxp-dev-tools'));
                            mysqldump_step += 1;
                            $(self).data('step', mysqldump_step);
                            $(self).data('dump_file_name', dump_file_name);
                            $(self).data('dump_file_path', dump_file_path);
                            $(self).prop('disabled', false);
                            $(self).trigger('click');
                        } else {
                            console.log('success', res);
                            $(self).text(res.msg);
                        }
                    },
                    data: {
                        'action': 'mxp_ajax_mysqldump_large',
                        'database': dump_dbname,
                        'step': 1,
                        'nonce': MXP.nonce,
                    }
                };
                $.ajaxQueue.addRequest(ajax_options);
            }
            if (mysqldump_step == 2) {
                dump_file_name = $(self).data('dump_file_name');
                dump_file_path = $(self).data('dump_file_path');
                var ajax_options = {
                    method: "POST",
                    dataType: "json",
                    url: MXP.ajaxurl,
                    cache: false,
                    timeout: 30000,
                    error: function(res) {
                        console.log('Error', res);
                        $(self).prop('disabled', false);
                        $(self).trigger('click');
                    },
                    success: function(res) {
                        if (res.success) {
                            console.log('success', res.msg);
                            $(self).text(__('Downloading! ( ', 'mxp-dev-tools') + res.data['filesize'] + ' MB)');
                            location.href = res.data['download_link'];
                        } else {
                            console.log('success', res);
                            $(self).text(res.msg + '(' + res.data.progress + ')');
                            $(self).prop('disabled', false);
                            $(self).trigger('click');
                        }
                    },
                    data: {
                        'action': 'mxp_ajax_mysqldump_large',
                        'database': dump_dbname,
                        'dump_file_name': dump_file_name,
                        'dump_file_path': dump_file_path,
                        'step': 2,
                        'nonce': MXP.nonce,
                    }
                };
                $.ajaxQueue.addRequest(ajax_options);
            }
        });
        var wait_lock = 0;
        var batch_break = 0; //還沒處理被中斷的情況
        var batch_list = [];
        var zip_file_name = '';
        var zip_file_path = '';
        $('.pack_wp_content_batch_mode').click(function() {
            if (MXP.background_process != '0' && wait_lock == 0) {
                if (confirm(__('A package is being created in the background. Continuing will interrupt the previous operation. Proceed?', 'mxp-dev-tools')) == false) {
                    return;
                }
            }
            $('.cleanup_mxpdev').prop('disabled', true);
            var self = this;
            $('button').prop('disabled', true);
            $(self).text(__('Preparing...', 'mxp-dev-tools'));
            if (wait_lock == 0) {
                var ajax_options = {
                    method: "POST",
                    dataType: "json",
                    url: MXP.ajaxurl,
                    cache: false,
                    error: function(res) {
                        console.log('Error', res);
                    },
                    success: function(res) {
                        if (res.success) {
                            console.log('success', res.msg);
                            wait_lock += 1;
                            $(self).prop('disabled', false);
                            $(self).trigger('click');
                        } else {
                            console.log('error', res);
                            $(self).text(res.msg);
                        }
                    },
                    data: {
                        'action': 'mxp_background_pack_batch_mode',
                        'step': 0,
                        'nonce': $(this).data('nonce'),
                        'path': $(this).data('path'),
                        'type': 'folder',
                        'context': 'wp-content',
                        'exclude_path': $(this).data('exclude_path')
                    }
                };
                $.ajaxQueue.addRequest(ajax_options);
            }
            if (wait_lock == 1) {
                var ajax_options = {
                    method: "POST",
                    dataType: "json",
                    url: MXP.ajaxurl,
                    cache: false,
                    error: function(res) {
                        console.log('Error', res);
                    },
                    success: function(res) {
                        if (res.success) {
                            console.log('success', res.msg);
                            wait_lock += 1;
                            batch_list = res.data['option_keys'];
                            console.log(batch_list);
                            zip_file_name = res.data['zip_file_name'];
                            zip_file_path = res.data['zip_file_path'];
                            $(self).text(__('Ready. Click to create the package.', 'mxp-dev-tools'));
                            $(self).prop('disabled', false);
                            $(self).trigger('click');
                        } else {
                            console.log('error', res);
                            $(self).text(res.msg);
                            $(self).prop('disabled', false);
                            $(self).trigger('click');
                        }
                    },
                    data: {
                        'action': 'mxp_background_pack_batch_mode',
                        'step': 1,
                        'nonce': $(this).data('nonce'),
                        'path': $(this).data('path'),
                        'type': 'folder',
                        'context': 'wp-content',
                        'exclude_path': $(this).data('exclude_path')
                    }
                };
                $.ajaxQueue.addRequest(ajax_options);
            }
            if (wait_lock == 2) {
                for (var i = 0; i < batch_list.length; i++) {
                    if (batch_list[i]) {
                        option_key = batch_list[i];
                    }
                    var ajax_options = {
                        method: "POST",
                        dataType: "json",
                        url: MXP.ajaxurl,
                        cache: false,
                        error: function(res) {
                            console.log('Error', res);
                        },
                        success: function(res) {
                            if (res.success) {
                                console.log('success', res.msg);
                                if (res.data[0] == res.data[1]) {
                                    $(self).prop('disabled', false);
                                    $(self).text(__('Click to Download', 'mxp-dev-tools'));
                                    wait_lock += 1;
                                    $(self).trigger('click');
                                } else {
                                    $(self).prop('disabled', true);
                                    $(self).text(__('Compression progress: ', 'mxp-dev-tools') + Math.round((res.data[0] / res.data[1]) * 100) + __('% (Do not close this page)', 'mxp-dev-tools'));
                                }
                            } else {
                                console.log('success', res);
                                $(self).text(res.msg);
                            }
                        },
                        data: {
                            'action': 'mxp_background_pack_batch_mode',
                            'step': 2,
                            'zip_file_name': zip_file_name,
                            'zip_file_path': zip_file_path,
                            'option_key': option_key,
                            'nonce': $(this).data('nonce'),
                            'path': $(this).data('path'),
                            'type': 'folder',
                            'context': 'wp-content',
                            'exclude_path': $(this).data('exclude_path')
                        }
                    };
                    $.ajaxQueue.addRequest(ajax_options);
                }
            }
            if (wait_lock == 3) {
                var ajax_options = {
                    method: "POST",
                    dataType: "json",
                    url: MXP.ajaxurl,
                    cache: false,
                    error: function(res) {
                        console.log('Error', res);
                    },
                    success: function(res) {
                        console.log('Success', res);
                        $(self).text(__('Downloading! ( ', 'mxp-dev-tools') + res.data['filesize'] + ' MB)');
                        location.href = res.data['download_link'];
                    },
                    data: {
                        'action': 'mxp_background_pack_batch_mode',
                        'step': 3,
                        'zip_file_name': zip_file_name,
                        'zip_file_path': zip_file_path,
                        'nonce': $(this).data('nonce'),
                        'path': $(this).data('path'),
                        'type': 'folder',
                        'context': 'wp-content',
                        'exclude_path': $(this).data('exclude_path')
                    }
                };
                $.ajaxQueue.addRequest(ajax_options);
            }
        });
        $('.pack_wp_content').click(function() {
            if (MXP.background_process != '0' && wait_lock == 0) {
                if (confirm(__('A package is being created in the background. Continuing will interrupt the previous operation. Proceed?', 'mxp-dev-tools')) == false) {
                    return;
                }
            }
            $('.cleanup_mxpdev').prop('disabled', true);
            var self = this;
            $('button').prop('disabled', true);
            $(self).text(__('Preparing...', 'mxp-dev-tools'));
            if (wait_lock == 0) {
                var ajax_options = {
                    method: "POST",
                    dataType: "json",
                    url: MXP.ajaxurl,
                    cache: false,
                    error: function(res) {
                        console.log('Error', res);
                    },
                    success: function(res) {
                        if (res.success) {
                            console.log('success', res.msg);
                            wait_lock += 1;
                            $(self).prop('disabled', false);
                            $(self).trigger('click');
                        } else {
                            console.log('error', res);
                            $(self).text(res.msg);
                        }
                    },
                    data: {
                        'action': 'mxp_background_pack',
                        'step': 0,
                        'nonce': $(this).data('nonce'),
                        'path': $(this).data('path'),
                        'type': 'folder',
                        'context': 'wp-content',
                        'exclude_path': $(this).data('exclude_path')
                    }
                };
                $.ajaxQueue.addRequest(ajax_options);
            }
            if (wait_lock == 1) {
                var ajax_options = {
                    method: "POST",
                    dataType: "json",
                    url: MXP.ajaxurl,
                    cache: false,
                    error: function(res) {
                        console.log('Error', res);
                    },
                    success: function(res) {
                        if (res.success) {
                            wait_lock += 1; //離開當前這步驟狀態
                            if (res.data.status == 'download') {
                                $(self).text(__('Downloading! ( ', 'mxp-dev-tools') + res.data['filesize'] + ' MB)');
                                location.href = res.data['download_link'];
                            } else {
                                $(self).text(res.msg);
                            }
                            // $(self).prop('disabled', false);
                            // $(self).trigger('click');
                        } else {
                            console.log('error', res);
                            $(self).prop('disabled', false);
                            $(self).trigger('click');
                            if (res.data.status == 'addfile') {
                                var files = res.data.file_paths === undefined ? [] : res.data.file_paths;
                                for (var i = files.length - 1; i >= 0; i--) {
                                    var item = files[i][1] === undefined ? '...' : files[i][1];
                                    console.log(__('Creating package', 'mxp-dev-tools'), item);
                                    $(self).text(__('Creating package (', 'mxp-dev-tools') + item + ')');
                                }
                            } else if (res.data.status == 'finish') {
                                const now = new Date();
                                const currentMinute = String(now.getMinutes()).padStart(2, '0');
                                const currentSecond = String(now.getSeconds()).padStart(2, '0');
                                const currentHour = String(now.getHours()).padStart(2, '0');
                                const period = now.getHours() >= 12 ? 'PM' : 'AM';
                                $(self).text('(' + currentHour + ':' + currentMinute + ':' + currentSecond + ' ' + period + __(') Preparing download link...', 'mxp-dev-tools'));
                            } else {
                                $(self).text(res.msg);
                            }
                        }
                    },
                    data: {
                        'action': 'mxp_background_pack',
                        'step': 1,
                        'nonce': $(this).data('nonce'),
                        'path': $(this).data('path'),
                        'type': 'folder',
                        'context': 'wp-content',
                        'exclude_path': $(this).data('exclude_path')
                    }
                };
                $.ajaxQueue.addRequest(ajax_options);
            }
        });
        $('.cleanup_mxpdev').click(function() {
            if (MXP.background_process != '0') {
                if (confirm(__('A package is being created in the background. Continuing will interrupt all operations. Proceed?', 'mxp-dev-tools')) == false) {
                    return;
                }
            }
            var self = this;
            $(self).prop('disabled', true);
            var ajax_options = {
                method: "POST",
                dataType: "json",
                url: MXP.ajaxurl,
                cache: false,
                error: function(res) {
                    console.log('Error', res);
                },
                success: function(res) {
                    console.log('Success', res);
                    if (res.success) {
                        $(self).text(res.msg);
                    } else {
                        $(self).text(res.msg);
                        $(self).prop('disabled', false);
                    }
                },
                data: {
                    'action': 'mxp_ajax_clean_mxpdev',
                    'nonce': MXP.nonce,
                }
            };
            $.ajaxQueue.addRequest(ajax_options);
        });
    });
})(jQuery);