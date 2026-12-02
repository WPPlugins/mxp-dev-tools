(function($) {
    var __ = window.wp.i18n.__;
    var config = window.MXPSiteManager || {};
    var state = config.dashboard || { summary: {}, sites: [], events: [], jobs: [], policy: {}, capabilities: {} };
    var selectedSiteKey = '';
    var notice = null;
    var outputPanel = null;
    var pendingConfirmations = {};
    var pendingBatch = [];

    var actionHelp = {
        heartbeat: __('Update connection status and basic health data.', 'mxp-dev-tools'),
        capabilities: __('Refresh the list of operations supported by the Agent.', 'mxp-dev-tools'),
        inventory: __('Retrieve WordPress, PHP, plugin, theme, and update information.', 'mxp-dev-tools'),
        refresh_snapshot: __('Request a full snapshot refresh from the remote site.', 'mxp-dev-tools'),
        clear_object_cache: __('Clear the target site\'s object cache.', 'mxp-dev-tools'),
        flush_rewrite_rules: __('Regenerate permalink rewrite rules.', 'mxp-dev-tools'),
        trigger_cron: __('Trigger WP-Cron once to process scheduled tasks immediately.', 'mxp-dev-tools'),
        rotate_pair_credential: __('Rotate the Hub and Agent control credential.', 'mxp-dev-tools'),
        issue_login_ticket: __('Generate a one-time login ticket and open the target site.', 'mxp-dev-tools'),
        install_plugin: __('Install a plugin from a WordPress.org slug or external ZIP URL, with the option to activate it immediately.', 'mxp-dev-tools'),
        update_plugin: __('Preview and update the specified plugin.', 'mxp-dev-tools'),
        update_theme: __('Preview and update the specified theme.', 'mxp-dev-tools'),
        update_core_minor: __('Preview and update WordPress to the latest minor release.', 'mxp-dev-tools'),
        activate_plugin: __('Preview and activate the specified plugin.', 'mxp-dev-tools'),
        deactivate_plugin: __('Preview and deactivate the specified plugin.', 'mxp-dev-tools')
    };

    var actionLabels = {
        heartbeat: __('Connection Check', 'mxp-dev-tools'),
        capabilities: __('Capability Check', 'mxp-dev-tools'),
        inventory: __('Retrieve Inventory', 'mxp-dev-tools'),
        refresh_snapshot: __('Refresh Full Snapshot', 'mxp-dev-tools'),
        clear_object_cache: __('Clear Object Cache', 'mxp-dev-tools'),
        flush_rewrite_rules: __('Regenerate Permalink Rules', 'mxp-dev-tools'),
        trigger_cron: __('Trigger WP-Cron', 'mxp-dev-tools'),
        rotate_pair_credential: __('Rotate Control Credential', 'mxp-dev-tools'),
        issue_login_ticket: __('Generate Login Ticket', 'mxp-dev-tools'),
        install_plugin: __('Install Plugin', 'mxp-dev-tools'),
        update_plugin: __('Update Plugin', 'mxp-dev-tools'),
        update_theme: __('Update Theme', 'mxp-dev-tools'),
        update_core_minor: __('Update WordPress', 'mxp-dev-tools'),
        activate_plugin: __('Activate Plugin', 'mxp-dev-tools'),
        deactivate_plugin: __('Deactivate Plugin', 'mxp-dev-tools'),
        pair: __('Pair Agent', 'mxp-dev-tools')
    };

    var detailLabels = {
        action: __('Action', 'mxp-dev-tools'),
        job_id: __('Job ID', 'mxp-dev-tools'),
        site_key: __('Site ID', 'mxp-dev-tools'),
        time: __('Time', 'mxp-dev-tools'),
        flushed: __('Flush Result', 'mxp-dev-tools'),
        spawned: __('Cron Triggered', 'mxp-dev-tools'),
        issued: __('Ticket Issued', 'mxp-dev-tools'),
        target_url: __('Target URL', 'mxp-dev-tools'),
        unsupported: __('Unsupported', 'mxp-dev-tools'),
        error: __('Error', 'mxp-dev-tools'),
        http_status: __('HTTP Status', 'mxp-dev-tools'),
        response: __('Response', 'mxp-dev-tools'),
        dry_run: __('Dry Run', 'mxp-dev-tools'),
        plan: __('Execution Plan', 'mxp-dev-tools'),
        target: __('Target', 'mxp-dev-tools'),
        name: __('Name', 'mxp-dev-tools'),
        version: __('Version', 'mxp-dev-tools'),
        plugin_slug: __('Plugin Slug', 'mxp-dev-tools'),
        plugin_file: __('Plugin File', 'mxp-dev-tools'),
        installed_file: __('Installed File', 'mxp-dev-tools'),
        download_source: __('Installation Source', 'mxp-dev-tools'),
        already_installed: __('Installed', 'mxp-dev-tools'),
        activate_after_install: __('Activate After Installation', 'mxp-dev-tools'),
        file_mod_allowed: __('File Operations Allowed', 'mxp-dev-tools'),
        installed: __('Installation Completed', 'mxp-dev-tools'),
        activated: __('Activation Completed', 'mxp-dev-tools'),
        current_active: __('Current Activation Status', 'mxp-dev-tools'),
        requested_active: __('Requested activation status', 'mxp-dev-tools'),
        after_active: __('Activation status after action', 'mxp-dev-tools'),
        changed: __('Changed', 'mxp-dev-tools'),
        before: __('Before action', 'mxp-dev-tools'),
        after_version: __('Version after action', 'mxp-dev-tools'),
        message: __('Description', 'mxp-dev-tools'),
        source_type: __('Source type', 'mxp-dev-tools'),
        download_url: __('ZIP download URL', 'mxp-dev-tools'),
        download_host: __('Download host', 'mxp-dev-tools'),
        expected_slug: __('Expected slug', 'mxp-dev-tools'),
        detected_file: __('Detected plugin files', 'mxp-dev-tools'),
        detected_files: __('Detected plugin files', 'mxp-dev-tools')
    };


    var actionGroups = [
        { title: __('Status Sync', 'mxp-dev-tools'), description: __('Read or refresh remote status without changing site settings.', 'mxp-dev-tools'), actions: ['heartbeat', 'capabilities', 'inventory', 'refresh_snapshot'] },
        { title: __('Maintenance Tools', 'mxp-dev-tools'), description: __('Run routine maintenance tasks immediately.', 'mxp-dev-tools'), actions: ['clear_object_cache', 'flush_rewrite_rules', 'trigger_cron', 'rotate_pair_credential', 'issue_login_ticket'] }
    ];

    var changeActions = ['install_plugin', 'update_plugin', 'update_theme', 'update_core_minor', 'activate_plugin', 'deactivate_plugin'];

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function getNonce(method) {
        if (config && config.nonces && config.nonces[method]) {
            return config.nonces[method];
        }
        return config && config.nonce ? config.nonce : '';
    }

    function ajaxData(method, data) {
        return { action: 'mxp_ajax_site_mamager', nonce: getNonce(method), method: method, data: data == null ? 'current' : data };
    }

    function showNotice(type, message) {
        notice = { type: type || 'info', message: message || '' };
        var node = document.getElementById('mxp-sm-notice');
        if (node) {
            node.className = 'mxp-sm-notice mxp-sm-notice-' + notice.type;
            node.innerHTML = notice.message ? escapeHtml(notice.message) : '';
            node.hidden = !notice.message;
        }
    }

    function focusElement(element) {
        if (!element) { return; }
        window.setTimeout(function() {
            if (!document.body.contains(element)) { return; }
            element.setAttribute('tabindex', '-1');
            try { element.focus({ preventScroll: true }); } catch (e) {}
            element.scrollIntoView({ behavior: 'auto', block: 'center' });
        }, 0);
    }

    function focusSelector(selector) {
        focusElement(document.querySelector(selector));
    }

    function readableBool(value) {
        return value ? __('Yes', 'mxp-dev-tools') : __('No', 'mxp-dev-tools');
    }

    function summarizeSnapshot(snapshot) {
        if (!snapshot || typeof snapshot !== 'object') { return ''; }
        var plugins = snapshot.plugins || {};
        var themes = snapshot.themes || {};
        var parts = [];
        if (snapshot.wp_version) { parts.push('WordPress ' + snapshot.wp_version); }
        if (snapshot.php_version) { parts.push('PHP ' + snapshot.php_version); }
        if (plugins.total !== undefined) { parts.push(__('Plugins: ', 'mxp-dev-tools') + plugins.total + __(' items', 'mxp-dev-tools')); }
        if (plugins.updates !== undefined) { parts.push(__('Plugin updates: ', 'mxp-dev-tools') + plugins.updates + __(' items', 'mxp-dev-tools')); }
        if (themes.updates !== undefined) { parts.push(__('Theme updates: ', 'mxp-dev-tools') + themes.updates + __(' items', 'mxp-dev-tools')); }
        if (snapshot.captured_at) { parts.push(__('Captured ', 'mxp-dev-tools') + snapshot.captured_at); }
        return parts.join(' / ');
    }

    function snapshotFromSummary(summary) {
        if (!summary || typeof summary !== 'object' || Array.isArray(summary)) { return {}; }
        if (summary.snapshot && typeof summary.snapshot === 'object') { return summary.snapshot; }
        return summary;
    }

    function looksLikeSnapshot(snapshot) {
        return !!(snapshot && typeof snapshot === 'object' && (snapshot.wp_version || snapshot.php_version || snapshot.plugins || snapshot.themes || snapshot.active_theme));
    }

    function readableCount(value) {
        return value === undefined || value === null || value === '' ? '—' : String(value);
    }

    function itemName(item, fallback) {
        if (!item || typeof item !== 'object') { return fallback || '—'; }
        return item.name || item.title || item.plugin || item.slug || item.stylesheet || fallback || '—';
    }

    function versionText(value) {
        return value ? String(value) : '—';
    }

    function updateRows(snapshot) {
        var rows = [];
        var plugins = snapshot.plugins || {};
        var themes = snapshot.themes || {};
        if (snapshot.core_update_available === true) {
            rows.push({ type: 'WordPress', name: __('Core', 'mxp-dev-tools'), current: snapshot.wp_version, next: __('Update available', 'mxp-dev-tools') });
        }
        if (Array.isArray(plugins.items)) {
            plugins.items.forEach(function(plugin) {
                if (plugin && plugin.update_version) {
                    rows.push({ type: __('Plugin', 'mxp-dev-tools'), name: itemName(plugin), current: plugin.version, next: plugin.update_version });
                }
            });
        }
        if (Array.isArray(themes.items)) {
            themes.items.forEach(function(theme) {
                if (theme && theme.update_version) {
                    rows.push({ type: __('Installed Theme', 'mxp-dev-tools'), name: itemName(theme), current: theme.version, next: theme.update_version });
                }
            });
        }
        return rows;
    }

    function snapshotResultHtml(action, res) {
        var snapshot = snapshotFromSummary(res && res.summary);
        if (!looksLikeSnapshot(snapshot)) { return ''; }
        var plugins = snapshot.plugins || {};
        var themes = snapshot.themes || {};
        var theme = snapshot.active_theme || {};
        var rows = updateRows(snapshot);
        var html = '<div class="mxp-sm-readable-result">' +
            __('<p class="mxp-sm-output-lead">Completed "', 'mxp-dev-tools') + escapeHtml(operationLabel(action || (res && res.remote_action) || '')) + __('". Below is a readable summary of this snapshot.</p>', 'mxp-dev-tools') +
            '<div class="mxp-sm-info-grid">' +
            infoTile('WordPress', snapshot.wp_version, snapshot.core_update_available === true ? __('Core update available', 'mxp-dev-tools') : __('Core is up to date', 'mxp-dev-tools')) +
            infoTile('PHP', snapshot.php_version, 'Runtime') +
            infoTile(__('Database', 'mxp-dev-tools'), snapshot.db_version, 'DB') +
            infoTile('Site Manager', snapshot.site_manager_version, 'Agent') +
            infoTile(__('Active theme', 'mxp-dev-tools'), itemName(theme, '—'), theme.version ? __('Version ', 'mxp-dev-tools') + theme.version : theme.stylesheet || '') +
            infoTile(__('Captured at', 'mxp-dev-tools'), snapshot.captured_at, __('Reported by Agent', 'mxp-dev-tools')) +
            '</div>' +
            '<div class="mxp-sm-info-grid mxp-sm-snapshot-counts">' +
            infoTile(__('Total plugins', 'mxp-dev-tools'), readableCount(plugins.total), __('Active ', 'mxp-dev-tools') + readableCount(plugins.active) + __(' / inactive ', 'mxp-dev-tools') + readableCount(plugins.inactive)) +
            infoTile(__('Plugin updates', 'mxp-dev-tools'), readableCount(plugins.updates), __('Action required', 'mxp-dev-tools')) +
            infoTile(__('Total themes', 'mxp-dev-tools'), readableCount(themes.total), __('Installed', 'mxp-dev-tools')) +
            infoTile(__('Theme updates', 'mxp-dev-tools'), readableCount(themes.updates), __('Action required', 'mxp-dev-tools')) +
            infoTile('WP-Cron', snapshot.cron_disabled === true ? __('Disabled', 'mxp-dev-tools') : __('Enabled', 'mxp-dev-tools'), snapshot.cron_disabled === true ? __('Verify the alternate scheduler', 'mxp-dev-tools') : __('Can be triggered by WordPress', 'mxp-dev-tools')) +
            infoTile(__('File modifications', 'mxp-dev-tools'), snapshot.file_mods_disabled === true ? __('Disabled', 'mxp-dev-tools') : __('Allowed', 'mxp-dev-tools'), snapshot.file_mods_disabled === true ? __('Cannot install or update from the admin', 'mxp-dev-tools') : __('Changes allowed from the admin', 'mxp-dev-tools')) +
            infoTile(__('Time zone', 'mxp-dev-tools'), snapshot.timezone, __('Site setting', 'mxp-dev-tools')) +
            infoTile(__('Locale', 'mxp-dev-tools'), snapshot.locale, __('Site setting', 'mxp-dev-tools')) +
            '</div>';
        if (rows.length) {
            html += __('<h4>Available Updates</h4><table class="widefat striped mxp-sm-result-table"><thead><tr><th>Type</th><th>Item</th><th>Current Version</th><th>Update To</th></tr></thead><tbody>', 'mxp-dev-tools') +
                rows.map(function(row) {
                    return '<tr><td>' + escapeHtml(row.type) + '</td><td>' + escapeHtml(row.name) + '</td><td>' + escapeHtml(versionText(row.current)) + '</td><td>' + escapeHtml(versionText(row.next)) + '</td></tr>';
                }).join('') + '</tbody></table>';
        } else {
            html += __('<p class="mxp-sm-empty-result">This snapshot reports no available updates for WordPress, plugins, or themes.</p>', 'mxp-dev-tools');
        }
        html += '<ul class="mxp-sm-result-meta">';
        if (res && res.job_id) { html += __('<li><span>Job ID</span><strong>#', 'mxp-dev-tools') + escapeHtml(res.job_id) + '</strong></li>'; }
        html += __('<li><span>Action</span><strong>', 'mxp-dev-tools') + escapeHtml(operationLabel(action || (res && res.remote_action) || '')) + '</strong></li></ul></div>';
        return html;
    }

    function detailLabel(key) {
        return detailLabels[key] || key;
    }

    function readableValue(value) {
        if (value === true || value === false) { return readableBool(value); }
        if (value == null || value === '') { return '—'; }
        if (Array.isArray(value)) {
            if (!value.length) { return '—'; }
            if (value.some(function(item) { return item && typeof item === 'object'; })) { return value.length + __(' records', 'mxp-dev-tools'); }
            return value.join(', ');
        }
        if (typeof value === 'object') {
            if (value.snapshot) { return summarizeSnapshot(value.snapshot); }
            return Object.keys(value).filter(function(key) { return key !== 'items'; }).slice(0, 6).map(function(key) { return detailLabel(key) + ': ' + readableValue(value[key]); }).join(' / ');
        }
        return String(value);
    }

    function detailsList(details) {
        if (!details || typeof details !== 'object' || Array.isArray(details)) {
            return details ? '<pre>' + escapeHtml(details) + '</pre>' : '';
        }
        if (details.__html) { return details.__html; }
        var rows = [];
        Object.keys(details).forEach(function(key) {
            var value = details[key];
            if (key === 'action') {
                value = operationLabel(value);
            } else if (key === 'job_id') {
                value = value ? '#' + value : '—';
            } else if (key === 'snapshot' && value && typeof value === 'object') {
                value = summarizeSnapshot(value);
            } else {
                value = readableValue(value);
            }
            rows.push('<li><span>' + escapeHtml(detailLabel(key)) + '</span><code>' + escapeHtml(value) + '</code></li>');
        });
        return rows.length ? '<ul class="mxp-sm-detail-list">' + rows.join('') + '</ul>' : '';
    }

    function responseDetails(res, action) {
        if (!res) { return {}; }
        var snapshotHtml = snapshotResultHtml(action, res);
        if (snapshotHtml) { return { __html: snapshotHtml }; }
        var details = {};
        if (res.remote_action) { details.action = res.remote_action; }
        if (res.job_id) { details.job_id = res.job_id; }
        if (res.summary && typeof res.summary === 'object') {
            Object.keys(res.summary).forEach(function(key) {
                if (key === 'snapshot') {
                    details.snapshot = summarizeSnapshot(res.summary[key]);
                } else if (key !== 'items') {
                    details[key] = res.summary[key];
                }
            });
        }
        if (res.data && res.data.error && typeof res.data.error === 'object') {
            details.error = res.data.error;
        }
        return details;
    }

    function setLoading(button, loading) {
        if (!button) { return; }
        var $button = $(button);
        if (loading) {
            if ($button.data('original-html') === undefined) {
                $button.data('original-html', $button.html());
            }
            $button.prop('disabled', true).attr('aria-busy', 'true');
            if ($button.find('strong').length) {
                $button.find('strong').first().text(__('Processing…', 'mxp-dev-tools'));
                $button.find('span').first().text(__('Please wait. Do not click again.', 'mxp-dev-tools'));
            } else {
                $button.text(__('Processing…', 'mxp-dev-tools'));
            }
        } else {
            $button.prop('disabled', false).removeAttr('aria-busy');
            if ($button.data('original-html') !== undefined) {
                $button.html($button.data('original-html'));
                $button.removeData('original-html');
            }
        }
    }

    function selectorValue(value) {
        return String(value || '').replace(/\\/g, '\\\\').replace(/"/g, '\\"');
    }

    function hostFromUrl(value) {
        try {
            return new URL(String(value || '')).host;
        } catch (e) {
            return '';
        }
    }

    function zipUrlLooksValid(value) {
        try {
            var url = new URL(String(value || ''));
            return (url.protocol === 'http:' || url.protocol === 'https:') && /\.zip$/i.test(url.pathname);
        } catch (e) {
            return false;
        }
    }

    function liveActionButton(className, siteKey, action, fallback) {
        return document.querySelector(className + '[data-site="' + selectorValue(siteKey) + '"][data-action="' + selectorValue(action) + '"]') || fallback;
    }


    function showActionFeedback(anchor, type, title, details) {
        var $anchor = $(anchor);
        var $host = $anchor.closest('.mxp-sm-change-card, .mxp-sm-action-group, .mxp-sm-section');
        if (!$host.length) { $host = $('#mxp-sm-detail'); }
        $host.find('> .mxp-sm-action-feedback').remove();
        var $panel = $('<div class="mxp-sm-action-feedback mxp-sm-action-feedback-' + escapeHtml(type || 'info') + '"><strong>' + escapeHtml(title || '') + '</strong>' + detailsList(details) + '</div>').appendTo($host);
        focusElement($panel[0]);
    }

    function post(method, data, done, options) {
        options = options || {};
        if (options.loadingText) {
            showNotice('info', options.loadingText);
        }
        $.post(config.ajaxurl, ajaxData(method, data), function(res) {
            var ok = !!(res && res.code == 200);
            if (res && res.data && res.data.summary && res.data.sites) {
                state = res.data;
            }
            if (ok) {
                if (!options.silent) {
                    showNotice('success', options.successText || res.msg || __('Completed.', 'mxp-dev-tools'));
                }
                if (!options.noRender) { render(); }
                if (done) { done(res); }
            } else {
                showNotice('error', res && res.msg ? res.msg : __('Request failed.', 'mxp-dev-tools'));
                if (options.error) { options.error(res || {}); }
            }
            if (options.complete) { options.complete(res || {}, ok); }
        }).fail(function(xhr) {
            var res = { code: xhr && xhr.status ? xhr.status : 0, msg: __('Request failed. Please try again later.', 'mxp-dev-tools'), summary: {} };
            if (xhr && xhr.status) {
                res.msg += ' HTTP ' + xhr.status;
                res.summary.http_status = xhr.status;
            }
            if (xhr && xhr.responseText) {
                res.summary.response = String(xhr.responseText).slice(0, 500);
            }
            showNotice('error', res.msg);
            if (options.error) { options.error(res); }
            if (options.complete) { options.complete(res, false); }
        });
    }

    function ajaxRequest(method, data) {
        return new Promise(function(resolve, reject) {
            $.post(config.ajaxurl, ajaxData(method, data), function(res) {
                if (res && res.data && res.data.summary && res.data.sites) {
                    state = res.data;
                }
                if (res && res.code == 200) {
                    resolve(res);
                    return;
                }
                reject(res || { code: 0, msg: __('Request failed.', 'mxp-dev-tools') });
            }).fail(function(xhr) {
                var res = { code: xhr && xhr.status ? xhr.status : 0, msg: __('Request failed. Please try again later.', 'mxp-dev-tools'), summary: {} };
                if (xhr && xhr.status) { res.summary.http_status = xhr.status; }
                if (xhr && xhr.responseText) { res.summary.response = String(xhr.responseText).slice(0, 500); }
                reject(res);
            });
        });
    }

    function formatDate(value) {
        if (!value) { return ''; }
        var numeric = parseInt(value, 10);
        var date = numeric > 1000000000 ? new Date(numeric * 1000) : new Date(String(value).replace(' ', 'T') + 'Z');
        if (isNaN(date.getTime())) { return ''; }
        return date.getFullYear() + '-' + ('0' + (date.getMonth() + 1)).slice(-2) + '-' + ('0' + date.getDate()).slice(-2);
    }

    function formatValue(value, fallback) {
        if (value === 0) { return '0'; }
        return value ? String(value) : (fallback || '—');
    }

    function statusBadge(value) {
        var status = value || 'unknown';
        return '<span class="mxp-sm-badge mxp-sm-badge-' + escapeHtml(status) + '">' + escapeHtml(status) + '</span>';
    }

    function summaryCard(label, value, hint) {
        return '<div class="mxp-sm-card"><strong>' + escapeHtml(value || 0) + '</strong><span>' + escapeHtml(label) + '</span>' + (hint ? '<small>' + escapeHtml(hint) + '</small>' : '') + '</div>';
    }

    function siteByKey(siteKey) {
        return (state.sites || []).filter(function(site) { return site.site_key === siteKey; })[0] || null;
    }

    function selectedSite() {
        var site = siteByKey(selectedSiteKey) || (state.sites || [])[0] || null;
        if (site) { selectedSiteKey = site.site_key; }
        return site;
    }

    function renderSummary() {
        var s = state.summary || {};
        return '<div class="mxp-sm-cards">' +
            summaryCard(__('Total sites', 'mxp-dev-tools'), s.total, __('Imported', 'mxp-dev-tools')) +
            summaryCard(__('Healthy', 'mxp-dev-tools'), s.ok, 'OK') +
            summaryCard(__('Needs attention', 'mxp-dev-tools'), s.warning, 'warning') +
            summaryCard(__('Updates needed', 'mxp-dev-tools'), s.updates, __('Plugins/themes', 'mxp-dev-tools')) +
            summaryCard(__('Paired', 'mxp-dev-tools'), s.paired, __('Remote control available', 'mxp-dev-tools')) +
            summaryCard(__('Failed Jobs', 'mxp-dev-tools'), s.failed_jobs, __('Needs Review', 'mxp-dev-tools')) +
            '</div>';
    }

    function renderSiteTable() {
        var sites = state.sites || [];
        if (!sites.length) {
            return __('<p class="description">No site configurations have been imported yet.</p>', 'mxp-dev-tools');
        }
        var html = '<table id="mxp_table" class="widefat striped mxp-sm-sites"><thead><tr>' +
            __('<th>Site</th><th>Status</th><th>Environment</th><th>Updates</th><th>Pairing</th><th>Last Sync</th><th>Actions</th>', 'mxp-dev-tools') +
            '</tr></thead><tbody>';
        sites.forEach(function(site) {
            html += '<tr data-site="' + escapeHtml(site.site_key) + '">' +
                '<td><strong>' + escapeHtml(site.site_name || site.site_key) + '</strong><br><code>' + escapeHtml(site.site_url) + '</code></td>' +
                '<td>' + statusBadge(site.status) + '</td>' +
                '<td>' + escapeHtml(site.environment || 'unknown') + '</td>' +
                '<td>' + escapeHtml(site.plugin_updates || 0) + '</td>' +
                '<td>' + statusBadge(site.pair_status || 'unpaired') + '</td>' +
                '<td>' + escapeHtml(site.last_refresh || site.last_heartbeat || '') + '</td>' +
                '<td><button type="button" class="button mxp-sm-detail" data-site="' + escapeHtml(site.site_key) + __('">View</button> ', 'mxp-dev-tools') +
                '<button type="button" class="button mxp-sm-login" data-site="' + escapeHtml(site.site_key) + __('">Log In</button> ', 'mxp-dev-tools') +
                '<button type="button" class="button mxp-sm-delete" data-site="' + escapeHtml(site.site_key) + '" data-name="' + escapeHtml(site.site_name || site.site_key) + __('">Remove</button></td>', 'mxp-dev-tools') +
                '</tr>';
        });
        html += '</tbody></table>';
        return html;
    }

    function eventLabel(event) {
        var labels = {
            remote_job_completed: __('Remote job completed', 'mxp-dev-tools'),
            remote_job_failed: __('Remote job failed', 'mxp-dev-tools'),
            remote_job_created: __('Remote job created', 'mxp-dev-tools'),
            pair_created: __('Pairing completed', 'mxp-dev-tools'),
            pair_failed: __('Pairing failed', 'mxp-dev-tools'),
            site_imported: __('Site imported', 'mxp-dev-tools'),
            metadata_updated: __('Metadata updated', 'mxp-dev-tools'),
            pair_revoked: __('Pairing revoked', 'mxp-dev-tools')
        };
        return labels[event.event_type] || event.event_type;
    }

    function actionLabel(action) {
        var actions = (state.capabilities && state.capabilities.actions) || {};
        return actionLabels[action] || (actions[action] && actions[action].label ? actions[action].label : action);
    }

    function operationLabel(action) {
        return actionLabels[action] || actionLabel(action);
    }

    function resultBadge(item) {
        var ok = item.ok !== false;
        return '<span class="mxp-sm-badge mxp-sm-badge-' + (ok ? 'success' : 'failed') + '">' + (ok ? __('Success', 'mxp-dev-tools') : __('Failed', 'mxp-dev-tools')) + '</span>';
    }

    function renderEvents(events) {
        events = events || [];
        if (!events.length) { return __('<p class="description">No events yet.</p>', 'mxp-dev-tools'); }
        return '<ul class="mxp-sm-timeline">' + events.map(function(event) {
            return '<li><time>' + escapeHtml(event.created_at) + '</time><strong>' + escapeHtml(eventLabel(event)) + '</strong><small>' + escapeHtml(event.site_key || '') + '</small></li>';
        }).join('') + '</ul>';
    }

    function renderJobs(jobs) {
        jobs = jobs || [];
        if (!jobs.length) { return __('<p class="description">No job history yet.</p>', 'mxp-dev-tools'); }
        return __('<table class="widefat striped mxp-sm-jobs"><thead><tr><th>ID</th><th>Action</th><th>Status</th><th>Created</th></tr></thead><tbody>', 'mxp-dev-tools') + jobs.map(function(job) {
            return '<tr><td>' + escapeHtml(job.id) + '</td><td>' + escapeHtml(actionLabel(job.action)) + '</td><td>' + statusBadge(job.status) + '</td><td>' + escapeHtml(job.created_at) + '</td></tr>';
        }).join('') + '</tbody></table>';
    }

    function infoTile(label, value, detail) {
        return '<div class="mxp-sm-info-tile"><span>' + escapeHtml(label) + '</span><strong>' + escapeHtml(formatValue(value)) + '</strong>' + (detail ? '<small>' + escapeHtml(detail) + '</small>' : '') + '</div>';
    }

    function renderHealth(site) {
        var snapshot = site.snapshot || {};
        var plugins = snapshot.plugins || {};
        var theme = snapshot.active_theme || {};
        return '<div class="mxp-sm-info-grid">' +
            infoTile('WordPress', snapshot.wp_version, 'Core') +
            infoTile(__('Database', 'mxp-dev-tools'), snapshot.db_version, 'DB') +
            infoTile('PHP', snapshot.php_version, 'Runtime') +
            infoTile('Site Manager', snapshot.site_manager_version || site.agent_version, 'Agent') +
            infoTile(__('Plugin', 'mxp-dev-tools'), (plugins.active || 0) + '/' + (plugins.total || 0), __('Updates: ', 'mxp-dev-tools') + (plugins.updates || 0)) +
            infoTile(__('Installed Theme', 'mxp-dev-tools'), theme.name || theme.stylesheet, theme.version || '') +
            infoTile(__('Last Sync', 'mxp-dev-tools'), site.last_refresh || site.last_heartbeat, '') +
            '</div>';
    }

    function renderMetadataForm(site) {
        var tags = Array.isArray(site.tags) ? site.tags.join(', ') : '';
        return '<div class="mxp-sm-form-grid">' +
            __('<label>Environment<select class="mxp-sm-env"><option value="unknown">Uncategorized</option><option value="production">production</option><option value="staging">staging</option><option value="development">development</option></select></label>', 'mxp-dev-tools') +
            __('<label>Tags<input type="text" class="mxp-sm-tags" value="', 'mxp-dev-tools') + escapeHtml(tags) + '" placeholder="maintenance, vip"></label>' +
            __('<label>Client<input type="text" class="mxp-sm-client" value="', 'mxp-dev-tools') + escapeHtml(site.client || '') + __('" placeholder="Client name"></label>', 'mxp-dev-tools') +
            __('<label class="mxp-sm-wide">Notes<textarea class="mxp-sm-note" placeholder="Maintenance notes">', 'mxp-dev-tools') + escapeHtml(site.owner_note || '') + '</textarea></label>' +
            '</div><button type="button" class="button button-primary mxp-sm-save-metadata" data-site="' + escapeHtml(site.site_key) + __('">Save Site Details</button>', 'mxp-dev-tools');
    }

    function actionButton(site, action, def, className) {
        return '<button type="button" class="button ' + escapeHtml(className || 'mxp-sm-remote') + '" data-action="' + escapeHtml(action) + '" data-site="' + escapeHtml(site.site_key) + '">' +
            '<strong>' + escapeHtml(actionLabel(action)) + '</strong><span>' + escapeHtml(actionHelp[action] || '') + '</span></button>';
    }

    function renderRemoteActions(site) {
        if (!site || !site.actions) { return ''; }
        var html = '';
        if (site.actions.pair) {
            html += __('<div class="mxp-sm-action-group"><h4>Connection</h4><p>Importing a site configuration pairs it automatically. Retry here only if the target site is temporarily unreachable or fails a security check.</p><div class="mxp-sm-action-list"><button type="button" class="button button-primary mxp-sm-pair" data-site="', 'mxp-dev-tools') + escapeHtml(site.site_key) + __('">Re-pair Agent</button></div></div>', 'mxp-dev-tools');
            return html;
        }
        var remote = site.actions.remote || {};
        if (site.actions.unpair) {
            html += '<div class="mxp-sm-detail-actions"><button type="button" class="button mxp-sm-unpair" data-site="' + escapeHtml(site.site_key) + __('">Revoke Pairing</button></div>', 'mxp-dev-tools');
        }
        actionGroups.forEach(function(group) {
            var items = group.actions.filter(function(action) { return !!remote[action]; });
            if (!items.length) { return; }
            html += '<div class="mxp-sm-action-group"><h4>' + escapeHtml(group.title) + '</h4><p>' + escapeHtml(group.description) + '</p><div class="mxp-sm-action-list">' +
                items.map(function(action) { return actionButton(site, action, remote[action], 'mxp-sm-remote mxp-sm-action-card'); }).join('') +
                '</div></div>';
        });
        return html || __('<p class="description">This site is paired, but the Agent has not reported any available actions. Run Capabilities or Inventory first.</p>', 'mxp-dev-tools');
    }

    function optionList(items, key, labelKey, filterFn) {
        items = Array.isArray(items) ? items : [];
        if (filterFn) { items = items.filter(filterFn); }
        if (!items.length) {
            return __('<option value="">No options available</option>', 'mxp-dev-tools');
        }
        return items.map(function(item) {
            var value = item[key] || '';
            var label = (item[labelKey] || value) + (item.version ? ' ' + item.version : '') + (item.update_version ? ' → ' + item.update_version : '');
            return '<option value="' + escapeHtml(value) + '">' + escapeHtml(label) + '</option>';
        }).join('');
    }

    function pluginActionOptions(plugin, remote, selected) {
        var options = [__('<option value="">Choose an action</option>', 'mxp-dev-tools')];
        if (remote.update_plugin && plugin.update_version) {
            options.push('<option value="update_plugin"' + (selected === 'update_plugin' ? ' selected' : '') + __('>Update to ', 'mxp-dev-tools') + escapeHtml(plugin.update_version) + '</option>');
        }
        if (remote.activate_plugin && !plugin.active) {
            options.push('<option value="activate_plugin"' + (selected === 'activate_plugin' ? ' selected' : '') + __('>Activate</option>', 'mxp-dev-tools'));
        }
        if (remote.deactivate_plugin && plugin.active) {
            options.push('<option value="deactivate_plugin"' + (selected === 'deactivate_plugin' ? ' selected' : '') + __('>Deactivate</option>', 'mxp-dev-tools'));
        }
        return options.join('');
    }

    function defaultPluginAction(plugin, remote) {
        if (remote.update_plugin && plugin.update_version) { return 'update_plugin'; }
        if (remote.activate_plugin && !plugin.active) { return 'activate_plugin'; }
        return '';
    }

    function renderChangeControls(site) {
        var remote = (site.actions && site.actions.remote) || {};
        var snapshot = site.snapshot || {};
        var plugins = (snapshot.plugins && snapshot.plugins.items) || [];
        var themes = (snapshot.themes && snapshot.themes.items) || [];
        var canPluginChange = remote.update_plugin || remote.activate_plugin || remote.deactivate_plugin;
        var html = '';
        if (canPluginChange && plugins.length) {
            html += __('<div class="mxp-sm-batch-toolbar"><div><p class="description">Feature matrix: Each plugin row shows only actions available for its current status, available updates, and Agent capabilities. Click “Add to Batch” at the end of a row or select items, then click “Preflight and Prepare,” confirm once, and run them in sequence.</p><strong class="mxp-sm-selected-count">0 actions selected</strong></div><button type="button" class="button button-primary mxp-sm-batch-plan" data-site="', 'mxp-dev-tools') + escapeHtml(site.site_key) + __('" disabled>Select Items to Run First</button></div>', 'mxp-dev-tools');
            html += __('<table class="widefat striped mxp-sm-change-table"><thead><tr><th>Select</th><th>Plugin</th><th>Current Status</th><th>Current Version</th><th>Available Version</th><th>Action to Run</th><th>Run</th></tr></thead><tbody>', 'mxp-dev-tools');
            plugins.forEach(function(plugin) {
                var file = plugin.file || '';
                var defaultAction = defaultPluginAction(plugin, remote);
                html += '<tr><td><input type="checkbox" class="mxp-sm-batch-select" data-target="' + escapeHtml(file) + '"' + (defaultAction ? '' : ' disabled') + '></td>' +
                    '<td><strong>' + escapeHtml(plugin.name || file) + '</strong><br><code>' + escapeHtml(file) + '</code></td>' +
                    '<td>' + (plugin.active ? __('<span class="mxp-sm-badge mxp-sm-badge-ok">Active</span>', 'mxp-dev-tools') : __('<span class="mxp-sm-badge mxp-sm-badge-unknown">Inactive</span>', 'mxp-dev-tools')) + '</td>' +
                    '<td>' + escapeHtml(plugin.version || '') + '</td>' +
                    '<td>' + (plugin.update_version ? escapeHtml(plugin.update_version) : '—') + '</td>' +
                    '<td><select class="mxp-sm-row-action" data-label="' + escapeHtml(plugin.name || file) + '" data-target="' + escapeHtml(file) + '">' + pluginActionOptions(plugin, remote, defaultAction) + '</select></td>' +
                    '<td><button type="button" class="button mxp-sm-row-add" data-target="' + escapeHtml(file) + '"' + (defaultAction ? '' : ' disabled') + '>' + (defaultAction ? __('Add to Batch', 'mxp-dev-tools') : __('No Actions Available', 'mxp-dev-tools')) + '</button></td></tr>';
            });
            html += '</tbody></table>';
        }
        if (remote.install_plugin) {
            html += __('<div class="mxp-sm-change-card mxp-sm-install-card"><h4>Add Plugin</h4><p>Supports a WordPress.org slug or external ZIP download URL, such as a GitHub release or private package URL. All sources are preflighted and require confirmation. External ZIP URLs must use <code>http/https</code> and have a <code>.zip</code> path.</p><div class="mxp-sm-form-grid"><label>Source Type<select class="mxp-sm-install-source"><option value="wordpress_org">WordPress.org slug</option><option value="zip_url">External ZIP URL / GitHub release</option></select></label><label>Post-install Action<select class="mxp-sm-install-plugin-activate"><option value="0">Install only; do not activate</option><option value="1">Install and activate</option></select></label><label class="mxp-sm-wide mxp-sm-install-source-fields mxp-sm-install-wordpress-org">WordPress.org plugin slug<input type="text" class="mxp-sm-install-plugin-slug" placeholder="classic-editor" autocomplete="off"><small>Best for plugins in the official directory. Preflight retrieves the plugin name, version, and installation status.</small></label><label class="mxp-sm-wide mxp-sm-install-source-fields mxp-sm-install-zip-url" hidden>ZIP Download URL<input type="url" class="mxp-sm-install-plugin-url" placeholder="https://example.com/plugin.zip" autocomplete="off"><small>Best for plugins outside the WordPress repository, GitHub releases, or vendor ZIP files. Make sure the source is trusted and the ZIP contains a valid WordPress plugin.</small></label><label class="mxp-sm-wide mxp-sm-install-source-fields mxp-sm-install-zip-url" hidden>Expected Plugin Slug (Optional)<input type="text" class="mxp-sm-install-plugin-zip-slug" placeholder="vendor-plugin" autocomplete="off"><small>If you know the plugin folder slug, enter it to help detect existing installations and improve result display.</small></label></div><button type="button" class="button mxp-sm-change-preview" data-action="install_plugin" data-site="', 'mxp-dev-tools') + escapeHtml(site.site_key) + __('">Preflight and Confirm</button></div>', 'mxp-dev-tools');
        }
        if (remote.update_theme && themes.filter(function(theme) { return !!theme.update_version; }).length) {
            html += __('<div class="mxp-sm-change-card"><h4>Theme Updates</h4><p>Theme updates are run safely one at a time.</p><select class="mxp-sm-change-target" data-action="update_theme">', 'mxp-dev-tools') + optionList(themes, 'stylesheet', 'name', function(theme) { return !!theme.update_version; }) + '</select><button type="button" class="button mxp-sm-change-preview" data-action="update_theme" data-site="' + escapeHtml(site.site_key) + __('">Preflight and Confirm</button></div>', 'mxp-dev-tools');
        }
        if (remote.update_core_minor) {
            html += __('<div class="mxp-sm-change-card"><h4>WordPress Minor Update</h4><p>Only minor updates within the same major version are allowed.</p><button type="button" class="button mxp-sm-change-preview" data-action="update_core_minor" data-site="', 'mxp-dev-tools') + escapeHtml(site.site_key) + __('">Preflight and Confirm</button></div>', 'mxp-dev-tools');
        }
        if (!html) {
            return __('<p class="description">This Agent has not reported any change actions, or there are no items available for batch processing.</p>', 'mxp-dev-tools');
        }
        return html + '<div id="mxp-sm-change-plan" class="mxp-sm-plan" hidden></div>';
    }

    function changePayloadFor(action, mode) {
        var payload = { mode: mode || 'dry_run' };
        if (action === 'install_plugin') {
            payload.source_type = $('.mxp-sm-install-source').val() || 'wordpress_org';
            payload.activate = $('.mxp-sm-install-plugin-activate').val() === '1';
            if (payload.source_type === 'zip_url') {
                payload.download_url = $('.mxp-sm-install-plugin-url').val().trim();
                payload.plugin_slug = $('.mxp-sm-install-plugin-zip-slug').val().trim();
            } else {
                payload.plugin_slug = $('.mxp-sm-install-plugin-slug').val().trim();
            }
            return payload;
        }
        var target = $('.mxp-sm-change-target[data-action="' + action + '"]').val() || '';
        if (target) { payload.target = target; }
        return payload;
    }

    function changeResultLabel(action, payload) {
        payload = payload || {};
        if (action === 'install_plugin') {
            if (payload.source_type === 'zip_url') {
                return payload.plugin_slug || hostFromUrl(payload.download_url) || __('External ZIP', 'mxp-dev-tools');
            }
            return payload.plugin_slug || __('Plugin', 'mxp-dev-tools');
        }
        if (action === 'update_core_minor') { return 'WordPress'; }
        if (payload.target) {
            var option = $('.mxp-sm-change-target[data-action="' + action + '"] option[value="' + selectorValue(payload.target) + '"]').text();
            return option || payload.target;
        }
        return operationLabel(action);
    }


    function renderPlan(action, siteKey, confirmation, plan, payload) {
        pendingConfirmations[action] = { confirmation: confirmation, payload: payload || { mode: 'execute' } };
        var planData = plan && plan.plan ? plan.plan : plan;
        var lines = [];
        if (planData && typeof planData === 'object') {
            Object.keys(planData).forEach(function(key) {
                var value = planData[key];
                if (typeof value !== 'object') {
                    lines.push('<li><span>' + escapeHtml(detailLabel(key)) + '</span><strong>' + escapeHtml(readableValue(value)) + '</strong></li>');
                }
            });
        }
        $('#mxp-sm-change-plan').prop('hidden', false).html(
            __('<h4>Preflight Results</h4>', 'mxp-dev-tools') +
            '<ul>' + (lines.length ? lines.join('') : __('<li>Ready to run; no additional fields were returned.</li>', 'mxp-dev-tools')) + '</ul>' +
            '<button type="button" class="button button-primary mxp-sm-change-confirm" data-site="' + escapeHtml(siteKey) + '" data-action="' + escapeHtml(action) + __('">Confirm and Run</button>', 'mxp-dev-tools')
        );
        focusSelector('#mxp-sm-change-plan');
    }

    function collectBatchItems(siteKey) {
        var items = [];
        $('.mxp-sm-batch-select:checked').each(function() {
            var target = String($(this).data('target') || '');
            var $action = $('.mxp-sm-row-action[data-target="' + selectorValue(target) + '"]');
            var action = String($action.val() || '');
            if (!target || !action) { return; }
            items.push({ site_key: siteKey, action: action, target: target, label: String($action.data('label') || target), payload: { mode: 'dry_run', target: target } });
        });
        return items;
    }

    function updateBatchControls() {
        var selected = collectBatchItems(selectedSiteKey).length;
        $('.mxp-sm-selected-count').text(__('Selected ', 'mxp-dev-tools') + selected + __(' actions', 'mxp-dev-tools'));
        $('.mxp-sm-batch-plan').prop('disabled', selected === 0).text(selected > 0 ? __('Preflight and prepare ', 'mxp-dev-tools') + selected + __(' selected items', 'mxp-dev-tools') : __('Select Items to Run First', 'mxp-dev-tools'));
        $('.mxp-sm-batch-select').each(function() {
            var target = String($(this).data('target') || '');
            var checked = $(this).is(':checked');
            var hasAction = !!$('.mxp-sm-row-action[data-target="' + selectorValue(target) + '"]').val();
            var $button = $('.mxp-sm-row-add[data-target="' + selectorValue(target) + '"]');
            $button.prop('disabled', !hasAction).text(hasAction ? (checked ? __('Added', 'mxp-dev-tools') : __('Add to Batch', 'mxp-dev-tools')) : __('No Actions Available', 'mxp-dev-tools'));
            $(this).closest('tr').toggleClass('mxp-sm-row-selected', checked);
        });
    }

    function planSummary(plan) {
        var planData = plan && plan.plan ? plan.plan : plan;
        if (!planData || typeof planData !== 'object') { return ''; }
        var parts = [];
        ['name', 'target', 'current_version', 'new_version', 'requested_active'].forEach(function(key) {
            if (planData[key] !== undefined && planData[key] !== '') {
                parts.push(key + ': ' + planData[key]);
            }
        });
        return parts.join(' / ');
    }

    function renderBatchPlan(siteKey, planned) {
        pendingBatch = planned;
        var rows = planned.map(function(item, index) {
            return '<tr><td>' + escapeHtml(index + 1) + '</td><td>' + escapeHtml(operationLabel(item.action)) + '</td><td><strong>' + escapeHtml(item.label) + '</strong><br><code>' + escapeHtml(item.target) + '</code></td><td>' + escapeHtml(planSummary(item.plan) || __('Ready to run', 'mxp-dev-tools')) + '</td></tr>';
        }).join('');
        $('#mxp-sm-change-plan').prop('hidden', false).html(
            __('<h4>Batch Preflight Results</h4><p>Will run ', 'mxp-dev-tools') + escapeHtml(planned.length) + __(' actions in sequence; each action has received its corresponding server confirmation token.</p>', 'mxp-dev-tools') +
            __('<table class="widefat striped"><thead><tr><th>#</th><th>Action</th><th>Target</th><th>Summary</th></tr></thead><tbody>', 'mxp-dev-tools') + rows + '</tbody></table>' +
            '<button type="button" class="button button-primary mxp-sm-batch-confirm" data-site="' + escapeHtml(siteKey) + __('">Confirm and Run Selected Items</button>', 'mxp-dev-tools')
        );
        focusSelector('#mxp-sm-change-plan');
    }

    function renderDetail() {
        var site = selectedSite();
        if (!site) { return __('<section class="mxp-sm-panel"><h2>Site Details</h2><p class="description">Select a site to view its details.</p></section>', 'mxp-dev-tools'); }
        var siteEvents = (state.events || []).filter(function(event) { return !event.site_key || event.site_key === site.site_key; }).slice(0, 8);
        var siteJobs = (state.jobs || []).filter(function(job) { return !job.site_id || parseInt(job.site_id, 10) === parseInt(site.id, 10); }).slice(0, 8);
        return '<section class="mxp-sm-detail-panel" id="mxp-sm-detail">' +
            __('<div class="mxp-sm-detail-hero"><div><p class="mxp-sm-kicker">Site Details</p><h2>', 'mxp-dev-tools') + escapeHtml(site.site_name || site.site_key) + '</h2><code>' + escapeHtml(site.site_url) + '</code></div>' +
            '<div class="mxp-sm-status-stack">' + statusBadge(site.status) + statusBadge(site.pair_status) + '<span class="mxp-sm-credential">credential: ' + escapeHtml(site.credential_status || 'unknown') + '</span></div></div>' +
            __('<div class="mxp-sm-section"><h3>Health Summary</h3>', 'mxp-dev-tools') + renderHealth(site) + '</div>' +
            __('<div class="mxp-sm-two-col"><div class="mxp-sm-section"><h3>Site Information</h3>', 'mxp-dev-tools') + renderMetadataForm(site) + __('</div><div class="mxp-sm-section"><h3>Recent Jobs</h3>', 'mxp-dev-tools') + renderJobs(siteJobs) + '</div></div>' +
            __('<div class="mxp-sm-section"><h3>Remote Actions</h3>', 'mxp-dev-tools') + renderRemoteActions(site) + '</div>' +
            __('<div class="mxp-sm-section"><h3>Change Actions</h3><p class="description">The plugin supports table-based batch preflight checks and one-time confirmation; high-risk actions still require a server confirmation token first to prevent accidental execution.</p>', 'mxp-dev-tools') + renderChangeControls(site) + '</div>' +
            __('<div class="mxp-sm-section"><h3>Recent Events</h3>', 'mxp-dev-tools') + renderEvents(siteEvents) + '</div>' +
            '</section>';
    }

    function renderNotice() {
        var current = notice || { type: 'info', message: '' };
        return '<div id="mxp-sm-notice" class="mxp-sm-notice mxp-sm-notice-' + escapeHtml(current.type) + '"' + (current.message ? '' : ' hidden') + '>' + escapeHtml(current.message) + '</div>';
    }

    function outputItemsTable(items) {
        items = Array.isArray(items) ? items : [];
        if (!items.length) { return ''; }
        return __('<table class="widefat striped mxp-sm-result-table"><thead><tr><th>Result</th><th>Action</th><th>Target</th><th>Job</th><th>Details</th></tr></thead><tbody>', 'mxp-dev-tools') +
            items.map(function(item) {
                return '<tr><td>' + resultBadge(item) + '</td><td>' + escapeHtml(operationLabel(item.action || '')) + '</td><td>' + escapeHtml(item.label || item.target || '') + '</td><td>' + (item.job_id ? '#' + escapeHtml(item.job_id) : '—') + '</td><td>' + escapeHtml(item.message || '') + '</td></tr>';
            }).join('') + '</tbody></table>';
    }

    function batchOutputPanel(title, results, help) {
        var okCount = results.filter(function(item) { return item.ok !== false; }).length;
        return { title: title, lead: __('Succeeded ', 'mxp-dev-tools') + okCount + __(' of ', 'mxp-dev-tools') + results.length + __(' actions.', 'mxp-dev-tools'), items: results, help: help };
    }

    function pairingOutputPanel(res) {
        var pairing = res && res.pairing ? res.pairing : {};
        return {
            title: __('Import Complete, Pairing Incomplete', 'mxp-dev-tools'),
            lead: __('Site settings were saved, but pairing is incomplete.', 'mxp-dev-tools'),
            items: [{ ok: false, action: 'pair', label: res && res.site_key ? res.site_key : __('Target site', 'mxp-dev-tools'), message: pairing.message || __('Pairing is incomplete.', 'mxp-dev-tools') }],
            help: __('After fixing connection, HTTPS, Agent version, or permission issues, retry pairing in the site details.', 'mxp-dev-tools')
        };
    }

    function renderOutputPanel() {
        if (!outputPanel) { return ''; }
        var html = '<section class="mxp-sm-output" tabindex="-1"><h3>' + escapeHtml(outputPanel.title) + '</h3>';
        if (outputPanel.lead) { html += '<p class="mxp-sm-output-lead">' + escapeHtml(outputPanel.lead) + '</p>'; }
        if (outputPanel.items) {
            html += outputItemsTable(outputPanel.items);
        } else {
            html += '<textarea readonly>' + escapeHtml(outputPanel.body || '') + '</textarea>';
        }
        html += '<p class="description">' + escapeHtml(outputPanel.help || '') + '</p></section>';
        return html;
    }


    function render() {
        var app = document.getElementById('mxp-sm-app') || document.getElementById('site_table');
        if (!app) { return; }
        app.innerHTML =
            __('<div class="mxp-sm-toolbar"><button type="button" id="import_site" class="button import">Import and Pair Site</button><button type="button" id="export_site" class="button export">Export This Site\'s Settings</button><button type="button" id="reset_site_passkey" class="button reset">Reset Site Key</button><button type="button" id="mxp-sm-refresh" class="button">Refresh</button></div>', 'mxp-dev-tools') +
            renderNotice() + renderOutputPanel() + renderSummary() +
            '<section class="mxp-sm-panel"><h2>Sites</h2>' + renderSiteTable() + '</section>' +
            renderDetail() +
            '<section class="mxp-sm-panel"><h2>Job Center</h2>' + renderJobs(state.jobs) + '</section>' +
            '<section class="mxp-sm-panel"><h2>Audit Events</h2>' + renderEvents(state.events) + '</section>';
        var site = siteByKey(selectedSiteKey);
        if (site) { $('.mxp-sm-env').val(site.environment || 'unknown'); }
        if ($('#mxp_table').length && $.fn.DataTable && !$.fn.DataTable.isDataTable('#mxp_table')) {
            $('#mxp_table').DataTable({ paging: false, ordering: true });
        }
        updateBatchControls();
    }

    function submit_login_form(mdt_access_token, hmac, target_url) {
        var url;
        try { url = new URL(String(target_url || '')); } catch (e) { showNotice('error', __('The target site URL is invalid.', 'mxp-dev-tools')); return; }
        if (url.protocol !== 'https:' && url.protocol !== 'http:') { showNotice('error', __('The target site URL protocol is not supported.', 'mxp-dev-tools')); return; }
        if (!url.pathname.endsWith('/')) { url.pathname += '/'; }
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = url.href;
        form.target = '_blank';
        [['mdt_access_token', mdt_access_token], ['hmac', hmac]].forEach(function(pair) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = pair[0];
            input.value = String(pair[1] || '');
            form.appendChild(input);
        });
        document.body.appendChild(form);
        form.submit();
        window.setTimeout(function() { if (form.parentNode) { form.parentNode.removeChild(form); } }, 0);
    }

    function copyTextToClipboard(text) {
        var value = String(text || '');
        outputPanel = { title: __('Export Data for This Site', 'mxp-dev-tools'), body: value, help: __('Export string generated. Copy it and paste it into another Site Manager Hub to import.', 'mxp-dev-tools') };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(value).then(function() {
                showNotice('success', __('Export data copied to the clipboard.', 'mxp-dev-tools'));
                render();
                focusSelector('.mxp-sm-output');
            }, function() {
                showNotice('info', __('The browser blocked automatic copying. Copy it manually from the text box below.', 'mxp-dev-tools'));
                render();
                focusSelector('.mxp-sm-output');
            });
            return;
        }
        showNotice('info', __('Manually copy the export data from the text box below.', 'mxp-dev-tools'));
        render();
        focusSelector('.mxp-sm-output');
    }

    $(document).on('click', '#mxp-sm-refresh', function() { post('dashboard', 'current', null, { loadingText: __('Refreshing dashboard…', 'mxp-dev-tools'), successText: __('Dashboard updated.', 'mxp-dev-tools') }); });
    $(document).on('click', '.mxp-sm-detail', function() { selectedSiteKey = String($(this).data('site') || ''); render(); });
    $(document).on('click', '.mxp-sm-login', function() {
        var siteKey = String($(this).data('site') || '');
        var site = siteByKey(siteKey);
        if (site && site.site_url) {
            try {
                var target = new URL(String(site.admin_url || site.site_url), window.location.href);
                if (target.host === window.location.host) {
                    window.open(target.href, '_blank', 'noopener');
                    showNotice('success', __('Opened this site\'s admin.', 'mxp-dev-tools'));
                    return;
                }
            } catch (e) {}
        }
        post('login', siteKey, function(res) { submit_login_form(res.data.mdt_access_token, res.data.hmac, res.data.target_url); }, { loadingText: __('Generating login ticket…', 'mxp-dev-tools'), successText: __('Login ticket generated. Opening the target site.', 'mxp-dev-tools') });
    });
    $(document).on('click', '.mxp-sm-delete', function() {
        var siteKey = String($(this).data('site') || '');
        var name = String($(this).data('name') || siteKey);
        if (window.confirm(__('Remove site “', 'mxp-dev-tools') + name + __('”? This will delete the site settings and pairing credentials saved on the Hub, but will not delete the target site.', 'mxp-dev-tools'))) {
            post('delete', siteKey, null, { loadingText: __('Removing site…', 'mxp-dev-tools'), successText: __('Site removed.', 'mxp-dev-tools') });
        }
    });
    $(document).on('click', '#export_site', function() { post('export', 'current', function(res) { copyTextToClipboard(res.data); }, { loadingText: __('Generating export data…', 'mxp-dev-tools'), silent: true }); });
    $(document).on('click', '#import_site', function() {
        var siteInfo = window.prompt(__('Paste the site export data. Secure pairing will be attempted immediately after import:', 'mxp-dev-tools'));
        if (siteInfo) {
            post('import', siteInfo, function(res) {
                if (res.pairing && res.pairing.success) {
                    showNotice('success', __('Site imported and paired.', 'mxp-dev-tools'));
                    return;
                }
                showNotice('error', __('Site imported, but pairing is incomplete. Review the reason below and try again.', 'mxp-dev-tools'));
                outputPanel = pairingOutputPanel(res);
                render();
                focusSelector('.mxp-sm-output');
            }, { loadingText: __('Importing and pairing site…', 'mxp-dev-tools'), successText: __('Site imported.', 'mxp-dev-tools') });
        }
    });
    $(document).on('click', '#reset_site_passkey', function() {
        if (window.confirm(__('Reset the key for this site? Existing export strings will become invalid.', 'mxp-dev-tools'))) {
            post('reset', 'current', null, { loadingText: __('Resetting site key…', 'mxp-dev-tools'), successText: __('Site key reset.', 'mxp-dev-tools') });
        }
    });
    $(document).on('click', '.mxp-sm-save-metadata', function() {
        var tags = $('.mxp-sm-tags').val().split(',').map(function(tag) { return tag.trim(); }).filter(Boolean);
        post('metadata', JSON.stringify({ site_key: String($(this).data('site') || ''), environment: $('.mxp-sm-env').val(), tags: tags, client: $('.mxp-sm-client').val(), owner_note: $('.mxp-sm-note').val(), policy: { level2_enabled: true, production_level2: true } }), null, { loadingText: __('Saving site data…', 'mxp-dev-tools'), successText: __('Site data saved.', 'mxp-dev-tools') });
    });
    $(document).on('click', '.mxp-sm-pair', function() { post('pair', String($(this).data('site') || ''), null, { loadingText: __('Pairing Agent…', 'mxp-dev-tools'), successText: __('Agent paired.', 'mxp-dev-tools') }); });
    $(document).on('click', '.mxp-sm-unpair', function() {
        if (window.confirm(__('Revoke remote control pairing?', 'mxp-dev-tools'))) {
            post('unpair', String($(this).data('site') || ''), null, { loadingText: __('Revoking pairing…', 'mxp-dev-tools'), successText: __('Pairing revoked.', 'mxp-dev-tools') });
        }
    });
    $(document).on('click', '.mxp-sm-remote', function() {
        var button = this;
        var action = String($(button).data('action') || '');
        var siteKey = String($(button).data('site') || '');
        setLoading(button, true);
        post('remote_action', JSON.stringify({ site_key: siteKey, remote_action: action, payload: {} }), function(res) {
            if (action === 'issue_login_ticket' && res.ticket) {
                var ticketUrl;
                try { ticketUrl = new URL(String(res.ticket.target_url || '')); } catch (e) { showNotice('error', __('The login ticket target URL is invalid.', 'mxp-dev-tools')); return; }
                if (ticketUrl.protocol !== 'https:') { showNotice('error', __('Remote login tickets require an HTTPS target.', 'mxp-dev-tools')); return; }
                submit_login_form(res.ticket.mdt_access_token, res.ticket.hmac, res.ticket.target_url);
            }
        }, {
            loadingText: __('Running ', 'mxp-dev-tools') + actionLabel(action) + '…',
            successText: actionLabel(action) + __(' completed.', 'mxp-dev-tools'),
            error: function(res) {
                showActionFeedback(button, 'error', actionLabel(action) + __(' failed: ', 'mxp-dev-tools') + (res.msg || __('Request failed', 'mxp-dev-tools')), responseDetails(res, action));
            },
            complete: function(res, ok) {
                setLoading(liveActionButton('.mxp-sm-remote', siteKey, action, button), false);
                if (ok) {
                    showActionFeedback(liveActionButton('.mxp-sm-remote', siteKey, action, button), 'success', actionLabel(action) + __(' completed.', 'mxp-dev-tools'), responseDetails(res, action));
                }
            }
        });
    });
    $(document).on('change', '.mxp-sm-batch-toggle', function() {
        $('.mxp-sm-batch-select:not(:disabled)').prop('checked', $(this).is(':checked'));
        updateBatchControls();
    });
    $(document).on('change', '.mxp-sm-batch-select', updateBatchControls);
    $(document).on('change', '.mxp-sm-row-action', function() {
        var target = String($(this).data('target') || '');
        var hasAction = !!$(this).val();
        $('.mxp-sm-batch-select[data-target="' + selectorValue(target) + '"]').prop('disabled', !hasAction).prop('checked', false);
        updateBatchControls();
    });
    $(document).on('click', '.mxp-sm-row-add', function() {
        var target = String($(this).data('target') || '');
        var $checkbox = $('.mxp-sm-batch-select[data-target="' + selectorValue(target) + '"]');
        if ($checkbox.prop('disabled')) { return; }
        $checkbox.prop('checked', !$checkbox.is(':checked'));
        updateBatchControls();
    });
    $(document).on('click', '.mxp-sm-batch-plan', async function() {
        var button = this;
        var siteKey = String($(button).data('site') || '');
        var items = collectBatchItems(siteKey);
        if (!items.length) {
            showNotice('error', __('Select at least one plugin action.', 'mxp-dev-tools'));
            return;
        }
        setLoading(button, true);
        showNotice('info', __('Running batch preflight for ', 'mxp-dev-tools') + items.length + __(' actions…', 'mxp-dev-tools'));
        try {
            var planned = [];
            for (var i = 0; i < items.length; i++) {
                var item = items[i];
                var res = await ajaxRequest('remote_action', JSON.stringify({ site_key: siteKey, remote_action: item.action, payload: item.payload }));
                if (!res.confirmation) { throw { msg: __('Preflight confirmation data is missing.', 'mxp-dev-tools'), item: item, response: res }; }
                item.confirmation = res.confirmation;
                item.plan = res.plan || {};
                planned.push(item);
            }
            showNotice('success', __('Batch preflight complete. Confirm to proceed.', 'mxp-dev-tools'));
            render();
            renderBatchPlan(siteKey, planned);
        } catch (err) {
            showNotice('error', (err && err.msg ? err.msg : __('Batch preflight failed.', 'mxp-dev-tools')));
            showActionFeedback(button, 'error', __('Batch preflight failed', 'mxp-dev-tools'), err && err.response ? responseDetails(err.response) : {});
        } finally {
            setLoading(button, false);
        }
    });
    $(document).on('click', '.mxp-sm-batch-confirm', async function() {
        var button = this;
        var siteKey = String($(button).data('site') || '');
        if (!pendingBatch.length) {
            showActionFeedback(button, 'error', __('Confirmation data has expired. Run the preflight again.', 'mxp-dev-tools'), {});
            return;
        }
        setLoading(button, true);
        showNotice('info', __('Running batch actions…', 'mxp-dev-tools'));
        var results = [];
        var currentItem = null;
        try {
            for (var i = 0; i < pendingBatch.length; i++) {
                currentItem = pendingBatch[i];
                var payload = $.extend({}, currentItem.payload, { mode: 'execute', confirmation_token: currentItem.confirmation.token });
                var res = await ajaxRequest('remote_action', JSON.stringify({ site_key: siteKey, remote_action: currentItem.action, payload: payload }));
                results.push({ label: currentItem.label, action: currentItem.action, ok: true, job_id: res.job_id || 0, message: __('Completed', 'mxp-dev-tools') });
            }
            pendingBatch = [];
            outputPanel = batchOutputPanel(__('Batch Actions Complete', 'mxp-dev-tools'), results, __('Selected actions were run in sequence. Resync Inventory for the latest status.', 'mxp-dev-tools'));
            showNotice('success', __('Batch actions completed.', 'mxp-dev-tools'));
            render();
            focusSelector('.mxp-sm-output');
        } catch (err) {
            results.push({ label: currentItem ? currentItem.label : '', action: currentItem ? currentItem.action : '', ok: false, message: err && err.msg ? err.msg : __('Execution failed', 'mxp-dev-tools') });
            outputPanel = batchOutputPanel(__('Batch Actions Interrupted', 'mxp-dev-tools'), results, __('Remaining actions were stopped. Review the error and run the preflight again.', 'mxp-dev-tools'));
            showNotice('error', err && err.msg ? err.msg : __('Batch actions failed.', 'mxp-dev-tools'));
            render();
            focusSelector('.mxp-sm-output');
        } finally {
            setLoading(button, false);
        }
    });
    $(document).on('click', '.mxp-sm-change-preview', function() {
        var button = this;
        var action = String($(button).data('action') || '');
        var siteKey = String($(button).data('site') || '');
        var payload = changePayloadFor(action, 'dry_run');
        if (action === 'install_plugin' && payload.source_type === 'zip_url' && !payload.download_url) {
            showNotice('error', __('Enter the external ZIP download URL first.', 'mxp-dev-tools'));
            focusSelector('.mxp-sm-install-plugin-url');
            return;
        }
        if (action === 'install_plugin' && payload.source_type === 'zip_url' && !zipUrlLooksValid(payload.download_url)) {
            showNotice('error', __('Enter an http/https download URL with a path ending in .zip.', 'mxp-dev-tools'));
            focusSelector('.mxp-sm-install-plugin-url');
            return;
        }
        if (action === 'install_plugin' && payload.source_type !== 'zip_url' && !payload.plugin_slug) {
            showNotice('error', __('Enter the WordPress.org plugin slug first.', 'mxp-dev-tools'));
            focusSelector('.mxp-sm-install-plugin-slug');
            return;
        }
        setLoading(button, true);
        post('remote_action', JSON.stringify({ site_key: siteKey, remote_action: action, payload: payload }), function(res) {
            if (!res.confirmation) {
                showNotice('error', __('Preflight completed, but no confirmation data was received. Refresh and try again.', 'mxp-dev-tools'));
                showActionFeedback(liveActionButton('.mxp-sm-change-preview', siteKey, action, button), 'error', __('Preflight confirmation data is missing.', 'mxp-dev-tools'), responseDetails(res));
                return;
            }
            renderPlan(action, siteKey, res.confirmation, res.plan || {}, payload);
        }, {
            loadingText: __('Generating change preview…', 'mxp-dev-tools'),
            successText: __('Preview complete. Changes will only be applied after confirmation.', 'mxp-dev-tools'),
            noRender: true,
            error: function(res) {
                showActionFeedback(button, 'error', __('Preview failed:', 'mxp-dev-tools') + (res.msg || __('Request failed', 'mxp-dev-tools')), responseDetails(res));
            },
            complete: function() {
                setLoading(button, false);
            }
        });
    });
    $(document).on('click', '.mxp-sm-change-confirm', function() {
        var button = this;
        var action = String($(button).data('action') || '');
        var siteKey = String($(button).data('site') || '');
        var stored = pendingConfirmations[action] || {};
        var payload = $.extend({}, stored.payload || {});
        payload.mode = 'execute';
        payload.confirmation_token = stored.confirmation && stored.confirmation.token ? stored.confirmation.token : '';
        if (!payload.confirmation_token) {
            showActionFeedback(button, 'error', __('Confirmation data has expired. Run the preflight again.', 'mxp-dev-tools'), {});
            return;
        }
        setLoading(button, true);
        post('remote_action', JSON.stringify({ site_key: siteKey, remote_action: action, payload: payload }), function() {
            pendingConfirmations[action] = null;
        }, {
            loadingText: __('Applying changes…', 'mxp-dev-tools'),
            successText: __('Changes applied.', 'mxp-dev-tools'),
            error: function(res) {
                showActionFeedback(button, 'error', __('Changes failed:', 'mxp-dev-tools') + (res.msg || __('Request failed', 'mxp-dev-tools')), responseDetails(res));
            },
            complete: function(res, ok) {
                setLoading(liveActionButton('.mxp-sm-change-confirm', siteKey, action, button), false);
                if (ok) {
                    outputPanel = batchOutputPanel(__('Changes applied', 'mxp-dev-tools'), [{ ok: true, action: action, label: changeResultLabel(action, payload), job_id: res && res.job_id ? res.job_id : 0, message: __('Completed', 'mxp-dev-tools') }], __('The latest status has been saved. To refresh the asset list, run “Load Asset Information” again.', 'mxp-dev-tools'));
                    render();
                    focusSelector('.mxp-sm-output');
                }
            }
        });
    });
    $(document).on('change', '.mxp-sm-install-source', function() {
        var source = String($(this).val() || 'wordpress_org');
        $('.mxp-sm-install-wordpress-org').prop('hidden', source !== 'wordpress_org');
        $('.mxp-sm-install-zip-url').prop('hidden', source !== 'zip_url');
    });

    $(document).ready(function() { render(); });
})(jQuery);
