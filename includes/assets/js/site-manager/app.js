(function($) {
    var config = window.MXPSiteManager || {};
    var state = config.dashboard || { summary: {}, sites: [], events: [], jobs: [], policy: {}, capabilities: {} };
    var selectedSiteKey = '';
    var notice = null;
    var outputPanel = null;
    var pendingConfirmations = {};
    var pendingBatch = [];

    var actionHelp = {
        heartbeat: '更新連線狀態與基本健康資料。',
        capabilities: '重新確認 Agent 支援的操作清單。',
        inventory: '抓取 WordPress、PHP、外掛、佈景與更新資訊。',
        refresh_snapshot: '要求遠端站重新整理完整快照。',
        clear_object_cache: '清除目標站物件快取。',
        flush_rewrite_rules: '重建 permalink rewrite rules。',
        trigger_cron: '觸發一次 WP-Cron，讓排程可立即被處理。',
        rotate_pair_credential: '輪替 Hub 與 Agent 的控制密鑰。',
        issue_login_ticket: '產生一次性登入票券並開啟目標站。',
        install_plugin: '從 WordPress.org slug 或外部 ZIP URL 安裝外掛；可選擇安裝後立即啟用。',
        update_plugin: '預覽並更新指定外掛。',
        update_theme: '預覽並更新指定佈景。',
        update_core_minor: '預覽並更新 WordPress 小版本。',
        activate_plugin: '預覽並啟用指定外掛。',
        deactivate_plugin: '預覽並停用指定外掛。'
    };

    var actionLabels = {
        heartbeat: '連線檢查',
        capabilities: '能力檢查',
        inventory: '讀取資產資訊',
        refresh_snapshot: '更新完整快照',
        clear_object_cache: '清除物件快取',
        flush_rewrite_rules: '重建固定網址規則',
        trigger_cron: '觸發 WP-Cron',
        rotate_pair_credential: '輪替控制密鑰',
        issue_login_ticket: '產生登入票券',
        install_plugin: '新增外掛',
        update_plugin: '更新外掛',
        update_theme: '更新佈景',
        update_core_minor: '更新 WordPress',
        activate_plugin: '啟用外掛',
        deactivate_plugin: '停用外掛',
        pair: '配對 Agent'
    };

    var detailLabels = {
        action: '操作',
        job_id: '工作編號',
        site_key: '站台識別',
        time: '時間',
        flushed: '清除結果',
        spawned: '排程觸發',
        issued: '票券產生',
        target_url: '目標網址',
        unsupported: '不支援',
        error: '錯誤',
        http_status: 'HTTP 狀態',
        response: '回應內容',
        dry_run: '預檢',
        plan: '執行計畫',
        target: '目標',
        name: '名稱',
        version: '版本',
        plugin_slug: '外掛 slug',
        plugin_file: '外掛檔案',
        installed_file: '已安裝檔案',
        download_source: '安裝來源',
        already_installed: '已安裝',
        activate_after_install: '安裝後啟用',
        file_mod_allowed: '允許檔案操作',
        installed: '已完成安裝',
        activated: '已完成啟用',
        current_active: '目前啟用狀態',
        requested_active: '要求啟用狀態',
        after_active: '執行後啟用狀態',
        changed: '已變更',
        before: '執行前',
        after_version: '執行後版本',
        message: '說明',
        source_type: '來源類型',
        download_url: 'ZIP 下載網址',
        download_host: '下載主機',
        expected_slug: '預期 slug',
        detected_file: '偵測到的外掛檔案',
        detected_files: '偵測到的外掛檔案'
    };


    var actionGroups = [
        { title: '狀態同步', description: '讀取或更新遠端狀態，不改變站台設定。', actions: ['heartbeat', 'capabilities', 'inventory', 'refresh_snapshot'] },
        { title: '維護工具', description: '可立即執行的日常維護操作。', actions: ['clear_object_cache', 'flush_rewrite_rules', 'trigger_cron', 'rotate_pair_credential', 'issue_login_ticket'] }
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
        return value ? '是' : '否';
    }

    function summarizeSnapshot(snapshot) {
        if (!snapshot || typeof snapshot !== 'object') { return ''; }
        var plugins = snapshot.plugins || {};
        var themes = snapshot.themes || {};
        var parts = [];
        if (snapshot.wp_version) { parts.push('WordPress ' + snapshot.wp_version); }
        if (snapshot.php_version) { parts.push('PHP ' + snapshot.php_version); }
        if (plugins.total !== undefined) { parts.push('外掛 ' + plugins.total + ' 個'); }
        if (plugins.updates !== undefined) { parts.push('外掛需更新 ' + plugins.updates + ' 個'); }
        if (themes.updates !== undefined) { parts.push('佈景需更新 ' + themes.updates + ' 個'); }
        if (snapshot.captured_at) { parts.push('擷取 ' + snapshot.captured_at); }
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
            rows.push({ type: 'WordPress', name: '核心程式', current: snapshot.wp_version, next: '有可用更新' });
        }
        if (Array.isArray(plugins.items)) {
            plugins.items.forEach(function(plugin) {
                if (plugin && plugin.update_version) {
                    rows.push({ type: '外掛', name: itemName(plugin), current: plugin.version, next: plugin.update_version });
                }
            });
        }
        if (Array.isArray(themes.items)) {
            themes.items.forEach(function(theme) {
                if (theme && theme.update_version) {
                    rows.push({ type: '佈景', name: itemName(theme), current: theme.version, next: theme.update_version });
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
            '<p class="mxp-sm-output-lead">已完成「' + escapeHtml(operationLabel(action || (res && res.remote_action) || '')) + '」，下方是這次快照整理後的可讀摘要。</p>' +
            '<div class="mxp-sm-info-grid">' +
            infoTile('WordPress', snapshot.wp_version, snapshot.core_update_available === true ? '有核心更新' : '無核心更新') +
            infoTile('PHP', snapshot.php_version, 'Runtime') +
            infoTile('資料庫', snapshot.db_version, 'DB') +
            infoTile('Site Manager', snapshot.site_manager_version, 'Agent') +
            infoTile('啟用佈景', itemName(theme, '—'), theme.version ? '版本 ' + theme.version : theme.stylesheet || '') +
            infoTile('擷取時間', snapshot.captured_at, 'Agent 回報') +
            '</div>' +
            '<div class="mxp-sm-info-grid mxp-sm-snapshot-counts">' +
            infoTile('外掛總數', readableCount(plugins.total), '啟用 ' + readableCount(plugins.active) + ' / 停用 ' + readableCount(plugins.inactive)) +
            infoTile('外掛更新', readableCount(plugins.updates), '需要處理') +
            infoTile('佈景總數', readableCount(themes.total), '已安裝') +
            infoTile('佈景更新', readableCount(themes.updates), '需要處理') +
            infoTile('WP-Cron', snapshot.cron_disabled === true ? '已停用' : '啟用', snapshot.cron_disabled === true ? '需確認排程替代方案' : '可由 WordPress 觸發') +
            infoTile('檔案修改', snapshot.file_mods_disabled === true ? '已停用' : '允許', snapshot.file_mods_disabled === true ? '後台不可直接安裝/更新' : '可透過後台變更') +
            infoTile('時區', snapshot.timezone, '站台設定') +
            infoTile('語系', snapshot.locale, '站台設定') +
            '</div>';
        if (rows.length) {
            html += '<h4>可用更新</h4><table class="widefat striped mxp-sm-result-table"><thead><tr><th>類型</th><th>項目</th><th>目前版本</th><th>可更新至</th></tr></thead><tbody>' +
                rows.map(function(row) {
                    return '<tr><td>' + escapeHtml(row.type) + '</td><td>' + escapeHtml(row.name) + '</td><td>' + escapeHtml(versionText(row.current)) + '</td><td>' + escapeHtml(versionText(row.next)) + '</td></tr>';
                }).join('') + '</tbody></table>';
        } else {
            html += '<p class="mxp-sm-empty-result">本次快照沒有回報 WordPress、外掛或佈景可用更新。</p>';
        }
        html += '<ul class="mxp-sm-result-meta">';
        if (res && res.job_id) { html += '<li><span>工作編號</span><strong>#' + escapeHtml(res.job_id) + '</strong></li>'; }
        html += '<li><span>操作</span><strong>' + escapeHtml(operationLabel(action || (res && res.remote_action) || '')) + '</strong></li></ul></div>';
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
            if (value.some(function(item) { return item && typeof item === 'object'; })) { return value.length + ' 筆資料'; }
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
                $button.find('strong').first().text('處理中…');
                $button.find('span').first().text('請稍候，不要重複點擊。');
            } else {
                $button.text('處理中…');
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
                    showNotice('success', options.successText || res.msg || '已完成。');
                }
                if (!options.noRender) { render(); }
                if (done) { done(res); }
            } else {
                showNotice('error', res && res.msg ? res.msg : '請求失敗。');
                if (options.error) { options.error(res || {}); }
            }
            if (options.complete) { options.complete(res || {}, ok); }
        }).fail(function(xhr) {
            var res = { code: xhr && xhr.status ? xhr.status : 0, msg: '請求失敗，請稍後重試。', summary: {} };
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
                reject(res || { code: 0, msg: '請求失敗。' });
            }).fail(function(xhr) {
                var res = { code: xhr && xhr.status ? xhr.status : 0, msg: '請求失敗，請稍後重試。', summary: {} };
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
            summaryCard('總站數', s.total, '已匯入') +
            summaryCard('健康', s.ok, 'OK') +
            summaryCard('需注意', s.warning, 'warning') +
            summaryCard('需更新', s.updates, '外掛/佈景') +
            summaryCard('已配對', s.paired, '可遠端控制') +
            summaryCard('失敗工作', s.failed_jobs, '需檢查') +
            '</div>';
    }

    function renderSiteTable() {
        var sites = state.sites || [];
        if (!sites.length) {
            return '<p class="description">尚未匯入任何網站設定。</p>';
        }
        var html = '<table id="mxp_table" class="widefat striped mxp-sm-sites"><thead><tr>' +
            '<th>站台</th><th>狀態</th><th>環境</th><th>更新</th><th>配對</th><th>最後同步</th><th>操作</th>' +
            '</tr></thead><tbody>';
        sites.forEach(function(site) {
            html += '<tr data-site="' + escapeHtml(site.site_key) + '">' +
                '<td><strong>' + escapeHtml(site.site_name || site.site_key) + '</strong><br><code>' + escapeHtml(site.site_url) + '</code></td>' +
                '<td>' + statusBadge(site.status) + '</td>' +
                '<td>' + escapeHtml(site.environment || 'unknown') + '</td>' +
                '<td>' + escapeHtml(site.plugin_updates || 0) + '</td>' +
                '<td>' + statusBadge(site.pair_status || 'unpaired') + '</td>' +
                '<td>' + escapeHtml(site.last_refresh || site.last_heartbeat || '') + '</td>' +
                '<td><button type="button" class="button mxp-sm-detail" data-site="' + escapeHtml(site.site_key) + '">查看</button> ' +
                '<button type="button" class="button mxp-sm-login" data-site="' + escapeHtml(site.site_key) + '">登入</button> ' +
                '<button type="button" class="button mxp-sm-delete" data-site="' + escapeHtml(site.site_key) + '" data-name="' + escapeHtml(site.site_name || site.site_key) + '">移除</button></td>' +
                '</tr>';
        });
        html += '</tbody></table>';
        return html;
    }

    function eventLabel(event) {
        var labels = {
            remote_job_completed: '遠端工作完成',
            remote_job_failed: '遠端工作失敗',
            remote_job_created: '建立遠端工作',
            pair_created: '配對完成',
            pair_failed: '配對失敗',
            site_imported: '站台匯入',
            metadata_updated: '資料更新',
            pair_revoked: '配對撤銷'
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
        return '<span class="mxp-sm-badge mxp-sm-badge-' + (ok ? 'success' : 'failed') + '">' + (ok ? '成功' : '失敗') + '</span>';
    }

    function renderEvents(events) {
        events = events || [];
        if (!events.length) { return '<p class="description">尚無事件。</p>'; }
        return '<ul class="mxp-sm-timeline">' + events.map(function(event) {
            return '<li><time>' + escapeHtml(event.created_at) + '</time><strong>' + escapeHtml(eventLabel(event)) + '</strong><small>' + escapeHtml(event.site_key || '') + '</small></li>';
        }).join('') + '</ul>';
    }

    function renderJobs(jobs) {
        jobs = jobs || [];
        if (!jobs.length) { return '<p class="description">尚無工作紀錄。</p>'; }
        return '<table class="widefat striped mxp-sm-jobs"><thead><tr><th>ID</th><th>操作</th><th>狀態</th><th>建立時間</th></tr></thead><tbody>' + jobs.map(function(job) {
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
            infoTile('資料庫', snapshot.db_version, 'DB') +
            infoTile('PHP', snapshot.php_version, 'Runtime') +
            infoTile('Site Manager', snapshot.site_manager_version || site.agent_version, 'Agent') +
            infoTile('外掛', (plugins.active || 0) + '/' + (plugins.total || 0), '需更新 ' + (plugins.updates || 0)) +
            infoTile('佈景', theme.name || theme.stylesheet, theme.version || '') +
            infoTile('最後同步', site.last_refresh || site.last_heartbeat, '') +
            '</div>';
    }

    function renderMetadataForm(site) {
        var tags = Array.isArray(site.tags) ? site.tags.join(', ') : '';
        return '<div class="mxp-sm-form-grid">' +
            '<label>環境<select class="mxp-sm-env"><option value="unknown">未分類</option><option value="production">production</option><option value="staging">staging</option><option value="development">development</option></select></label>' +
            '<label>標籤<input type="text" class="mxp-sm-tags" value="' + escapeHtml(tags) + '" placeholder="maintenance, vip"></label>' +
            '<label>客戶<input type="text" class="mxp-sm-client" value="' + escapeHtml(site.client || '') + '" placeholder="客戶名稱"></label>' +
            '<label class="mxp-sm-wide">備註<textarea class="mxp-sm-note" placeholder="維運注意事項">' + escapeHtml(site.owner_note || '') + '</textarea></label>' +
            '</div><button type="button" class="button button-primary mxp-sm-save-metadata" data-site="' + escapeHtml(site.site_key) + '">儲存站台資料</button>';
    }

    function actionButton(site, action, def, className) {
        return '<button type="button" class="button ' + escapeHtml(className || 'mxp-sm-remote') + '" data-action="' + escapeHtml(action) + '" data-site="' + escapeHtml(site.site_key) + '">' +
            '<strong>' + escapeHtml(actionLabel(action)) + '</strong><span>' + escapeHtml(actionHelp[action] || '') + '</span></button>';
    }

    function renderRemoteActions(site) {
        if (!site || !site.actions) { return ''; }
        var html = '';
        if (site.actions.pair) {
            html += '<div class="mxp-sm-action-group"><h4>連線</h4><p>匯入網站設定會自動配對；若目標站暫時連不上或安全檢查未通過，才需要在這裡重新嘗試。</p><div class="mxp-sm-action-list"><button type="button" class="button button-primary mxp-sm-pair" data-site="' + escapeHtml(site.site_key) + '">重新配對 Agent</button></div></div>';
            return html;
        }
        var remote = site.actions.remote || {};
        if (site.actions.unpair) {
            html += '<div class="mxp-sm-detail-actions"><button type="button" class="button mxp-sm-unpair" data-site="' + escapeHtml(site.site_key) + '">撤銷配對</button></div>';
        }
        actionGroups.forEach(function(group) {
            var items = group.actions.filter(function(action) { return !!remote[action]; });
            if (!items.length) { return; }
            html += '<div class="mxp-sm-action-group"><h4>' + escapeHtml(group.title) + '</h4><p>' + escapeHtml(group.description) + '</p><div class="mxp-sm-action-list">' +
                items.map(function(action) { return actionButton(site, action, remote[action], 'mxp-sm-remote mxp-sm-action-card'); }).join('') +
                '</div></div>';
        });
        return html || '<p class="description">此站已配對，但 Agent 尚未回報可操作功能。請先執行 Capabilities 或 Inventory。</p>';
    }

    function optionList(items, key, labelKey, filterFn) {
        items = Array.isArray(items) ? items : [];
        if (filterFn) { items = items.filter(filterFn); }
        if (!items.length) {
            return '<option value="">沒有可選項目</option>';
        }
        return items.map(function(item) {
            var value = item[key] || '';
            var label = (item[labelKey] || value) + (item.version ? ' ' + item.version : '') + (item.update_version ? ' → ' + item.update_version : '');
            return '<option value="' + escapeHtml(value) + '">' + escapeHtml(label) + '</option>';
        }).join('');
    }

    function pluginActionOptions(plugin, remote, selected) {
        var options = ['<option value="">選擇操作</option>'];
        if (remote.update_plugin && plugin.update_version) {
            options.push('<option value="update_plugin"' + (selected === 'update_plugin' ? ' selected' : '') + '>更新至 ' + escapeHtml(plugin.update_version) + '</option>');
        }
        if (remote.activate_plugin && !plugin.active) {
            options.push('<option value="activate_plugin"' + (selected === 'activate_plugin' ? ' selected' : '') + '>啟用</option>');
        }
        if (remote.deactivate_plugin && plugin.active) {
            options.push('<option value="deactivate_plugin"' + (selected === 'deactivate_plugin' ? ' selected' : '') + '>停用</option>');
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
            html += '<div class="mxp-sm-batch-toolbar"><div><p class="description">功能矩陣：每列外掛會依「目前狀態 / 是否有更新 / Agent 能力」只顯示可執行動作。先按列尾「加入批次」或勾選項目，再按「預檢並準備執行」，確認一次後依序執行。</p><strong class="mxp-sm-selected-count">已選 0 個操作</strong></div><button type="button" class="button button-primary mxp-sm-batch-plan" data-site="' + escapeHtml(site.site_key) + '" disabled>先選取要執行的項目</button></div>';
            html += '<table class="widefat striped mxp-sm-change-table"><thead><tr><th>選取</th><th>外掛</th><th>目前狀態</th><th>目前版本</th><th>更新版</th><th>要執行的動作</th><th>執行</th></tr></thead><tbody>';
            plugins.forEach(function(plugin) {
                var file = plugin.file || '';
                var defaultAction = defaultPluginAction(plugin, remote);
                html += '<tr><td><input type="checkbox" class="mxp-sm-batch-select" data-target="' + escapeHtml(file) + '"' + (defaultAction ? '' : ' disabled') + '></td>' +
                    '<td><strong>' + escapeHtml(plugin.name || file) + '</strong><br><code>' + escapeHtml(file) + '</code></td>' +
                    '<td>' + (plugin.active ? '<span class="mxp-sm-badge mxp-sm-badge-ok">啟用</span>' : '<span class="mxp-sm-badge mxp-sm-badge-unknown">停用</span>') + '</td>' +
                    '<td>' + escapeHtml(plugin.version || '') + '</td>' +
                    '<td>' + (plugin.update_version ? escapeHtml(plugin.update_version) : '—') + '</td>' +
                    '<td><select class="mxp-sm-row-action" data-label="' + escapeHtml(plugin.name || file) + '" data-target="' + escapeHtml(file) + '">' + pluginActionOptions(plugin, remote, defaultAction) + '</select></td>' +
                    '<td><button type="button" class="button mxp-sm-row-add" data-target="' + escapeHtml(file) + '"' + (defaultAction ? '' : ' disabled') + '>' + (defaultAction ? '加入批次' : '無可用動作') + '</button></td></tr>';
            });
            html += '</tbody></table>';
        }
        if (remote.install_plugin) {
            html += '<div class="mxp-sm-change-card mxp-sm-install-card"><h4>新增外掛</h4><p>支援 WordPress.org slug 或外部 ZIP 下載網址（例如 GitHub release / 私有套件下載 URL）。所有來源都會先預檢並要求確認；外部 ZIP 只接受 <code>http/https</code> 且路徑為 <code>.zip</code>。</p><div class="mxp-sm-form-grid"><label>來源類型<select class="mxp-sm-install-source"><option value="wordpress_org">WordPress.org slug</option><option value="zip_url">外部 ZIP URL / GitHub release</option></select></label><label>安裝後動作<select class="mxp-sm-install-plugin-activate"><option value="0">只安裝，不啟用</option><option value="1">安裝後立即啟用</option></select></label><label class="mxp-sm-wide mxp-sm-install-source-fields mxp-sm-install-wordpress-org">WordPress.org 外掛 slug<input type="text" class="mxp-sm-install-plugin-slug" placeholder="classic-editor" autocomplete="off"><small>適合官方目錄外掛；預檢會抓取外掛名稱、版本與安裝狀態。</small></label><label class="mxp-sm-wide mxp-sm-install-source-fields mxp-sm-install-zip-url" hidden>ZIP 下載網址<input type="url" class="mxp-sm-install-plugin-url" placeholder="https://example.com/plugin.zip" autocomplete="off"><small>適合非 WordPress repo、GitHub release 或供應商 ZIP。請確認來源可信，ZIP 內必須是有效 WordPress 外掛。</small></label><label class="mxp-sm-wide mxp-sm-install-source-fields mxp-sm-install-zip-url" hidden>預期外掛 slug（選填）<input type="text" class="mxp-sm-install-plugin-zip-slug" placeholder="vendor-plugin" autocomplete="off"><small>若知道外掛資料夾 slug，填入可讓系統偵測既有安裝並改善結果顯示。</small></label></div><button type="button" class="button mxp-sm-change-preview" data-action="install_plugin" data-site="' + escapeHtml(site.site_key) + '">預檢並確認</button></div>';
        }
        if (remote.update_theme && themes.filter(function(theme) { return !!theme.update_version; }).length) {
            html += '<div class="mxp-sm-change-card"><h4>佈景更新</h4><p>佈景更新仍以單項安全執行。</p><select class="mxp-sm-change-target" data-action="update_theme">' + optionList(themes, 'stylesheet', 'name', function(theme) { return !!theme.update_version; }) + '</select><button type="button" class="button mxp-sm-change-preview" data-action="update_theme" data-site="' + escapeHtml(site.site_key) + '">預檢並確認</button></div>';
        }
        if (remote.update_core_minor) {
            html += '<div class="mxp-sm-change-card"><h4>WordPress 小版本更新</h4><p>只允許同主版本的小版本更新。</p><button type="button" class="button mxp-sm-change-preview" data-action="update_core_minor" data-site="' + escapeHtml(site.site_key) + '">預檢並確認</button></div>';
        }
        if (!html) {
            return '<p class="description">此 Agent 尚未回報可變更操作，或目前沒有可批次處理的項目。</p>';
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
                return payload.plugin_slug || hostFromUrl(payload.download_url) || '外部 ZIP';
            }
            return payload.plugin_slug || '外掛';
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
            '<h4>預檢結果</h4>' +
            '<ul>' + (lines.length ? lines.join('') : '<li>可執行，未回傳額外欄位。</li>') + '</ul>' +
            '<button type="button" class="button button-primary mxp-sm-change-confirm" data-site="' + escapeHtml(siteKey) + '" data-action="' + escapeHtml(action) + '">確認執行</button>'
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
        $('.mxp-sm-selected-count').text('已選 ' + selected + ' 個操作');
        $('.mxp-sm-batch-plan').prop('disabled', selected === 0).text(selected > 0 ? '預檢並準備執行 ' + selected + ' 個選取項目' : '先選取要執行的項目');
        $('.mxp-sm-batch-select').each(function() {
            var target = String($(this).data('target') || '');
            var checked = $(this).is(':checked');
            var hasAction = !!$('.mxp-sm-row-action[data-target="' + selectorValue(target) + '"]').val();
            var $button = $('.mxp-sm-row-add[data-target="' + selectorValue(target) + '"]');
            $button.prop('disabled', !hasAction).text(hasAction ? (checked ? '已加入' : '加入批次') : '無可用動作');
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
            return '<tr><td>' + escapeHtml(index + 1) + '</td><td>' + escapeHtml(operationLabel(item.action)) + '</td><td><strong>' + escapeHtml(item.label) + '</strong><br><code>' + escapeHtml(item.target) + '</code></td><td>' + escapeHtml(planSummary(item.plan) || '可執行') + '</td></tr>';
        }).join('');
        $('#mxp-sm-change-plan').prop('hidden', false).html(
            '<h4>批次預檢結果</h4><p>將依序執行 ' + escapeHtml(planned.length) + ' 個操作；每個操作都已取得對應的伺服器確認 token。</p>' +
            '<table class="widefat striped"><thead><tr><th>#</th><th>操作</th><th>目標</th><th>摘要</th></tr></thead><tbody>' + rows + '</tbody></table>' +
            '<button type="button" class="button button-primary mxp-sm-batch-confirm" data-site="' + escapeHtml(siteKey) + '">確認執行選取項目</button>'
        );
        focusSelector('#mxp-sm-change-plan');
    }

    function renderDetail() {
        var site = selectedSite();
        if (!site) { return '<section class="mxp-sm-panel"><h2>站台詳細</h2><p class="description">選擇站台查看細節。</p></section>'; }
        var siteEvents = (state.events || []).filter(function(event) { return !event.site_key || event.site_key === site.site_key; }).slice(0, 8);
        var siteJobs = (state.jobs || []).filter(function(job) { return !job.site_id || parseInt(job.site_id, 10) === parseInt(site.id, 10); }).slice(0, 8);
        return '<section class="mxp-sm-detail-panel" id="mxp-sm-detail">' +
            '<div class="mxp-sm-detail-hero"><div><p class="mxp-sm-kicker">站台詳細</p><h2>' + escapeHtml(site.site_name || site.site_key) + '</h2><code>' + escapeHtml(site.site_url) + '</code></div>' +
            '<div class="mxp-sm-status-stack">' + statusBadge(site.status) + statusBadge(site.pair_status) + '<span class="mxp-sm-credential">credential: ' + escapeHtml(site.credential_status || 'unknown') + '</span></div></div>' +
            '<div class="mxp-sm-section"><h3>健康摘要</h3>' + renderHealth(site) + '</div>' +
            '<div class="mxp-sm-two-col"><div class="mxp-sm-section"><h3>站台資料</h3>' + renderMetadataForm(site) + '</div><div class="mxp-sm-section"><h3>最近工作</h3>' + renderJobs(siteJobs) + '</div></div>' +
            '<div class="mxp-sm-section"><h3>遠端操作</h3>' + renderRemoteActions(site) + '</div>' +
            '<div class="mxp-sm-section"><h3>變更操作</h3><p class="description">外掛可用表格批次預檢與一次確認；高風險操作仍會先取得伺服器確認 token，避免誤點直接執行。</p>' + renderChangeControls(site) + '</div>' +
            '<div class="mxp-sm-section"><h3>近期事件</h3>' + renderEvents(siteEvents) + '</div>' +
            '</section>';
    }

    function renderNotice() {
        var current = notice || { type: 'info', message: '' };
        return '<div id="mxp-sm-notice" class="mxp-sm-notice mxp-sm-notice-' + escapeHtml(current.type) + '"' + (current.message ? '' : ' hidden') + '>' + escapeHtml(current.message) + '</div>';
    }

    function outputItemsTable(items) {
        items = Array.isArray(items) ? items : [];
        if (!items.length) { return ''; }
        return '<table class="widefat striped mxp-sm-result-table"><thead><tr><th>結果</th><th>操作</th><th>目標</th><th>工作</th><th>說明</th></tr></thead><tbody>' +
            items.map(function(item) {
                return '<tr><td>' + resultBadge(item) + '</td><td>' + escapeHtml(operationLabel(item.action || '')) + '</td><td>' + escapeHtml(item.label || item.target || '') + '</td><td>' + (item.job_id ? '#' + escapeHtml(item.job_id) : '—') + '</td><td>' + escapeHtml(item.message || '') + '</td></tr>';
            }).join('') + '</tbody></table>';
    }

    function batchOutputPanel(title, results, help) {
        var okCount = results.filter(function(item) { return item.ok !== false; }).length;
        return { title: title, lead: '成功 ' + okCount + ' / 共 ' + results.length + ' 個操作。', items: results, help: help };
    }

    function pairingOutputPanel(res) {
        var pairing = res && res.pairing ? res.pairing : {};
        return {
            title: '匯入完成，配對未完成',
            lead: '站台設定已保存；配對尚未完成。',
            items: [{ ok: false, action: 'pair', label: res && res.site_key ? res.site_key : '目標站台', message: pairing.message || '配對未完成。' }],
            help: '修正連線、HTTPS、Agent 版本或權限後，可在站台詳細裡重新配對。'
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

    function styles() {
        return '<style>' +
            '.mxp-sm-toolbar{display:flex;gap:8px;flex-wrap:wrap;margin:16px 0}.mxp-sm-notice{border-left:4px solid #72aee6;background:#fff;padding:12px 14px;margin:12px 0}.mxp-sm-notice-success{border-color:#00a32a}.mxp-sm-notice-error{border-color:#d63638}.mxp-sm-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;margin:16px 0}.mxp-sm-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:14px;box-shadow:0 1px 1px rgba(0,0,0,.04)}.mxp-sm-card strong{display:block;font-size:24px;line-height:1.1}.mxp-sm-card span{display:block;color:#1d2327;margin-top:4px}.mxp-sm-card small{display:block;color:#646970;margin-top:2px}.mxp-sm-panel,.mxp-sm-detail-panel,.mxp-sm-output{background:#fff;border:1px solid #dcdcde;border-radius:10px;margin-top:16px;padding:18px;box-shadow:0 1px 2px rgba(0,0,0,.04)}.mxp-sm-badge{display:inline-flex;align-items:center;border-radius:999px;padding:3px 10px;background:#f0f0f1;color:#2c3338;font-size:12px;font-weight:600}.mxp-sm-badge-ok,.mxp-sm-badge-success,.mxp-sm-badge-paired,.mxp-sm-badge-confirmed{background:#d1e7dd;color:#0f5132}.mxp-sm-badge-warning,.mxp-sm-badge-running,.mxp-sm-badge-dry_run{background:#fff3cd;color:#664d03}.mxp-sm-badge-failed,.mxp-sm-badge-revoked{background:#f8d7da;color:#842029}.mxp-sm-detail-hero{display:flex;justify-content:space-between;gap:16px;align-items:flex-start;border-bottom:1px solid #f0f0f1;padding-bottom:16px}.mxp-sm-kicker{margin:0 0 4px;color:#646970;text-transform:uppercase;letter-spacing:.08em;font-size:11px}.mxp-sm-detail-hero h2{margin:0 0 8px}.mxp-sm-status-stack{display:flex;gap:8px;align-items:center;flex-wrap:wrap;justify-content:flex-end}.mxp-sm-credential{color:#646970;font-size:12px}.mxp-sm-section{margin-top:18px}.mxp-sm-section h3{margin:0 0 10px;font-size:16px}.mxp-sm-info-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}.mxp-sm-info-tile{background:#f6f7f7;border:1px solid #eceff1;border-radius:8px;padding:12px}.mxp-sm-info-tile span{display:block;color:#646970;font-size:12px}.mxp-sm-info-tile strong{display:block;margin-top:4px;font-size:16px}.mxp-sm-info-tile small{display:block;color:#646970;margin-top:2px}.mxp-sm-two-col{display:grid;grid-template-columns:minmax(280px,420px) 1fr;gap:18px}.mxp-sm-form-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px}.mxp-sm-form-grid label{display:block;font-weight:600}.mxp-sm-form-grid input,.mxp-sm-form-grid textarea,.mxp-sm-form-grid select{width:100%;margin-top:4px}.mxp-sm-wide{grid-column:1/-1}.mxp-sm-wide textarea{min-height:84px}.mxp-sm-detail-actions{margin-bottom:12px}.mxp-sm-action-group{border:1px solid #eceff1;border-radius:10px;padding:14px;margin:12px 0}.mxp-sm-action-group h4{margin:0 0 4px}.mxp-sm-action-group p{margin:0 0 12px;color:#646970}.mxp-sm-action-list{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px}.mxp-sm-action-card{height:auto;text-align:left;white-space:normal;padding:10px 12px;line-height:1.35}.mxp-sm-action-card strong{display:block}.mxp-sm-action-card span{display:block;color:#646970;font-size:12px;margin-top:4px}.mxp-sm-change-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px}.mxp-sm-change-card{border:1px solid #eceff1;border-radius:10px;padding:14px;background:#fbfbfc}.mxp-sm-change-card h4{margin:0}.mxp-sm-change-card p{color:#646970;margin:4px 0 10px}.mxp-sm-change-card select{width:100%;margin-bottom:10px}.mxp-sm-plan{border:1px solid #72aee6;border-radius:10px;background:#f0f6fc;margin-top:14px;padding:14px}.mxp-sm-plan ul{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:8px;margin:0 0 12px}.mxp-sm-plan li{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:8px;list-style:none}.mxp-sm-plan span{display:block;color:#646970;font-size:12px}.mxp-sm-plan strong{display:block}.mxp-sm-timeline{margin:0;max-height:260px;overflow:auto}.mxp-sm-timeline li{display:grid;grid-template-columns:150px 1fr auto;gap:10px;padding:8px 0;border-bottom:1px solid #f0f0f1}.mxp-sm-timeline time{color:#646970}.mxp-sm-timeline small{color:#646970}.mxp-sm-output textarea{width:100%;min-height:160px;font-family:monospace}.mxp-sm-sites code{white-space:normal}@media (max-width: 960px){.mxp-sm-two-col{grid-template-columns:1fr}.mxp-sm-detail-hero{display:block}.mxp-sm-status-stack{justify-content:flex-start;margin-top:12px}.mxp-sm-form-grid{grid-template-columns:1fr}.mxp-sm-timeline li{grid-template-columns:1fr}}' +
            '.mxp-sm-action-feedback{border-left:4px solid #72aee6;background:#f6f7f7;margin:12px 0 0;padding:12px;border-radius:4px}.mxp-sm-action-feedback-success{border-color:#00a32a;background:#f0fff4}.mxp-sm-action-feedback-error{border-color:#d63638;background:#fff5f5}.mxp-sm-detail-list{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:8px;margin:10px 0 0}.mxp-sm-detail-list li{list-style:none;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:8px}.mxp-sm-detail-list span{display:block;color:#646970;font-size:12px}.mxp-sm-detail-list code{white-space:pre-wrap;word-break:break-word;background:transparent;padding:0}.mxp-sm-readable-result h4{margin:14px 0 6px}.mxp-sm-snapshot-counts{margin-top:10px}.mxp-sm-empty-result{background:#fff;border:1px solid #dcdcde;border-radius:6px;margin:12px 0 0;padding:10px}.mxp-sm-result-meta{display:flex;gap:8px;flex-wrap:wrap;margin:12px 0 0}.mxp-sm-result-meta li{list-style:none;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:8px 10px}.mxp-sm-result-meta span{display:block;color:#646970;font-size:12px}.mxp-sm-result-meta strong{display:block}' +
            '.mxp-sm-batch-toolbar{display:flex;align-items:center;gap:12px;justify-content:space-between;margin:0 0 12px}.mxp-sm-batch-toolbar p{margin:0;max-width:760px}.mxp-sm-selected-count{display:block;margin-top:6px}.mxp-sm-change-table td,.mxp-sm-change-table th,.mxp-sm-result-table td,.mxp-sm-result-table th{vertical-align:middle}.mxp-sm-change-table select{max-width:180px}.mxp-sm-row-selected td{background:#f0f6fc}.mxp-sm-row-add{min-width:86px}.mxp-sm-delete{border-color:#d63638;color:#b32d2e}.mxp-sm-output-lead{font-size:14px;margin:4px 0 12px}.mxp-sm-plan table,.mxp-sm-result-table{margin:10px 0}' +
            '.mxp-sm-install-card small{display:block;color:#646970;font-weight:400;margin-top:4px}.mxp-sm-install-card code{white-space:nowrap}' +
            '</style>';
    }

    function render() {
        var app = document.getElementById('mxp-sm-app') || document.getElementById('site_table');
        if (!app) { return; }
        app.innerHTML = styles() +
            '<div class="mxp-sm-toolbar"><button type="button" id="import_site" class="button import">匯入並配對網站</button><button type="button" id="export_site" class="button export">匯出本站設定</button><button type="button" id="reset_site_passkey" class="button reset">重置網站密鑰</button><button type="button" id="mxp-sm-refresh" class="button">重新整理</button></div>' +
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
        try { url = new URL(String(target_url || '')); } catch (e) { showNotice('error', '目標網站網址格式錯誤。'); return; }
        if (url.protocol !== 'https:' && url.protocol !== 'http:') { showNotice('error', '目標網站網址協定不支援。'); return; }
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
        outputPanel = { title: '本站匯出資料', body: value, help: '已產生匯出字串。請複製後貼到另一個 Site Manager Hub 匯入。' };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(value).then(function() {
                showNotice('success', '匯出資料已複製到剪貼簿。');
                render();
                focusSelector('.mxp-sm-output');
            }, function() {
                showNotice('info', '瀏覽器未允許自動複製，請從下方文字框手動複製。');
                render();
                focusSelector('.mxp-sm-output');
            });
            return;
        }
        showNotice('info', '請從下方文字框手動複製匯出資料。');
        render();
        focusSelector('.mxp-sm-output');
    }

    $(document).on('click', '#mxp-sm-refresh', function() { post('dashboard', 'current', null, { loadingText: '正在重新整理主控台…', successText: '主控台已更新。' }); });
    $(document).on('click', '.mxp-sm-detail', function() { selectedSiteKey = String($(this).data('site') || ''); render(); });
    $(document).on('click', '.mxp-sm-login', function() {
        var siteKey = String($(this).data('site') || '');
        var site = siteByKey(siteKey);
        if (site && site.site_url) {
            try {
                var target = new URL(String(site.admin_url || site.site_url), window.location.href);
                if (target.host === window.location.host) {
                    window.open(target.href, '_blank', 'noopener');
                    showNotice('success', '已開啟本站後台。');
                    return;
                }
            } catch (e) {}
        }
        post('login', siteKey, function(res) { submit_login_form(res.data.mdt_access_token, res.data.hmac, res.data.target_url); }, { loadingText: '正在產生登入票券…', successText: '登入票券已產生，正在開啟目標站。' });
    });
    $(document).on('click', '.mxp-sm-delete', function() {
        var siteKey = String($(this).data('site') || '');
        var name = String($(this).data('name') || siteKey);
        if (window.confirm('確認移除站台「' + name + '」？這會刪除 Hub 端保存的站台設定與配對憑證，不會刪除目標網站。')) {
            post('delete', siteKey, null, { loadingText: '正在移除站台…', successText: '站台已移除。' });
        }
    });
    $(document).on('click', '#export_site', function() { post('export', 'current', function(res) { copyTextToClipboard(res.data); }, { loadingText: '正在產生匯出資料…', silent: true }); });
    $(document).on('click', '#import_site', function() {
        var siteInfo = window.prompt('請貼上網站匯出資料；匯入後會立即嘗試安全配對：');
        if (siteInfo) {
            post('import', siteInfo, function(res) {
                if (res.pairing && res.pairing.success) {
                    showNotice('success', '網站已匯入並完成配對。');
                    return;
                }
                showNotice('error', '網站已匯入，但配對未完成。請查看下方原因後重試。');
                outputPanel = pairingOutputPanel(res);
                render();
                focusSelector('.mxp-sm-output');
            }, { loadingText: '正在匯入並配對站台…', successText: '網站已匯入。' });
        }
    });
    $(document).on('click', '#reset_site_passkey', function() {
        if (window.confirm('確認重置本站密鑰？既有匯出字串會失效。')) {
            post('reset', 'current', null, { loadingText: '正在重置密鑰…', successText: '網站密鑰已重置。' });
        }
    });
    $(document).on('click', '.mxp-sm-save-metadata', function() {
        var tags = $('.mxp-sm-tags').val().split(',').map(function(tag) { return tag.trim(); }).filter(Boolean);
        post('metadata', JSON.stringify({ site_key: String($(this).data('site') || ''), environment: $('.mxp-sm-env').val(), tags: tags, client: $('.mxp-sm-client').val(), owner_note: $('.mxp-sm-note').val(), policy: { level2_enabled: true, production_level2: true } }), null, { loadingText: '正在儲存站台資料…', successText: '站台資料已儲存。' });
    });
    $(document).on('click', '.mxp-sm-pair', function() { post('pair', String($(this).data('site') || ''), null, { loadingText: '正在配對 Agent…', successText: 'Agent 已配對。' }); });
    $(document).on('click', '.mxp-sm-unpair', function() {
        if (window.confirm('確認撤銷遠端控制配對？')) {
            post('unpair', String($(this).data('site') || ''), null, { loadingText: '正在撤銷配對…', successText: '配對已撤銷。' });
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
                try { ticketUrl = new URL(String(res.ticket.target_url || '')); } catch (e) { showNotice('error', '登入票券目標網址格式錯誤。'); return; }
                if (ticketUrl.protocol !== 'https:') { showNotice('error', '遠端登入票券只允許 HTTPS 目標。'); return; }
                submit_login_form(res.ticket.mdt_access_token, res.ticket.hmac, res.ticket.target_url);
            }
        }, {
            loadingText: '正在執行 ' + actionLabel(action) + '…',
            successText: actionLabel(action) + ' 已完成。',
            error: function(res) {
                showActionFeedback(button, 'error', actionLabel(action) + ' 失敗：' + (res.msg || '請求失敗'), responseDetails(res, action));
            },
            complete: function(res, ok) {
                setLoading(liveActionButton('.mxp-sm-remote', siteKey, action, button), false);
                if (ok) {
                    showActionFeedback(liveActionButton('.mxp-sm-remote', siteKey, action, button), 'success', actionLabel(action) + ' 已完成。', responseDetails(res, action));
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
            showNotice('error', '請先勾選至少一個外掛操作。');
            return;
        }
        setLoading(button, true);
        showNotice('info', '正在批次預檢 ' + items.length + ' 個操作…');
        try {
            var planned = [];
            for (var i = 0; i < items.length; i++) {
                var item = items[i];
                var res = await ajaxRequest('remote_action', JSON.stringify({ site_key: siteKey, remote_action: item.action, payload: item.payload }));
                if (!res.confirmation) { throw { msg: '預檢缺少確認資料。', item: item, response: res }; }
                item.confirmation = res.confirmation;
                item.plan = res.plan || {};
                planned.push(item);
            }
            showNotice('success', '批次預檢完成，確認後執行。');
            render();
            renderBatchPlan(siteKey, planned);
        } catch (err) {
            showNotice('error', (err && err.msg ? err.msg : '批次預檢失敗。'));
            showActionFeedback(button, 'error', '批次預檢失敗', err && err.response ? responseDetails(err.response) : {});
        } finally {
            setLoading(button, false);
        }
    });
    $(document).on('click', '.mxp-sm-batch-confirm', async function() {
        var button = this;
        var siteKey = String($(button).data('site') || '');
        if (!pendingBatch.length) {
            showActionFeedback(button, 'error', '確認資料已失效，請重新預檢。', {});
            return;
        }
        setLoading(button, true);
        showNotice('info', '正在執行批次操作…');
        var results = [];
        var currentItem = null;
        try {
            for (var i = 0; i < pendingBatch.length; i++) {
                currentItem = pendingBatch[i];
                var payload = $.extend({}, currentItem.payload, { mode: 'execute', confirmation_token: currentItem.confirmation.token });
                var res = await ajaxRequest('remote_action', JSON.stringify({ site_key: siteKey, remote_action: currentItem.action, payload: payload }));
                results.push({ label: currentItem.label, action: currentItem.action, ok: true, job_id: res.job_id || 0, message: '已完成' });
            }
            pendingBatch = [];
            outputPanel = batchOutputPanel('批次操作完成', results, '已依序執行選取項目，最新狀態請以 Inventory 重新同步。');
            showNotice('success', '批次操作完成。');
            render();
            focusSelector('.mxp-sm-output');
        } catch (err) {
            results.push({ label: currentItem ? currentItem.label : '', action: currentItem ? currentItem.action : '', ok: false, message: err && err.msg ? err.msg : '執行失敗' });
            outputPanel = batchOutputPanel('批次操作中斷', results, '已停止後續操作；請查看錯誤後重新預檢。');
            showNotice('error', err && err.msg ? err.msg : '批次操作失敗。');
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
            showNotice('error', '請先輸入外部 ZIP 下載網址。');
            focusSelector('.mxp-sm-install-plugin-url');
            return;
        }
        if (action === 'install_plugin' && payload.source_type === 'zip_url' && !zipUrlLooksValid(payload.download_url)) {
            showNotice('error', '請輸入 http/https 且路徑以 .zip 結尾的下載網址。');
            focusSelector('.mxp-sm-install-plugin-url');
            return;
        }
        if (action === 'install_plugin' && payload.source_type !== 'zip_url' && !payload.plugin_slug) {
            showNotice('error', '請先輸入 WordPress.org 外掛 slug。');
            focusSelector('.mxp-sm-install-plugin-slug');
            return;
        }
        setLoading(button, true);
        post('remote_action', JSON.stringify({ site_key: siteKey, remote_action: action, payload: payload }), function(res) {
            if (!res.confirmation) {
                showNotice('error', '預檢完成但未收到確認資料，請重新整理後再試。');
                showActionFeedback(liveActionButton('.mxp-sm-change-preview', siteKey, action, button), 'error', '預檢缺少確認資料。', responseDetails(res));
                return;
            }
            renderPlan(action, siteKey, res.confirmation, res.plan || {}, payload);
        }, {
            loadingText: '正在產生變更預覽…',
            successText: '預覽已完成，確認後才會執行。',
            noRender: true,
            error: function(res) {
                showActionFeedback(button, 'error', '預覽失敗：' + (res.msg || '請求失敗'), responseDetails(res));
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
            showActionFeedback(button, 'error', '確認資料已失效，請重新預檢。', {});
            return;
        }
        setLoading(button, true);
        post('remote_action', JSON.stringify({ site_key: siteKey, remote_action: action, payload: payload }), function() {
            pendingConfirmations[action] = null;
        }, {
            loadingText: '正在執行變更…',
            successText: '變更已完成。',
            error: function(res) {
                showActionFeedback(button, 'error', '執行失敗：' + (res.msg || '請求失敗'), responseDetails(res));
            },
            complete: function(res, ok) {
                setLoading(liveActionButton('.mxp-sm-change-confirm', siteKey, action, button), false);
                if (ok) {
                    outputPanel = batchOutputPanel('變更已完成', [{ ok: true, action: action, label: changeResultLabel(action, payload), job_id: res && res.job_id ? res.job_id : 0, message: '已完成' }], '最新狀態已回寫；如需重新整理資產清單，請再執行「讀取資產資訊」。');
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
