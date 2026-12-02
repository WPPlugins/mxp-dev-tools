(function($, window, document) {
    'use strict';
    var __ = window.wp.i18n.__;

    var CHANNEL = 'mxp-dev-tools/plugin-installer';
    var VERSION = 1;
    var SERVICE_ORIGIN = 'https://live.mxp.tw';
    var config = window.MxpSearchPlugins;
    var installPlugins = config.install_plugins;
    var installRequest = null;
    var legacyRequestSequence = 0;
    var completedRequests = Object.create(null);
    var completedRequestIds = [];

    function iframeWindow() {
        var iframe = document.getElementById('mxp-plugins-search');
        return iframe ? iframe.contentWindow : null;
    }

    function postToIframe(message) {
        var target = iframeWindow();
        if (target) {
            target.postMessage(message, SERVICE_ORIGIN);
        }
    }

    function sendMessage(type, requestId, payload) {
        postToIframe({
            channel: CHANNEL,
            version: VERSION,
            type: type,
            requestId: requestId || null,
            payload: payload || {}
        });
    }

    function sendLegacyMessage(key, value) {
        postToIframe({ key: key, value: value });
    }

    function sendState() {
        sendMessage('state', null, { installedSlugs: installPlugins });
        sendLegacyMessage('mxp_dev_tools', installPlugins);
    }

    function rememberResult(requestId, payload, legacy) {
        completedRequests[requestId] = { payload: payload, legacy: legacy };
        completedRequestIds.push(requestId);
        if (completedRequestIds.length > 50) {
            delete completedRequests[completedRequestIds.shift()];
        }
    }

    function deliverResult(requestId, payload, legacy) {
        rememberResult(requestId, payload, legacy);
        if (legacy) {
            sendLegacyMessage(payload.status === 'installed' ? 'install_successfully' : 'active_button', payload.slug);
            return;
        }
        sendMessage('install_result', requestId, payload);
    }

    function repeatResult(requestId, result) {
        if (result.legacy) {
            sendLegacyMessage(
                result.payload.status === 'installed' ? 'install_successfully' : 'active_button',
                result.payload.slug
            );
            return;
        }
        sendMessage('install_result', requestId, result.payload);
    }

    function installPlugin(requestId, plugin, legacy) {
        if (completedRequests[requestId]) {
            repeatResult(requestId, completedRequests[requestId]);
            return;
        }
        if (installRequest && installRequest.requestId === requestId) {
            if (!legacy) {
                sendMessage('install_ack', requestId, { slug: plugin.slug });
            }
            return;
        }
        if (installPlugins.includes(plugin.slug)) {
            deliverResult(requestId, { slug: plugin.slug, status: 'installed' }, legacy);
            return;
        }
        if (installRequest) {
            alert(__('Plugin installation is in progress. Please wait!', 'mxp-dev-tools'));
            deliverResult(requestId, { slug: plugin.slug, status: 'busy' }, legacy);
            return;
        }

        var active = confirm(__('Activate after installation?', 'mxp-dev-tools')) ? 1 : 0;
        var data = {
            action: 'mxp_install_plugin_from_url',
            nonce: config.nonce,
            dlink: plugin.download_link,
            slug: plugin.slug,
            name: plugin.name,
            active: active
        };

        installRequest = { requestId: requestId, slug: plugin.slug };
        if (!legacy) {
            sendMessage('install_ack', requestId, { slug: plugin.slug });
        }

        $.post(config.ajaxurl, data)
            .done(function(res) {
                console.log('[MXP Dev Tools] install_plugin_from_url response:', res);
                if (res && res.success === true) {
                    if (!installPlugins.includes(plugin.slug)) {
                        installPlugins.push(plugin.slug);
                    }
                    sendState();
                    deliverResult(requestId, { slug: plugin.slug, status: 'installed' }, legacy);
                    var successMsg = __('Installed successfully!', 'mxp-dev-tools');
                    if (res.data && res.data.warning) {
                        successMsg += __('\n\n⚠ Warning:', 'mxp-dev-tools') + res.data.warning;
                        console.warn(__('[MXP Dev Tools] Installation succeeded with warnings:', 'mxp-dev-tools'), res.data.warning);
                    }
                    alert(successMsg);
                    return;
                }

                var errorDetail = window.MxpAjaxHelpers.formatError(res, __('Plugin Installation Failed', 'mxp-dev-tools'));
                alert(__('Installation failed:\n\n', 'mxp-dev-tools') + errorDetail);
                deliverResult(requestId, { slug: plugin.slug, status: 'failed' }, legacy);
            })
            .fail(function(res) {
                var errorDetail = window.MxpAjaxHelpers.formatError(res, __('Plugin Installation Failed', 'mxp-dev-tools'));
                alert(__('Installation failed:\n\n', 'mxp-dev-tools') + errorDetail);
                deliverResult(requestId, { slug: plugin.slug, status: 'failed' }, legacy);
            })
            .always(function() {
                if (installRequest && installRequest.requestId === requestId) {
                    installRequest = null;
                }
            });
    }

    $(document).ready(function() {
        $('#search_iframe').html('<iframe id="mxp-plugins-search" src="https://live.mxp.tw/wp-plugins/?mxp_service=5" width="1200" height="768"></iframe>');
        $('#mxp-plugins-search').on('load', sendState);
    });

    var eventMethod = window.addEventListener ? 'addEventListener' : 'attachEvent';
    var eventer = window[eventMethod];
    var messageEvent = eventMethod === 'attachEvent' ? 'onmessage' : 'message';

    eventer.call(window, messageEvent, function(e) {
        var message = e.data;
        if (
            e.origin !== SERVICE_ORIGIN ||
            e.source !== iframeWindow() ||
            !message ||
            typeof message !== 'object'
        ) {
            return;
        }

        if (
            message.channel === CHANNEL &&
            message.version === VERSION &&
            message.type === 'install_request' &&
            typeof message.requestId === 'string'
        ) {
            var versionedPlugin = message.payload && message.payload.plugin;
            if (
                versionedPlugin &&
                typeof versionedPlugin.slug === 'string' &&
                typeof versionedPlugin.name === 'string' &&
                typeof versionedPlugin.download_link === 'string'
            ) {
                installPlugin(message.requestId, versionedPlugin, false);
            }
            return;
        }

        if (
            typeof message.slug === 'string' &&
            typeof message.name === 'string' &&
            typeof message.download_link === 'string'
        ) {
            legacyRequestSequence += 1;
            installPlugin('legacy-' + Date.now() + '-' + legacyRequestSequence, message, true);
        }
    });
})(jQuery, window, document);
