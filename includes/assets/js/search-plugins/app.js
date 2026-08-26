document.mxp_install_plugins = MXP.install_plugins;
jQuery(document).ready(function() {
    jQuery('#search_iframe').html('<iframe id="mxp-plugins-search" src="https://live.mxp.tw/wp-plugins/" width="1200" height="768"></iframe>');
    jQuery('#mxp-plugins-search').load(function() {
        document.getElementById('mxp-plugins-search').contentWindow.postMessage({
            key: 'mxp_dev_tools',
            value: MXP.install_plugins
        }, 'https://live.mxp.tw');
    });
});
var eventMethod = window.addEventListener ? "addEventListener" : "attachEvent";
var eventer = window[eventMethod];
var messageEvent = eventMethod === "attachEvent" ? "onmessage" : "message";
eventer(messageEvent, function(e) {
    if (e.origin !== 'https://live.mxp.tw' || !e.data || typeof e.data !== 'object') {
        return;
    }
    if (e.data.slug !== undefined) {
        if (document.mxp_install_plugins.includes(e.data.slug)) {
            alert('已安裝過此外掛。');
            return;
        }
        var active = 0;
        if (confirm('安裝後是否直接啟用？')) {
            active = 1;
        }
        var data = {
            "action": "mxp_install_plugin_from_url",
            "nonce": MXP.nonce,
            "dlink": e.data.download_link,
            "slug": e.data.slug,
            "name": e.data.name,
            "active": active
        };
        if (document.mxp_install_lock == 1) {
            alert('外掛安裝中，請稍候！');
            return;
        }
        document.mxp_install_lock = 1;
        jQuery.post(MXP.ajaxurl, data, function(res) {
            console.log('[MXP Dev Tools] install_plugin_from_url response:', res);
            document.mxp_install_lock = 0;
            if (res.success !== undefined && res.success == true) {
                document.mxp_install_plugins.push(e.data.slug);
                document.getElementById('mxp-plugins-search').contentWindow.postMessage({
                    key: 'mxp_dev_tools',
                    value: MXP.install_plugins
                }, 'https://live.mxp.tw');
                document.getElementById('mxp-plugins-search').contentWindow.postMessage({
                    key: 'install_successfully',
                    value: e.data.slug
                }, 'https://live.mxp.tw');
                var successMsg = '安裝成功！';
                if (res.data && res.data.warning) {
                    successMsg += '\n\n⚠ 附帶警告：' + res.data.warning;
                    console.warn('[MXP Dev Tools] 安裝成功但有警告:', res.data.warning);
                }
                alert(successMsg);
            } else if (res.success == false) {
                var errorDetail = window.MxpAjaxHelpers.formatError(res, '外掛安裝失敗');
                alert('安裝失敗：\n\n' + errorDetail);
                document.getElementById('mxp-plugins-search').contentWindow.postMessage({
                    key: 'active_button',
                    value: e.data.slug
                }, 'https://live.mxp.tw');
            }
        });
    }
});
