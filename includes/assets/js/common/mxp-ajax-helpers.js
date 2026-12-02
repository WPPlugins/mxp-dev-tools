/**
 * MXP Dev Tools - 共用 AJAX 回應處理工具
 * 統一前端對 wp_send_json_success/error 回傳格式的解析。
 */
(function(window) {
    'use strict';
    var __ = window.wp.i18n.__;

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function(ch) {
            return ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            })[ch];
        });
    }

    function setControlDisabled($control, disabled) {
        return $control.prop('disabled', !!disabled);
    }


    window.MxpAjaxHelpers = {
        escapeHtml: escapeHtml,
        setControlDisabled: setControlDisabled,

        /**
         * 格式化錯誤回應為使用者可讀的字串。
         * 支援新格式 {errorCode, errorMessage} 及舊格式 {data: {msg}}。
         *
         * @param {Object} res - jQuery AJAX success callback 的 response 物件
         * @param {string} [context] - 操作上下文描述（用於 console 輸出）
         * @returns {string} 格式化的錯誤訊息
         */
        formatError: function(res, context) {
            var code = (res.data && res.data.errorCode) ? res.data.errorCode : '';
            var msg = '';
            if (res.data && res.data.errorMessage) {
                msg = res.data.errorMessage;
            } else if (res.data && res.data.data && res.data.data.msg) {
                msg = res.data.data.msg;
            } else {
                msg = __('Unknown error', 'mxp-dev-tools');
            }
            // 輸出完整 messages 到 console 方便 debug
            if (res.data && res.data.messages) {
                var label = context ? '[MXP Dev Tools] ' + context + ' - messages:' : __('[MXP Dev Tools] Operation failed - messages:', 'mxp-dev-tools');
                console.warn(label, res.data.messages);
            }
            return code ? '[' + code + '] ' + msg : msg;
        },

        formatErrorHtml: function(res, context) {
            return escapeHtml(this.formatError(res, context));
        },


        /**
         * 格式化成功回應 HTML，包含可選的 warning 提示。
         *
         * @param {Object} res - jQuery AJAX success callback 的 response 物件
         * @param {string} defaultMsg - 預設成功訊息
         * @param {string} [context] - 操作上下文描述（用於 console 輸出）
         * @returns {string} 格式化的 HTML 字串
         */
        formatSuccess: function(res, defaultMsg, context) {
            var html = '<font color="blue">' + escapeHtml(defaultMsg) + '</font>';
            if (res.data && res.data.warning) {
                html += '<br/><font color="orange" style="font-size:12px;">' + escapeHtml('\u26a0 ' + res.data.warning) + '</font>';
                var label = context ? '[MXP Dev Tools] ' + context + __(' - warnings:', 'mxp-dev-tools') : __('[MXP Dev Tools] Completed with warnings:', 'mxp-dev-tools');
                console.warn(label, res.data.warning);
                if (res.data.messages) {
                    console.info(__('[MXP Dev Tools] Full messages:', 'mxp-dev-tools'), res.data.messages);
                }
            }
            return html;
        }
    };
})(window);
