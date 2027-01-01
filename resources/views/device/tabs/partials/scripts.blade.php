<script>
(function () {
    function esc(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function pad2(n) { return (n < 10 ? '0' : '') + n; }

    function detectTimeZoneName() {
        try {
            return Intl.DateTimeFormat().resolvedOptions().timeZone || 'Local';
        } catch (e) {
            return 'Local';
        }
    }

    function formatTsInMode(iso, tzMode) {
        if (!iso) return '';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return String(iso);
        if (tzMode === 'utc') {
            return d.getUTCFullYear() + '-' + pad2(d.getUTCMonth() + 1) + '-' + pad2(d.getUTCDate())
                + ' ' + pad2(d.getUTCHours()) + ':' + pad2(d.getUTCMinutes()) + ':' + pad2(d.getUTCSeconds());
        }
        return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate())
            + ' ' + pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds());
    }

    function formatAxisTimeInMode(iso, tzMode) {
        if (!iso) return '';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return String(iso);
        if (tzMode === 'utc') {
            return pad2(d.getUTCHours()) + ':' + pad2(d.getUTCMinutes());
        }
        return pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    }

    function isoToDatetimeLocalInput(iso, tzMode) {
        if (!iso) return '';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return '';
        if (tzMode === 'utc') {
            return d.getUTCFullYear() + '-' + pad2(d.getUTCMonth() + 1) + '-' + pad2(d.getUTCDate())
                + 'T' + pad2(d.getUTCHours()) + ':' + pad2(d.getUTCMinutes());
        }
        return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate())
            + 'T' + pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    }

    function datetimeLocalInputToUtcIso(val, tzMode) {
        var m = String(val || '').match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?/);
        if (!m) return '';
        var y = parseInt(m[1], 10);
        var mo = parseInt(m[2], 10);
        var da = parseInt(m[3], 10);
        var hh = parseInt(m[4], 10);
        var mm = parseInt(m[5], 10);
        var ss = m[6] ? parseInt(m[6], 10) : 0;
        var d = tzMode === 'utc'
            ? new Date(Date.UTC(y, mo - 1, da, hh, mm, ss))
            : new Date(y, mo - 1, da, hh, mm, ss);
        if (isNaN(d.getTime())) return '';
        return d.toISOString();
    }

    function shouldShowAmbiguousNotice(data, filters) {
        if (!data || !data.ok) return false;
        var rows = Array.isArray(data.rows) ? data.rows : [];
        var suppressed = Array.isArray(data.suppressed_aliases) ? data.suppressed_aliases : [];
        if (rows.length > 0 || suppressed.length === 0) return false;
        var f = filters || {};
        var q = String(f.q == null ? '' : f.q).trim();
        var level = String(f.level == null ? '' : f.level).trim();
        var portId = String(f.portId == null ? '' : f.portId).trim();
        var stream = String(f.stream == null ? '' : f.stream).trim();
        return q === '' && level === '' && portId === '' && stream === '';
    }

    function buildAmbiguousNoticeHtml(suppressed, idUrl) {
        var msg = 'No logs found. Some identifiers are shared with other devices and were skipped, so this device\'s logs may be hidden. '
            + 'Skipped: <code>' + esc(suppressed.join(', ')) + '</code>.';
        if (idUrl) {
            msg += ' <a href="' + esc(idUrl) + '" class="alert-link">Open Device Identity Mapping &rarr;</a>';
        }
        return msg;
    }

    function findMatchingPortId(row, ports) {
        if (!row || !Array.isArray(ports) || !ports.length) return null;
        var haystack = String(row.message || '');
        var f = row.fields || {};
        if (f.interface) haystack += ' ' + String(f.interface);
        if (f.port) haystack += ' ' + String(f.port);
        if (f.ifName) haystack += ' ' + String(f.ifName);
        var sorted = ports.slice().sort(function (a, b) {
            return String(b.name || '').length - String(a.name || '').length;
        });
        for (var i = 0; i < sorted.length; i++) {
            var p = sorted[i];
            var name = String(p.name || '').trim();
            if (!name) continue;
            var safe = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            var re = /^\d+$/.test(name)
                ? new RegExp('\\b(?:port|interface|intf)\\s+' + safe + '(?![A-Za-z0-9/])', 'i')
                : new RegExp('(^|[^A-Za-z0-9/])' + safe + '($|[^A-Za-z0-9/])', 'i');
            if (re.test(haystack)) {
                return Number(p.port_id);
            }
        }
        return null;
    }

    function buildHidePatternFromRow(row) {
        if (!row) return '';
        if (row.subsystem) {
            var tok = String(row.subsystem).split('/')[0].trim();
            if (tok.length >= 3) return tok;
        }
        var msg = String(row.message || '')
            .replace(/\b\d{1,3}(?:\.\d{1,3}){3}\b/g, ' ')
            .replace(/\b[0-9a-fA-F:]{7,}\b/g, ' ')
            .replace(/\b\d+\b/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
        var words = msg.split(' ').filter(function (w) { return w.length >= 3; }).slice(0, 4);
        return words.join(' ');
    }

    if (typeof window !== 'undefined') {
        window.__glDeviceNotice = {
            shouldShowAmbiguousNotice: shouldShowAmbiguousNotice,
            buildAmbiguousNoticeHtml: buildAmbiguousNoticeHtml
        };
        window.__glDeviceTz = {
            detectTimeZoneName: detectTimeZoneName,
            formatTsInMode: formatTsInMode,
            formatAxisTimeInMode: formatAxisTimeInMode,
            isoToDatetimeLocalInput: isoToDatetimeLocalInput,
            datetimeLocalInputToUtcIso: datetimeLocalInputToUtcIso
        };
        window.__glDeviceHelpers = {
            findMatchingPortId: findMatchingPortId,
            buildHidePatternFromRow: buildHidePatternFromRow
        };
    }

    var root = document.getElementById('gl-device-app');
    if (!root) return;

    var deviceId = root.getAttribute('data-device-id') || '';
    var searchUrl = root.getAttribute('data-search-url');
    var timelineUrl = root.getAttribute('data-timeline-url');
    var investigateUrl = root.getAttribute('data-investigate-url');
    var exportUrl = root.getAttribute('data-export-url');
    var identityUrl = root.getAttribute('data-identity-url') || '';
    var csrf = root.getAttribute('data-csrf');

    var devicePorts = [];
    var quickFilters = [];
    var eventCatalog = {};
    try { devicePorts = JSON.parse(root.getAttribute('data-ports-json') || '[]') || []; } catch (e) {}
    try { quickFilters = JSON.parse(root.getAttribute('data-quick-filters-json') || '[]') || []; } catch (e) {}
    try { eventCatalog = JSON.parse(root.getAttribute('data-event-catalog-json') || '{}') || {}; } catch (e) {}

    var portById = {};
    devicePorts.forEach(function (p) { portById[String(p.port_id)] = p; });

    var tzKey = 'librenms_graylog_tz_v1';
    var savedTz = 'local';
    try {
        var rawTz = localStorage.getItem(tzKey);
        if (rawTz === 'utc' || rawTz === 'local') savedTz = rawTz;
    } catch (e) {}

    var state = {
        range: parseInt(root.getAttribute('data-default-range') || '3600', 10),
        prevWindow: null,
        from: root.getAttribute('data-initial-from') || '',
        to: root.getAttribute('data-initial-to') || '',
        limit: parseInt(root.getAttribute('data-default-limit') || '50', 10),
        page: 1,
        q: root.getAttribute('data-initial-q') || '',
        extraTerms: [],
        portId: root.getAttribute('data-initial-port') || '',
        stream: root.getAttribute('data-initial-stream') || '',
        level: root.getAttribute('data-initial-level') || '',
        viewMode: root.getAttribute('data-initial-view') || 'raw',
        tzMode: savedTz,
        tzName: detectTimeZoneName(),
        lastRows: [],
        severityTotals: null,
        facetsError: false,
        openRowKeys: {},
        liveIntervalSec: 0,
        timer: null,
        reqSeq: 0
    };
    if (state.portId === '0') state.portId = '';

    var tbody = document.getElementById('gl-tbody');
    var msgPanel = document.getElementById('gl-messages-panel');
    var tlPanel = document.getElementById('gl-timeline-panel');
    var tlBody = document.getElementById('gl-timeline-body');
    var tlCounts = document.getElementById('gl-timeline-counts');
    var errBox = document.getElementById('gl-error-box');
    var ambigBox = document.getElementById('gl-ambiguous-notice');
    var histoEl = document.getElementById('gl-histogram');
    var summaryEl = document.getElementById('gl-summary-count');
    var winTotalsEl = document.getElementById('gl-window-totals');
    var pageInfoEl = document.getElementById('gl-page-info');
    var prevBtn = document.getElementById('gl-prev-btn');
    var nextBtn = document.getElementById('gl-next-btn');
    var deepLink = document.getElementById('gl-deep-link');
    var csvLink = document.getElementById('gl-export-csv');
    var jsonLink = document.getElementById('gl-export-json');
    var queryInput = document.getElementById('gl-query');
    var rangeSelect = document.getElementById('gl-range-select');
    var portSelect = document.getElementById('gl-port');
    var streamSelect = document.getElementById('gl-stream');
    var limitSelect = document.getElementById('gl-limit');
    var autoRefreshEl = document.getElementById('gl-autorefresh');
    var liveBtn = document.getElementById('gl-live-btn');
    var tzBtn = document.getElementById('gl-tz-btn');
    var zoomOutBtn = document.getElementById('gl-zoom-out-btn');
    var activeChipsEl = document.getElementById('gl-active-chips');
    var clearBtn = document.getElementById('gl-clear-btn');
    var tsColHead = document.getElementById('gl-ts-col-head');
    var facetSevEl = document.getElementById('gl-facet-severity');
    var facetEvEl = document.getElementById('gl-facet-events');
    var facetPortEl = document.getElementById('gl-facet-ports');
    var facetSubEl = document.getElementById('gl-facet-subsystems');
    var absBarEl = document.getElementById('gl-abs-bar');
    var absFromEl = document.getElementById('gl-abs-from');
    var absToEl = document.getElementById('gl-abs-to');
    var absTzLabel = document.getElementById('gl-abs-tz-label');

    function copyTextWithFallback(text, onDone) {
        function fallback() {
            try {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                if (onDone) onDone(true);
            } catch (e) {
                if (onDone) onDone(false);
            }
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () {
                if (onDone) onDone(true);
            }).catch(fallback);
        } else {
            fallback();
        }
    }

    function wireDropdown(wrapId, btnId, menuId) {
        var wrap = document.getElementById(wrapId);
        var btn = document.getElementById(btnId);
        var menu = document.getElementById(menuId);
        if (!wrap || !btn || !menu) return function () {};
        function setOpen(open) {
            menu.style.display = open ? 'block' : 'none';
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        btn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            setOpen(menu.style.display === 'none');
        });
        document.addEventListener('click', function (ev) {
            if (!wrap.contains(ev.target)) setOpen(false);
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') setOpen(false);
        });
        return setOpen;
    }

    var setExportOpen = wireDropdown('gl-export-wrap', 'gl-export-btn', 'gl-export-menu');
    var setSavedOpen = wireDropdown('gl-saved-wrap', 'gl-saved-btn', 'gl-saved-menu');

    function rowStableKey(row) {
        if (!row) return '';
        if (row.gl2_message_id) return 'id:' + String(row.gl2_message_id);
        return 'tm:' + String(row.timestamp || '') + '|' + String(row.message || '').slice(0, 80);
    }

    function sevKey(level) {
        if (level === null || level === undefined) return 'unknown';
        if (level <= 3) return 'err';
        if (level === 4) return 'warn';
        return level <= 6 ? 'info' : 'debug';
    }

    function sevLabel(level) {
        var map = { '2': 'Critical or worse', '3': 'Error or worse', '4': 'Warning or worse', '5': 'Notice or worse', '6': 'Info or worse', '7': 'Debug or worse' };
        return map[String(level)] || ('Level <= ' + level);
    }

    function eventLabelFor(code) {
        if (!code) return '';
        var entry = eventCatalog[String(code)];
        return (entry && entry.label) ? String(entry.label) : String(code);
    }

    function formatTs(iso) {
        return formatTsInMode(iso, state.tzMode);
    }

    function updateTzUi() {
        if (tzBtn) {
            tzBtn.textContent = state.tzMode === 'utc'
                ? 'UTC · Switch to local time'
                : 'Local time (' + state.tzName + ') · Switch to UTC';
        }
        if (absTzLabel) {
            absTzLabel.textContent = state.tzMode === 'utc'
                ? 'Choose dates (UTC):'
                : 'Choose dates (' + state.tzName + '):';
        }
        if (absFromEl && state.from) absFromEl.value = isoToDatetimeLocalInput(state.from, state.tzMode);
        if (absToEl && state.to) absToEl.value = isoToDatetimeLocalInput(state.to, state.tzMode);
        if (tsColHead) {
            tsColHead.textContent = state.tzMode === 'utc' ? 'Time (UTC)' : 'Time (' + state.tzName + ')';
        }
    }

    function emptyRowHtml() {
        return '<tr role="row"><td colspan="4" role="cell" style="padding:14px;"><div class="gl-empty">' +
            '<div class="gl-empty-icon"><i class="fa fa-inbox" aria-hidden="true"></i></div>' +
            '<div><div class="gl-empty-title">No logs found</div>' +
            '<div class="gl-empty-body">Try a longer time range, or clear the search and filters.</div></div></div></td></tr>';
    }

    function sevBadge(level, name) {
        var cls = 'gl-sev-debug';
        if (level !== null && level !== undefined) {
            if (level <= 3) cls = 'gl-sev-err';
            else if (level === 4) cls = 'gl-sev-warn';
            else if (level <= 6) cls = 'gl-sev-info';
        } else {
            cls = 'gl-sev-unk';
        }
        var label = name || (level !== null && level !== undefined ? ('Level ' + level) : 'Unknown');
        return '<span class="gl-sev-badge ' + cls + '" title="Syslog level ' + esc(level == null ? '?' : level) + '">' + esc(label) + '</span>';
    }

    function highlightMsg(text, query) {
        var escaped = esc(text);
        if (!query || !query.trim()) return escaped;
        var tokens = [];
        var re = /"([^"]{2,40})"|\b([A-Za-z0-9._\/-]{3,32})\b/g;
        var m;
        while ((m = re.exec(query)) !== null && tokens.length < 6) {
            var tok = (m[1] || m[2] || '').trim();
            if (!tok || /^(AND|OR|NOT|level|source|action|gl2_remote_ip)$/i.test(tok)) continue;
            tokens.push(tok);
        }
        if (!tokens.length) return escaped;
        tokens.forEach(function (tok) {
            var safeTok = esc(tok).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            escaped = escaped.replace(new RegExp('(' + safeTok + ')', 'gi'), '<mark style="padding:0 2px;background:#fff3cd;color:#000;">$1</mark>');
        });
        return escaped;
    }

    function buildParams() {
        var p = new URLSearchParams();
        if (state.from && state.to) {
            p.set('from', state.from);
            p.set('to', state.to);
        } else {
            p.set('range', String(state.range));
        }
        p.set('limit', String(state.limit));
        p.set('page', String(state.page));
        if (state.q) p.set('q', state.q);
        if (state.portId) p.set('port_id', state.portId);
        if (state.stream) p.set('stream', state.stream);
        if (state.level !== '') p.set('level', state.level);
        return p;
    }

    function syncShareUrl() {
        if (!window.history || !window.history.replaceState) return;
        var p = buildParams();
        if (state.page === 1) p.delete('page');
        if (state.limit === 50) p.delete('limit');
        if (state.viewMode !== 'raw') p.set('view', state.viewMode);
        var qs = p.toString();
        window.history.replaceState(null, '', window.location.pathname + (qs ? '?' + qs : ''));
    }

    function updateExportLinks() {
        if (csvLink) {
            var pCsv = buildParams();
            pCsv.set('format', 'csv');
            csvLink.href = exportUrl + '?' + pCsv.toString();
        }
        if (jsonLink) {
            var pJson = buildParams();
            pJson.set('format', 'json');
            jsonLink.href = exportUrl + '?' + pJson.toString();
        }
    }

    function setBaseQuery(q) {
        var clean = String(q == null ? '' : q).trim();
        state.extraTerms = [];
        state.q = clean;
        queryInput._baseQuery = clean;
        queryInput.value = clean;
    }

    function composeFlatQuery(baseQuery, extraTerms) {
        var parts = [];
        var base = String(baseQuery == null ? '' : baseQuery).trim();
        if (base !== '') parts.push('(' + base + ')');
        (extraTerms || []).forEach(function (t) {
            var clean = String(t == null ? '' : t).trim();
            if (clean !== '') parts.push(clean);
        });
        return parts.join(' AND ');
    }

    function appendQueryTerm(term) {
        var clean = String(term == null ? '' : term).trim();
        if (!clean) return;
        if (!Array.isArray(state.extraTerms)) state.extraTerms = [];
        var curVal = String(queryInput.value == null ? '' : queryInput.value).trim();
        var composed = composeFlatQuery(queryInput._baseQuery != null ? queryInput._baseQuery : state.q, state.extraTerms);
        if (curVal !== composed) {
            state.extraTerms = [];
            queryInput._baseQuery = curVal;
        }
        if (state.extraTerms.indexOf(clean) === -1) {
            state.extraTerms.push(clean);
        }
        state.q = composeFlatQuery(queryInput._baseQuery != null ? queryInput._baseQuery : state.q, state.extraTerms);
        queryInput.value = state.q;
        state.page = 1;
        loadLogs();
    }

    function appendFieldFilter(field, value, exclude) {
        var escapedVal = String(value).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
        var term = (exclude ? 'NOT ' : '') + field + ':"' + escapedVal + '"';
        appendQueryTerm(term);
    }

    function renderActiveChips() {
        if (!activeChipsEl) return;
        activeChipsEl.innerHTML = '';
        var count = 0;

        function addChip(label, isExc, ariaLabel, onRemove) {
            count++;
            var span = document.createElement('span');
            span.className = 'gl-dt-chip' + (isExc ? ' is-exc' : '');
            span.appendChild(document.createTextNode(label + ' '));
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'gl-dt-chip-x';
            btn.setAttribute('aria-label', ariaLabel);
            btn.textContent = '×';
            btn.addEventListener('click', onRemove);
            span.appendChild(btn);
            activeChipsEl.appendChild(span);
        }

        if (state.level !== '') {
            addChip(sevLabel(state.level), false, 'Remove severity filter', function () {
                state.level = '';
                state.page = 1;
                loadLogs();
            });
        }
        if (state.portId) {
            var pInfo = portById[String(state.portId)];
            var pLbl = pInfo ? ('Port ' + pInfo.name) : ('Port #' + state.portId);
            addChip(pLbl, false, 'Remove port filter', function () {
                state.portId = '';
                if (portSelect) portSelect.value = '';
                state.page = 1;
                loadLogs();
            });
        }
        if (state.stream) {
            var stLbl = 'Stream ' + state.stream.slice(0, 12);
            if (streamSelect) {
                Array.prototype.forEach.call(streamSelect.options, function (o) {
                    if (o.value === state.stream && o.text) stLbl = 'Stream: ' + o.text;
                });
            }
            addChip(stLbl, false, 'Remove stream filter', function () {
                state.stream = '';
                if (streamSelect) streamSelect.value = '';
                state.page = 1;
                loadLogs();
            });
        }
        if (state.from && state.to) {
            addChip(formatTs(state.from) + ' → ' + formatTs(state.to), false, 'Remove custom date range', function () {
                resetToRelativeRange();
            });
        }
        var baseQ = String(queryInput._baseQuery != null ? queryInput._baseQuery : '').trim();
        if (baseQ !== '') {
            addChip('Search: ' + (baseQ.length > 42 ? baseQ.slice(0, 42) + '…' : baseQ), false, 'Remove search text', function () {
                var kept = state.extraTerms.slice();
                state.extraTerms = kept;
                queryInput._baseQuery = '';
                state.q = composeFlatQuery('', kept);
                queryInput.value = state.q;
                state.page = 1;
                loadLogs();
            });
        }
        (state.extraTerms || []).forEach(function (term, idx) {
            var isExc = /^NOT\s+/i.test(term);
            var cleanLbl = term.replace(/^NOT\s+/i, '').replace(/^"(.*)"$/, '$1');
            addChip((isExc ? 'Hide ' : '') + cleanLbl, isExc, (isExc ? 'Stop hiding ' : 'Remove ') + cleanLbl, function () {
                state.extraTerms.splice(idx, 1);
                state.q = composeFlatQuery(queryInput._baseQuery || '', state.extraTerms);
                queryInput.value = state.q;
                state.page = 1;
                loadLogs();
            });
        });

        if (clearBtn) clearBtn.style.display = count > 0 ? '' : 'none';
        if (zoomOutBtn) zoomOutBtn.style.display = (state.from && state.to) ? '' : 'none';
    }

    function resetToRelativeRange() {
        var target = (state.prevWindow && state.prevWindow.range) ? state.prevWindow.range : 3600;
        state.from = '';
        state.to = '';
        state.range = target;
        state.prevWindow = null;
        state.page = 1;
        if (absBarEl) absBarEl.style.display = 'none';
        if (rangeSelect) {
            var matched = false;
            Array.prototype.forEach.call(rangeSelect.options, function (o) {
                if (o.value === String(target)) matched = true;
            });
            rangeSelect.value = matched ? String(target) : '3600';
        }
        loadLogs();
    }

    function renderSeverityFacet(st, unavailable) {
        if (!facetSevEl) return;
        facetSevEl.innerHTML = '';
        if (unavailable || !st) {
            var na = document.createElement('div');
            na.className = 'gl-facet-na';
            na.textContent = 'Numbers not available';
            facetSevEl.appendChild(na);
            if (winTotalsEl) winTotalsEl.textContent = 'Numbers not available';
            return;
        }
        var items = [
            { label: 'Error', lvl: '3', count: Number(st.error || 0), color: 'var(--gl-err)' },
            { label: 'Warning', lvl: '4', count: Number(st.warning || 0), color: 'var(--gl-warn)' },
            { label: 'Info / Debug', lvl: '7', count: Number(st.info || 0), color: 'var(--gl-info)' }
        ];
        if (Number(st.unknown || 0) > 0) {
            items.push({ label: 'Unknown', lvl: '', count: Number(st.unknown || 0), color: 'var(--gl-idle)' });
        }
        items.forEach(function (it) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'gl-facet-btn' + (it.lvl !== '' && state.level === it.lvl ? ' is-active' : '');
            var l = document.createElement('span');
            l.className = 'gl-facet-label';
            l.style.color = it.color;
            l.style.fontWeight = '600';
            l.textContent = it.label;
            var c = document.createElement('span');
            c.className = 'gl-facet-count';
            c.textContent = it.count.toLocaleString();
            btn.appendChild(l);
            btn.appendChild(c);
            btn.addEventListener('click', function () {
                if (it.lvl === '') return;
                state.level = state.level === it.lvl ? '' : it.lvl;
                state.page = 1;
                loadLogs();
            });
            facetSevEl.appendChild(btn);
        });
        if (winTotalsEl) {
            winTotalsEl.innerHTML =
                '<span class="gl-key-err">&#9632; ' + Number(st.error || 0).toLocaleString() + ' err</span> &nbsp;' +
                '<span class="gl-key-warn">&#9632; ' + Number(st.warning || 0).toLocaleString() + ' warn</span> &nbsp;' +
                '<span class="gl-key-info">&#9632; ' + Number(st.info || 0).toLocaleString() + ' info</span>';
        }
    }

    function renderRowScopedFacets(rows, subsystems) {
        // What happened (normalized events on this page)
        if (facetEvEl) {
            facetEvEl.innerHTML = '';
            var evCounts = {};
            (rows || []).forEach(function (r) {
                if (r.normalized_event) {
                    var k = String(r.normalized_event);
                    evCounts[k] = (evCounts[k] || 0) + 1;
                }
            });
            var evKeys = Object.keys(evCounts).sort(function (a, b) { return evCounts[b] - evCounts[a]; }).slice(0, 6);
            if (!evKeys.length) {
                var emptyEv = document.createElement('div');
                emptyEv.className = 'gl-facet-na';
                emptyEv.textContent = 'No events tagged on this page.';
                facetEvEl.appendChild(emptyEv);
            } else {
                evKeys.forEach(function (code) {
                    var entry = eventCatalog[code] || {};
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'gl-facet-btn';
                    btn.title = code;
                    var l = document.createElement('span');
                    l.className = 'gl-facet-label';
                    l.textContent = entry.label || code;
                    var c = document.createElement('span');
                    c.className = 'gl-facet-count';
                    c.textContent = String(evCounts[code]);
                    btn.appendChild(l);
                    btn.appendChild(c);
                    btn.addEventListener('click', function () {
                        var term = entry.lucene || ('"' + code + '"');
                        appendQueryTerm(term);
                    });
                    facetEvEl.appendChild(btn);
                });
            }
        }

        // Ports seen on this page (click = select port_id)
        if (facetPortEl) {
            facetPortEl.innerHTML = '';
            var pCounts = {};
            (rows || []).forEach(function (r) {
                var pid = findMatchingPortId(r, devicePorts);
                if (pid !== null) pCounts[pid] = (pCounts[pid] || 0) + 1;
            });
            var pIds = Object.keys(pCounts).sort(function (a, b) { return pCounts[b] - pCounts[a]; }).slice(0, 5);
            pIds.forEach(function (pid) {
                var info = portById[String(pid)];
                if (!info) return;
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'gl-facet-btn' + (state.portId === String(pid) ? ' is-active' : '');
                var l = document.createElement('span');
                l.className = 'gl-facet-label';
                l.textContent = info.name + (info.alias ? ' ' + info.alias : '');
                var c = document.createElement('span');
                c.className = 'gl-facet-count';
                c.textContent = String(pCounts[pid]);
                btn.appendChild(l);
                btn.appendChild(c);
                btn.addEventListener('click', function () {
                    state.portId = state.portId === String(pid) ? '' : String(pid);
                    if (portSelect) portSelect.value = state.portId;
                    state.page = 1;
                    loadLogs();
                });
                facetPortEl.appendChild(btn);
            });
        }

        // Part of the device (subsystems on this page, with × to hide)
        if (facetSubEl) {
            facetSubEl.innerHTML = '';
            var list = Array.isArray(subsystems) ? subsystems.slice(0, 8) : [];
            if (!list.length) {
                var emptySub = document.createElement('div');
                emptySub.className = 'gl-facet-na';
                emptySub.textContent = 'None listed on this page.';
                facetSubEl.appendChild(emptySub);
            } else {
                list.forEach(function (sub) {
                    var token = String(sub.name || '').split('/')[0];
                    var escapedTok = token.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
                    var rowDiv = document.createElement('div');
                    rowDiv.className = 'gl-facet-row';

                    var incBtn = document.createElement('button');
                    incBtn.type = 'button';
                    incBtn.className = 'gl-facet-btn';
                    incBtn.title = 'Filter to ' + sub.name;
                    var l = document.createElement('span');
                    l.className = 'gl-facet-label';
                    l.textContent = sub.name;
                    var c = document.createElement('span');
                    c.className = 'gl-facet-count';
                    c.textContent = String(sub.count);
                    incBtn.appendChild(l);
                    incBtn.appendChild(c);
                    incBtn.addEventListener('click', function () { appendQueryTerm('"' + escapedTok + '"'); });

                    var excBtn = document.createElement('button');
                    excBtn.type = 'button';
                    excBtn.className = 'gl-facet-x';
                    excBtn.title = 'Hide ' + token;
                    excBtn.setAttribute('aria-label', 'Hide ' + token);
                    excBtn.textContent = '×';
                    excBtn.addEventListener('click', function () { appendQueryTerm('NOT "' + escapedTok + '"'); });

                    rowDiv.appendChild(incBtn);
                    rowDiv.appendChild(excBtn);
                    facetSubEl.appendChild(rowDiv);
                });
            }
        }
    }

    function renderHistogram(buckets, unavailable) {
        if (!histoEl) return;
        if (unavailable) {
            histoEl.innerHTML = '<div class="gl-facet-na" style="padding:32px 0;text-align:center;">Chart not available</div>';
            return;
        }
        if (!buckets || !buckets.length) {
            histoEl.innerHTML = '<div class="text-muted text-center" style="padding:34px 0;font-size:12px;">No messages in this time range.</div>';
            return;
        }
        var maxVal = 0;
        buckets.forEach(function (b) { if (b.total > maxVal) maxVal = b.total; });
        if (maxVal === 0) {
            histoEl.innerHTML = '<div class="text-muted text-center" style="padding:34px 0;font-size:12px;">No messages in this time range.</div>';
            return;
        }

        histoEl.innerHTML = '';
        var tip = document.createElement('div');
        tip.className = 'gl-chart-tip';
        tip.style.display = 'none';
        histoEl.appendChild(tip);

        var barsWrap = document.createElement('div');
        barsWrap.className = 'gl-chart-bars';
        barsWrap.setAttribute('role', 'group');
        barsWrap.setAttribute('aria-label', 'Message volume bars');

        var plotH = 88;
        buckets.forEach(function (b, idx) {
            var barBtn = document.createElement('button');
            barBtn.type = 'button';
            barBtn.className = 'gl-chart-bar';
            var axisLbl = b.start_iso ? formatAxisTimeInMode(b.start_iso, state.tzMode) : String(b.bucket || '');
            var fullTime = b.start_iso ? formatTs(b.start_iso) : String(b.bucket || '');
            var tipText = fullTime + ' — ' + b.total + ' total (' + (b.error || 0) + ' err, ' + (b.warning || 0) + ' warn, ' + (b.info || 0) + ' info' + ((b.unknown || 0) > 0 ? ', ' + b.unknown + ' unk' : '') + ')';
            barBtn.setAttribute('aria-label', tipText + '. Click to zoom in.');
            barBtn.setAttribute('title', tipText);

            function addSeg(val, cls) {
                if (!val) return;
                var seg = document.createElement('span');
                seg.className = 'gl-chart-seg ' + cls;
                seg.style.height = Math.max(2, Math.round((val / maxVal) * plotH)) + 'px';
                barBtn.appendChild(seg);
            }
            addSeg(b.error || 0, 'is-err');
            addSeg(b.warning || 0, 'is-warn');
            addSeg(b.info || 0, 'is-info');
            addSeg(b.unknown || 0, 'is-unk');

            function showTip() {
                tip.textContent = tipText;
                tip.style.display = 'block';
                var pct = ((idx + 0.5) / buckets.length) * 100;
                tip.style.left = Math.max(15, Math.min(85, pct)) + '%';
            }
            function hideTip() { tip.style.display = 'none'; }
            barBtn.addEventListener('mouseenter', showTip);
            barBtn.addEventListener('focus', showTip);
            barBtn.addEventListener('mouseleave', hideTip);
            barBtn.addEventListener('blur', hideTip);

            barBtn.addEventListener('click', function () {
                if (!b.start_iso || !b.end_iso) return;
                if (!state.prevWindow) {
                    state.prevWindow = { range: state.range, from: state.from, to: state.to };
                }
                state.from = b.start_iso;
                state.to = b.end_iso;
                state.page = 1;
                if (rangeSelect) rangeSelect.value = 'custom';
                if (absBarEl) absBarEl.style.display = 'flex';
                updateTzUi();
                loadLogs();
            });

            barsWrap.appendChild(barBtn);
        });
        histoEl.appendChild(barsWrap);

        var axis = document.createElement('div');
        axis.className = 'gl-chart-axis';
        var ticks = [0, Math.floor((buckets.length - 1) * 0.25), Math.floor((buckets.length - 1) * 0.5), Math.floor((buckets.length - 1) * 0.75), buckets.length - 1];
        var used = {};
        ticks.forEach(function (i) {
            if (used[i] || !buckets[i]) return;
            used[i] = true;
            var s = document.createElement('span');
            s.textContent = buckets[i].start_iso ? formatAxisTimeInMode(buckets[i].start_iso, state.tzMode) : String(buckets[i].bucket || '');
            axis.appendChild(s);
        });
        histoEl.appendChild(axis);
    }

    function buildRowActions(row) {
        var bar = document.createElement('div');
        bar.className = 'gl-row-actions';

        // 1. Show 5 min around it
        var aroundBtn = document.createElement('button');
        aroundBtn.type = 'button';
        aroundBtn.className = 'btn btn-default btn-xs';
        aroundBtn.textContent = 'Show 5 min around it';
        aroundBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            var d = new Date(row.timestamp || '');
            if (isNaN(d.getTime())) return;
            if (!state.prevWindow) {
                state.prevWindow = { range: state.range, from: state.from, to: state.to };
            }
            state.from = new Date(d.getTime() - 150000).toISOString();
            state.to = new Date(d.getTime() + 150000).toISOString();
            state.page = 1;
            if (rangeSelect) rangeSelect.value = 'custom';
            if (absBarEl) absBarEl.style.display = 'flex';
            updateTzUi();
            loadLogs();
        });
        bar.appendChild(aroundBtn);

        // 2. Hide messages like this
        var hideBtn = document.createElement('button');
        hideBtn.type = 'button';
        hideBtn.className = 'btn btn-default btn-xs';
        hideBtn.textContent = 'Hide messages like this';
        hideBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            var pat = buildHidePatternFromRow(row);
            if (!pat) return;
            var escapedPat = pat.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
            appendQueryTerm('NOT "' + escapedPat + '"');
        });
        bar.appendChild(hideBtn);

        // 3. Open port (only if port is known on this device)
        var matchedPortId = findMatchingPortId(row, devicePorts);
        if (matchedPortId !== null && deviceId) {
            var portLink = document.createElement('a');
            portLink.className = 'btn btn-default btn-xs';
            portLink.href = '/device/' + encodeURIComponent(deviceId) + '/tab=port/port=' + encodeURIComponent(String(matchedPortId)) + '/';
            portLink.textContent = 'Open port';
            portLink.addEventListener('click', function (ev) { ev.stopPropagation(); });
            bar.appendChild(portLink);
        }

        // 4. Copy
        var copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.className = 'btn btn-default btn-xs';
        copyBtn.textContent = 'Copy';
        copyBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            var txt = formatTs(row.timestamp) + ' ' + (row.level_name || '') + ' ' + (row.message || '');
            copyTextWithFallback(txt.trim(), function (ok) {
                copyBtn.textContent = ok ? '✓ Copied' : 'Copy failed';
                setTimeout(function () { copyBtn.textContent = 'Copy'; }, 1500);
            });
        });
        bar.appendChild(copyBtn);

        return bar;
    }

    function buildFieldsGrid(row) {
        var grid = document.createElement('div');
        grid.className = 'gl-fields-grid';
        var allFields = Object.assign({
            source: row.source,
            gl2_remote_ip: row.gl2_remote_ip,
            facility: row.facility,
            level: row.level
        }, row.fields || {});

        Object.keys(allFields).forEach(function (k) {
            var v = allFields[k];
            if (v === null || v === undefined || v === '' || v === '-') return;
            var valStr = (typeof v === 'object') ? JSON.stringify(v) : String(v);
            var item = document.createElement('div');
            item.className = 'gl-field-item';

            var head = document.createElement('div');
            head.className = 'gl-field-head';

            var keyEl = document.createElement('span');
            keyEl.className = 'gl-field-key';
            keyEl.title = k;
            keyEl.textContent = k;

            var acts = document.createElement('span');
            acts.className = 'gl-field-actions';

            var plusBtn = document.createElement('button');
            plusBtn.type = 'button';
            plusBtn.className = 'gl-field-btn text-success';
            plusBtn.textContent = '+Filter';
            plusBtn.addEventListener('click', function (ev) {
                ev.stopPropagation();
                appendFieldFilter(k, valStr, false);
            });

            var minusBtn = document.createElement('button');
            minusBtn.type = 'button';
            minusBtn.className = 'gl-field-btn text-danger';
            minusBtn.textContent = '-Exclude';
            minusBtn.addEventListener('click', function (ev) {
                ev.stopPropagation();
                appendFieldFilter(k, valStr, true);
            });

            acts.appendChild(plusBtn);
            acts.appendChild(minusBtn);
            head.appendChild(keyEl);
            head.appendChild(acts);

            var valEl = document.createElement('div');
            valEl.className = 'gl-field-val';
            valEl.textContent = valStr;

            item.appendChild(head);
            item.appendChild(valEl);
            grid.appendChild(item);
        });
        return grid;
    }

    function bindExpandableRow(tr, detailTr, key) {
        var initiallyOpen = Boolean(key && state.openRowKeys[key]);
        tr.setAttribute('tabindex', '0');
        tr.setAttribute('role', 'button');
        tr.setAttribute('aria-expanded', initiallyOpen ? 'true' : 'false');
        detailTr.style.display = initiallyOpen ? '' : 'none';
        function toggleDetail() {
            var open = detailTr.style.display === 'none';
            detailTr.style.display = open ? '' : 'none';
            tr.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (key) {
                if (open) state.openRowKeys[key] = true;
                else delete state.openRowKeys[key];
            }
        }
        tr.addEventListener('click', toggleDetail);
        tr.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' || ev.key === ' ') {
                ev.preventDefault();
                toggleDetail();
            }
        });
    }

    function normalizePattern(msg) {
        return String(msg || '')
            .replace(/\[\d+\]/g, '[*]')
            .replace(/msg_id\(-?\d+\)/g, 'msg_id(*)')
            .replace(/repeated \d+ times/g, 'repeated * times')
            .replace(/(\.cfg)[A-Za-z0-9]{6}\b/g, '$1*')
            .replace(/\bport \d+\b/g, 'port *');
    }

    function renderGroupedRows(rows) {
        if (!rows || !rows.length) {
            tbody.innerHTML = emptyRowHtml();
            return;
        }
        var groups = {};
        var order = [];
        rows.forEach(function (row) {
            var key = (row.level != null ? row.level : 'x') + '|' + (row.subsystem || '') + '|' + normalizePattern(row.message);
            if (!groups[key]) {
                groups[key] = { key: 'grp:' + key, sample: row, items: [], firstTs: row.timestamp, lastTs: row.timestamp };
                order.push(key);
            }
            groups[key].items.push(row);
            groups[key].firstTs = row.timestamp;
        });

        order.sort(function (a, b) { return groups[b].items.length - groups[a].items.length; });
        tbody.innerHTML = '';

        order.forEach(function (key) {
            var g = groups[key];
            var row = g.sample;
            var cnt = g.items.length;
            var tsHtml = esc(formatTs(g.lastTs));
            if (cnt > 1 && g.firstTs !== g.lastTs) {
                tsHtml += '<div class="text-muted" style="font-size:10px;">since ' + esc(formatTs(g.firstTs)) + '</div>';
            }
            var evHtml = '<span class="gl-cnt-badge">&times;' + cnt + '</span>';
            if (row.subsystem) evHtml += ' <span class="gl-sub-badge">' + esc(row.subsystem) + '</span>';

            var tr = document.createElement('tr');
            tr.className = 'gl-row';
            tr.setAttribute('role', 'row');
            tr.setAttribute('data-sev', sevKey(row.level));
            tr.innerHTML =
                '<td role="cell" style="white-space:nowrap;font-size:11px;" title="' + esc(g.lastTs || '') + '">' + tsHtml + '</td>' +
                '<td role="cell">' + sevBadge(row.level, row.level_name) + '</td>' +
                '<td role="cell">' + evHtml + '</td>' +
                '<td role="cell" class="gl-dt-msg-wrap">' + esc(row.message) + '</td>';

            var detailTr = document.createElement('tr');
            detailTr.className = 'gl-fields-row';
            detailTr.setAttribute('role', 'row');
            var td = document.createElement('td');
            td.colSpan = 4;
            td.setAttribute('role', 'cell');

            td.appendChild(buildRowActions(row));
            if (cnt > 1) {
                var heading = document.createElement('div');
                heading.style.fontSize = '11px';
                heading.style.fontWeight = '600';
                heading.textContent = cnt + ' occurrences on this page:';
                td.appendChild(heading);

                var ul = document.createElement('ul');
                ul.className = 'gl-group-list';
                g.items.slice(0, 25).forEach(function (it) {
                    var li = document.createElement('li');
                    li.textContent = '[' + formatTs(it.timestamp) + '] ' + it.message;
                    ul.appendChild(li);
                });
                td.appendChild(ul);
            }
            td.appendChild(buildFieldsGrid(row));
            detailTr.appendChild(td);
            bindExpandableRow(tr, detailTr, g.key);
            tbody.appendChild(tr);
            tbody.appendChild(detailTr);
        });
    }

    function renderRawRows(rows) {
        if (!rows || !rows.length) {
            tbody.innerHTML = emptyRowHtml();
            return;
        }
        tbody.innerHTML = '';
        rows.forEach(function (row) {
            var rKey = rowStableKey(row);
            var tr = document.createElement('tr');
            tr.className = 'gl-row';
            tr.setAttribute('role', 'row');
            tr.setAttribute('data-sev', sevKey(row.level));

            var matchedPid = findMatchingPortId(row, devicePorts);
            var evParts = [];
            if (row.normalized_event) {
                evParts.push('<span class="gl-ev-tag" title="' + esc(row.normalized_event) + '">' + esc(eventLabelFor(row.normalized_event)) + '</span>');
            } else if (row.subsystem) {
                evParts.push('<span class="gl-sub-badge">' + esc(row.subsystem) + '</span>');
            } else if (row.facility) {
                evParts.push('<span class="text-muted" style="font-size:11px;">' + esc(row.facility) + '</span>');
            }
            if (matchedPid !== null && portById[String(matchedPid)]) {
                evParts.push('<div class="text-muted" style="font-size:11px;">' + esc(portById[String(matchedPid)].name) + '</div>');
            }

            tr.innerHTML =
                '<td role="cell" style="white-space:nowrap;font-size:11px;" title="' + esc(row.timestamp || '') + '">' + esc(formatTs(row.timestamp)) + '</td>' +
                '<td role="cell">' + sevBadge(row.level, row.level_name) + '</td>' +
                '<td role="cell">' + (evParts.join('') || '<span class="text-muted">—</span>') + '</td>' +
                '<td role="cell" class="gl-dt-msg-wrap">' + highlightMsg(row.message, state.q) + '</td>';

            var detailTr = document.createElement('tr');
            detailTr.className = 'gl-fields-row';
            detailTr.setAttribute('role', 'row');
            var td = document.createElement('td');
            td.colSpan = 4;
            td.setAttribute('role', 'cell');
            td.appendChild(buildRowActions(row));
            td.appendChild(buildFieldsGrid(row));
            detailTr.appendChild(td);
            bindExpandableRow(tr, detailTr, rKey);
            tbody.appendChild(tr);
            tbody.appendChild(detailTr);
        });
    }

    function parseJsonOrAuthError(r) {
        if (r.status === 401 || r.status === 419) {
            throw new Error('Please log in again (your session expired).');
        }
        var ct = String(r.headers.get('content-type') || '').toLowerCase();
        var respUrl = String(r.url || '');
        if (r.redirected && /\/login\b/i.test(respUrl)) {
            throw new Error('Please log in again (your session expired).');
        }
        if (!ct.includes('application/json')) {
            if (/\/login\b/i.test(respUrl)) {
                throw new Error('Please log in again (your session expired).');
            }
            throw new Error('The server returned an error (HTTP ' + r.status + ').');
        }
        return r.json();
    }

    function loadTimeline() {
        if (!tlBody || !timelineUrl) return;
        tlBody.innerHTML = '<div class="text-muted text-center" style="padding:16px;">Loading alerts and changes&hellip;</div>';
        var tp = new URLSearchParams();
        if (state.from && state.to) {
            tp.set('from', state.from);
            tp.set('to', state.to);
        } else {
            tp.set('range', String(state.range));
        }
        fetch(timelineUrl + '?' + tp.toString(), { headers: { 'Accept': 'application/json' } })
            .then(parseJsonOrAuthError)
            .then(function (d) {
                var evs = d.events || [];
                var c = d.counts || {};
                if (tlCounts) {
                    tlCounts.textContent = 'Graylog: ' + (c.graylog || 0)
                        + (d.graylog_truncated ? ' (showing the latest 100 messages)' : '')
                        + ' · Alerts: ' + (c.alert || 0) + ' · Eventlog: ' + (c.eventlog || 0);
                }
                if (!evs.length) {
                    tlBody.innerHTML = '<div class="text-muted text-center" style="padding:16px;">No alerts, changes, or notable logs in this window.</div>';
                    return;
                }
                tlBody.innerHTML = evs.map(function (ev) {
                    var cls = 'gl-tl-item' + (ev.severity === 'danger' ? ' gl-tl-danger' : (ev.severity === 'warning' ? ' gl-tl-warning' : (ev.severity === 'success' ? ' gl-tl-success' : '')));
                    var badgeHtml = ev.badge ? ' <span class="gl-ev-tag">' + esc(ev.badge) + '</span>' : '';
                    var ifHtml = ev.interface ? ' <code style="font-size:11px;">' + esc(ev.interface) + '</code>' : '';
                    var actorHtml = '';
                    if (ev.actor && (ev.actor.user || ev.actor.method || ev.actor.source_ip)) {
                        var aParts = [];
                        if (ev.actor.user) aParts.push('User: ' + ev.actor.user);
                        if (ev.actor.method) aParts.push(ev.actor.method);
                        if (ev.actor.source_ip) aParts.push(ev.actor.source_ip);
                        actorHtml = '<div style="font-size:11px;margin-top:2px;" class="text-info">' + esc(aParts.join(' · ')) + '</div>';
                    }
                    var alertFollowHtml = (ev.alerts_after && ev.alerts_after > 0)
                        ? '<div style="font-size:11px;margin-top:2px;" class="text-warning"><strong>' + ev.alerts_after + ' alert(s) followed this config change within 30m</strong></div>'
                        : '';
                    return '<div class="' + cls + '">' +
                        '<div style="font-size:11px;" class="text-muted">' +
                            '<strong title="' + esc(ev.timestamp || '') + '">' + esc(formatTs(ev.timestamp)) + '</strong> · <span class="label label-default">' + esc(ev.source_label) + '</span>' + badgeHtml + ifHtml +
                        '</div>' +
                        '<div style="font-weight:600;margin-top:2px;">' + esc(ev.title) + '</div>' +
                        actorHtml + alertFollowHtml +
                        '<div class="gl-dt-msg-wrap" style="margin-top:2px;">' + esc(ev.message) + '</div>' +
                    '</div>';
                }).join('');
            })
            .catch(function (e) {
                tlBody.innerHTML = '<div class="alert alert-danger">Timeline failed: ' + esc(e.message) + '</div>';
            });
    }

    function renderTable() {
        var col3 = document.getElementById('gl-col3-head');
        if (state.viewMode === 'timeline') {
            if (msgPanel) msgPanel.style.display = 'none';
            if (tlPanel) tlPanel.style.display = '';
            loadTimeline();
            return;
        }
        if (tlPanel) tlPanel.style.display = 'none';
        if (msgPanel) msgPanel.style.display = '';
        if (col3) col3.textContent = state.viewMode === 'grouped' ? 'Repeats' : 'Event';
        updateTzUi();
        if (state.viewMode === 'grouped') {
            renderGroupedRows(state.lastRows);
        } else {
            renderRawRows(state.lastRows);
        }
    }

    var activeController = null;
    var activeFacetController = null;
    var inFlight = false;

    function updatePagingUi(data) {
        var hasExactTotal = state.severityTotals && typeof state.severityTotals.total === 'number'
            ? true
            : (data && typeof data.total === 'number');
        var totalNum = (state.severityTotals && typeof state.severityTotals.total === 'number')
            ? state.severityTotals.total
            : (data && typeof data.total === 'number' ? data.total : null);
        var offset = (state.page - 1) * state.limit;
        var fromRow = state.lastRows.length ? offset + 1 : 0;
        var toRow = offset + state.lastRows.length;
        var totalLabel = hasExactTotal
            ? Number(totalNum).toLocaleString()
            : (state.lastRows.length >= state.limit ? state.limit + ' or more' : String(state.lastRows.length));
        var atHardLimit = (offset + state.limit) >= 10000;
        var atEnd = hasExactTotal ? (toRow >= totalNum) : (state.lastRows.length < state.limit);

        if (summaryEl) {
            summaryEl.textContent = hasExactTotal
                ? Number(totalNum).toLocaleString() + (totalNum === 1 ? ' message' : ' messages')
                : state.lastRows.length + ' shown';
        }
        if (pageInfoEl) {
            pageInfoEl.textContent = state.lastRows.length
                ? (fromRow + ' to ' + toRow + ' of ' + totalLabel + (atHardLimit ? ' · Narrow the search to see older logs' : ''))
                : '0 messages';
        }
        if (prevBtn) prevBtn.disabled = state.page <= 1;
        if (nextBtn) nextBtn.disabled = atEnd || atHardLimit;
    }

    function loadFacets(seq, params) {
        if (activeFacetController && typeof activeFacetController.abort === 'function') {
            activeFacetController.abort();
        }
        activeFacetController = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        var fp = new URLSearchParams(params.toString());
        fp.set('facets_only', '1');
        var opts = { headers: { 'Accept': 'application/json' } };
        if (activeFacetController) opts.signal = activeFacetController.signal;

        if (facetSevEl && !state.severityTotals) {
            facetSevEl.innerHTML = '<div class="gl-facet-na">Loading counts&hellip;</div>';
        }

        fetch(searchUrl + '?' + fp.toString(), opts)
            .then(parseJsonOrAuthError)
            .then(function (fd) {
                if (seq !== state.reqSeq) return;
                if (!fd || !fd.ok || !fd.severity_totals) {
                    state.severityTotals = null;
                    state.facetsError = true;
                    renderSeverityFacet(null, true);
                    renderHistogram([], true);
                    updatePagingUi(null);
                    return;
                }
                state.severityTotals = fd.severity_totals;
                state.facetsError = false;
                renderSeverityFacet(fd.severity_totals, false);
                renderHistogram(fd.histogram || [], false);
                updatePagingUi(fd);
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') return;
                if (seq !== state.reqSeq) return;
                state.severityTotals = null;
                state.facetsError = true;
                renderSeverityFacet(null, true);
                renderHistogram([], true);
                updatePagingUi(null);
            });
    }

    function loadLogs(isAutoRefresh) {
        if (isAutoRefresh && inFlight) return;
        if (activeController && typeof activeController.abort === 'function') {
            activeController.abort();
        }
        if (activeFacetController && typeof activeFacetController.abort === 'function') {
            activeFacetController.abort();
        }
        activeController = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        inFlight = true;
        var mySeq = ++state.reqSeq;

        renderActiveChips();
        syncShareUrl();
        updateExportLinks();
        if (errBox) errBox.style.display = 'none';
        if (ambigBox) ambigBox.style.display = 'none';
        if (!isAutoRefresh && tbody) {
            tbody.innerHTML = '<tr role="row"><td colspan="4" role="cell" class="text-center text-muted" style="padding:18px;">Loading messages&hellip;</td></tr>';
        }

        var params = buildParams();
        var msgParams = new URLSearchParams(params.toString());
        msgParams.set('defer_facets', '1');
        var fetchOpts = { headers: { 'Accept': 'application/json' } };
        if (activeController) fetchOpts.signal = activeController.signal;

        fetch(searchUrl + '?' + msgParams.toString(), fetchOpts)
            .then(parseJsonOrAuthError)
            .then(function (data) {
                if (mySeq !== state.reqSeq) return;
                if (!data.ok && data.error && errBox) {
                    errBox.style.display = 'block';
                    errBox.textContent = data.error;
                }
                state.lastRows = data.rows || [];
                state.severityTotals = data.severity_totals || null;

                var suppressed = Array.isArray(data.suppressed_aliases) ? data.suppressed_aliases : [];
                if (ambigBox) {
                    if (shouldShowAmbiguousNotice(data, state)) {
                        ambigBox.innerHTML = buildAmbiguousNoticeHtml(suppressed, identityUrl);
                        ambigBox.style.display = 'block';
                    } else {
                        ambigBox.style.display = 'none';
                    }
                }

                renderRowScopedFacets(state.lastRows, data.subsystems || []);
                renderTable();
                updatePagingUi(data);

                if (data.deep_link && deepLink) {
                    deepLink.href = data.deep_link;
                    deepLink.style.display = '';
                }

                // Load full-window severity facets & histogram AFTER messages render
                if (data.ok) {
                    if (data.facets_deferred) {
                        loadFacets(mySeq, params);
                    } else {
                        renderSeverityFacet(data.severity_totals, !data.severity_totals);
                        renderHistogram(data.histogram || [], false);
                    }
                } else {
                    renderSeverityFacet(null, true);
                    renderHistogram([], true);
                }
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') return;
                if (mySeq !== state.reqSeq) return;
                if (errBox) {
                    errBox.style.display = 'block';
                    errBox.textContent = 'Request failed: ' + err.message;
                }
                if (tbody) tbody.innerHTML = '';
                renderSeverityFacet(null, true);
                renderHistogram([], true);
            })
            .finally(function () {
                inFlight = false;
            });
    }

    // Search form
    document.getElementById('gl-search-form').addEventListener('submit', function (e) {
        e.preventDefault();
        setBaseQuery(queryInput.value);
        state.page = 1;
        loadLogs();
    });

    if (clearBtn) {
        clearBtn.addEventListener('click', function () {
            setBaseQuery('');
            state.portId = '';
            state.level = '';
            state.stream = '';
            state.page = 1;
            if (portSelect) portSelect.value = '';
            if (streamSelect) streamSelect.value = '';
            if (state.from && state.to) {
                resetToRelativeRange();
                return;
            }
            loadLogs();
        });
    }

    if (zoomOutBtn) {
        zoomOutBtn.addEventListener('click', function () {
            resetToRelativeRange();
        });
    }

    // Range select
    if (rangeSelect) {
        rangeSelect.addEventListener('change', function () {
            var val = rangeSelect.value;
            if (val === 'custom') {
                if (absBarEl) absBarEl.style.display = 'flex';
                if (!state.from || !state.to) {
                    var now = new Date();
                    var prev = new Date(now.getTime() - state.range * 1000);
                    if (absFromEl) absFromEl.value = isoToDatetimeLocalInput(prev.toISOString(), state.tzMode);
                    if (absToEl) absToEl.value = isoToDatetimeLocalInput(now.toISOString(), state.tzMode);
                }
                updateTzUi();
                return;
            }
            if (absBarEl) absBarEl.style.display = 'none';
            state.from = '';
            state.to = '';
            state.prevWindow = null;
            state.range = parseInt(val, 10) || 3600;
            state.page = 1;
            loadLogs();
        });
    }

    // Custom date bar (always converted to UTC ISO before requesting server)
    var absApply = document.getElementById('gl-abs-apply');
    if (absApply && absFromEl && absToEl) {
        absApply.addEventListener('click', function () {
            var fIso = datetimeLocalInputToUtcIso(absFromEl.value, state.tzMode);
            var tIso = datetimeLocalInputToUtcIso(absToEl.value, state.tzMode);
            if (!fIso || !tIso) return;
            state.prevWindow = { range: state.range, from: '', to: '' };
            state.from = fIso;
            state.to = tIso;
            state.page = 1;
            loadLogs();
        });
    }
    var absReset = document.getElementById('gl-abs-reset');
    if (absReset) {
        absReset.addEventListener('click', function () {
            resetToRelativeRange();
        });
    }

    // Port search + selects
    var portSearchEl = document.getElementById('gl-port-search');
    if (portSearchEl && portSelect) {
        var allPortOpts = Array.prototype.slice.call(portSelect.options).map(function (o) {
            return { value: o.value, text: o.text };
        });
        portSearchEl.addEventListener('input', function () {
            var needle = portSearchEl.value.trim().toLowerCase();
            var curVal = portSelect.value;
            portSelect.innerHTML = '';
            allPortOpts.forEach(function (opt) {
                if (opt.value === '' || opt.value === curVal || needle === '' || opt.text.toLowerCase().indexOf(needle) !== -1) {
                    var el = document.createElement('option');
                    el.value = opt.value;
                    el.text = opt.text;
                    if (opt.value === curVal) el.selected = true;
                    portSelect.appendChild(el);
                }
            });
        });
    }

    [portSelect, streamSelect, limitSelect].forEach(function (el) {
        if (!el) return;
        el.addEventListener('change', function () {
            state.portId = portSelect ? portSelect.value : '';
            state.stream = streamSelect ? streamSelect.value : '';
            state.limit = limitSelect ? (parseInt(limitSelect.value, 10) || 50) : 50;
            state.page = 1;
            loadLogs();
        });
    });

    // Timezone switch (remembered in localStorage)
    if (tzBtn) {
        tzBtn.addEventListener('click', function () {
            state.tzMode = state.tzMode === 'local' ? 'utc' : 'local';
            try { localStorage.setItem(tzKey, state.tzMode); } catch (e) {}
            updateTzUi();
            renderActiveChips();
            renderTable();
            if (!state.facetsError && state.severityTotals) {
                loadFacets(state.reqSeq, buildParams());
            }
        });
    }

    // Share link
    var copyLinkBtn = document.getElementById('gl-copy-link-btn');
    if (copyLinkBtn) {
        copyLinkBtn.addEventListener('click', function () {
            syncShareUrl();
            copyTextWithFallback(window.location.href, function (ok) {
                copyLinkBtn.textContent = ok ? '✓ Copied' : 'Copy failed';
                setTimeout(function () { copyLinkBtn.textContent = 'Share link'; }, 1500);
            });
        });
    }

    if (csvLink) csvLink.addEventListener('click', function () { setExportOpen(false); });
    if (jsonLink) jsonLink.addEventListener('click', function () { setExportOpen(false); });

    // Saved searches (Settings filters + browser localStorage key preserved!)
    var bmKey = 'librenms_graylog_bookmarks_v1';
    var bmListEl = document.getElementById('gl-bookmarks-list');
    var bmBtn = document.getElementById('gl-bookmark-btn');
    function loadBookmarks() {
        try { return JSON.parse(localStorage.getItem(bmKey) || '[]') || []; } catch (e) { return []; }
    }
    function renderBookmarks() {
        if (!bmListEl) return;
        var list = loadBookmarks();
        bmListEl.innerHTML = '';
        if (!list.length) {
            var empty = document.createElement('div');
            empty.className = 'gl-facet-na';
            empty.textContent = 'No saved searches yet.';
            bmListEl.appendChild(empty);
            return;
        }
        list.forEach(function (bm, idx) {
            var row = document.createElement('div');
            row.className = 'gl-facet-row';
            var go = document.createElement('button');
            go.type = 'button';
            go.className = 'gl-dt-dd-item';
            go.textContent = bm.name;
            go.addEventListener('click', function () {
                setBaseQuery(bm.q || '');
                state.level = bm.level || '';
                state.stream = bm.stream || '';
                if (streamSelect) streamSelect.value = state.stream;
                state.page = 1;
                setSavedOpen(false);
                loadLogs();
            });
            var del = document.createElement('button');
            del.type = 'button';
            del.className = 'gl-facet-x';
            del.setAttribute('aria-label', 'Delete ' + bm.name);
            del.textContent = '×';
            del.addEventListener('click', function (ev) {
                ev.stopPropagation();
                var cur = loadBookmarks();
                cur.splice(idx, 1);
                try { localStorage.setItem(bmKey, JSON.stringify(cur)); } catch (e) {}
                renderBookmarks();
            });
            row.appendChild(go);
            row.appendChild(del);
            bmListEl.appendChild(row);
        });
    }
    if (bmBtn) {
        bmBtn.addEventListener('click', function () {
            var name = window.prompt('Name for this saved search:', state.q || 'Custom filter');
            if (!name || !name.trim()) return;
            var cur = loadBookmarks();
            cur.push({ name: name.trim().slice(0, 40), q: state.q, level: state.level, stream: state.stream });
            try { localStorage.setItem(bmKey, JSON.stringify(cur.slice(-12))); } catch (e) {}
            renderBookmarks();
            setSavedOpen(true);
        });
    }
    document.querySelectorAll('.gl-saved-qf').forEach(function (btn) {
        btn.addEventListener('click', function () {
            setBaseQuery(btn.getAttribute('data-qf-query') || '');
            state.level = btn.getAttribute('data-qf-level') || '';
            state.page = 1;
            setSavedOpen(false);
            loadLogs();
        });
    });
    renderBookmarks();

    // View mode tabs
    document.querySelectorAll('.gl-view-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.gl-view-btn').forEach(function (b) {
                var active = b === btn;
                b.className = 'btn ' + (active ? 'btn-primary' : 'btn-default') + ' gl-view-btn';
                b.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            state.viewMode = btn.getAttribute('data-view') || 'raw';
            syncShareUrl();
            renderTable();
        });
    });

    // Live mode & refresh interval (preserves open rows and current page!)
    function applyAutoRefresh(sec) {
        if (state.timer) { clearInterval(state.timer); state.timer = null; }
        state.liveIntervalSec = sec;
        if (autoRefreshEl) autoRefreshEl.value = String(sec);
        if (liveBtn) {
            liveBtn.setAttribute('aria-pressed', sec > 0 ? 'true' : 'false');
            liveBtn.textContent = sec > 0 ? ('Live: on (' + sec + 's)') : 'Live: off';
        }
        if (sec > 0) {
            state.timer = setInterval(function () { loadLogs(true); }, sec * 1000);
        }
    }

    if (liveBtn) {
        liveBtn.addEventListener('click', function () {
            applyAutoRefresh(state.liveIntervalSec > 0 ? 0 : 15);
        });
    }
    if (autoRefreshEl) {
        autoRefreshEl.addEventListener('change', function (e) {
            applyAutoRefresh(parseInt(e.target.value, 10) || 0);
        });
    }
    var refreshBtn = document.getElementById('gl-refresh-btn');
    if (refreshBtn) refreshBtn.addEventListener('click', function () { loadLogs(false); });

    // Quick Diagnosis / AI Investigation
    var aiBtn = document.getElementById('gl-ai-btn');
    var aiPanel = document.getElementById('gl-ai-panel');
    var aiClose = document.getElementById('gl-ai-close');
    var aiForm = document.getElementById('gl-ai-form');
    var aiQ = document.getElementById('gl-ai-question');
    var aiOut = document.getElementById('gl-ai-output');
    var aiModeBadge = document.getElementById('gl-ai-mode-badge');
    var aiConfBadge = document.getElementById('gl-ai-conf-badge');

    function runAiInvestigation() {
        if (!investigateUrl || !aiOut) return;
        aiOut.innerHTML = '<div class="text-muted">Analyzing bounded, redacted evidence&hellip;</div>';
        var body = new URLSearchParams();
        body.append('_token', csrf);
        if (state.from && state.to) {
            body.append('from', state.from);
            body.append('to', state.to);
        } else {
            body.append('range', String(state.range));
        }
        if (aiQ && aiQ.value.trim()) body.append('question', aiQ.value.trim());

        fetch(investigateUrl, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        })
        .then(parseJsonOrAuthError)
        .then(function (d) {
            if (aiModeBadge) {
                aiModeBadge.textContent = d.mode === 'local_llm' ? 'Local LLM' : 'Deterministic';
                aiModeBadge.style.display = '';
            }
            if (aiConfBadge) {
                aiConfBadge.textContent = d.confidence ? ('Confidence: ' + d.confidence) : '';
                aiConfBadge.style.display = d.confidence ? '' : 'none';
            }
            var parts = [];
            parts.push('<div style="margin-bottom:8px;"><strong>Likely cause:</strong> ' + esc(d.likely_cause || '') + '</div>');
            if (d.evidence && d.evidence.length) {
                parts.push('<div style="margin-bottom:8px;"><strong>Evidence (timestamped):</strong><ul style="margin:4px 0 0 0;padding-left:18px;">' +
                    d.evidence.map(function (e) { return '<li style="font-family:monospace;font-size:11px;">' + esc(e) + '</li>'; }).join('') + '</ul></div>');
            }
            if (d.hypotheses && d.hypotheses.length) {
                parts.push('<div style="margin-bottom:8px;"><strong>Hypotheses:</strong><ul style="margin:4px 0 0 0;padding-left:18px;">' +
                    d.hypotheses.map(function (h) { return '<li>' + esc(h) + '</li>'; }).join('') + '</ul></div>');
            }
            if (d.recommended_checks && d.recommended_checks.length) {
                parts.push('<div><strong>Recommended read-only checks:</strong><ul style="margin:4px 0 0 0;padding-left:18px;">' +
                    d.recommended_checks.map(function (c) { return '<li>' + esc(c) + '</li>'; }).join('') + '</ul></div>');
            }
            aiOut.innerHTML = parts.join('');
        })
        .catch(function (e) {
            aiOut.innerHTML = '<div class="text-danger">Investigation failed: ' + esc(e.message) + '</div>';
        });
    }

    if (aiBtn && aiPanel) {
        aiBtn.addEventListener('click', function () {
            var isHidden = aiPanel.style.display === 'none';
            aiPanel.style.display = isHidden ? '' : 'none';
            if (isHidden && aiQ) aiQ.focus();
        });
    }
    if (aiClose && aiPanel) {
        aiClose.addEventListener('click', function () { aiPanel.style.display = 'none'; });
    }
    if (aiForm) {
        aiForm.addEventListener('submit', function (e) {
            e.preventDefault();
            runAiInvestigation();
        });
    }

    if (prevBtn) prevBtn.addEventListener('click', function () { if (state.page > 1) { state.page--; loadLogs(); } });
    if (nextBtn) nextBtn.addEventListener('click', function () { state.page++; loadLogs(); });

    setBaseQuery(state.q);
    updateTzUi();
    loadLogs();
})();
</script>
