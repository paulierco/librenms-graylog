<script>
(function () {
    function esc(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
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

    if (typeof window !== 'undefined') {
        window.__glDeviceNotice = {
            shouldShowAmbiguousNotice: shouldShowAmbiguousNotice,
            buildAmbiguousNoticeHtml: buildAmbiguousNoticeHtml
        };
    }

    var root = document.getElementById('gl-device-app');
    if (!root) return;

    var searchUrl = root.getAttribute('data-search-url');
    var timelineUrl = root.getAttribute('data-timeline-url');
    var investigateUrl = root.getAttribute('data-investigate-url');
    var exportUrl = root.getAttribute('data-export-url');
    var identityUrl = root.getAttribute('data-identity-url') || '';
    var csrf = root.getAttribute('data-csrf');

    var state = {
        range: parseInt(root.getAttribute('data-default-range') || '3600', 10),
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
        tzMode: 'utc',
        lastRows: [],
        timer: null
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
    var subBar = document.getElementById('gl-sub-bar');
    var summaryEl = document.getElementById('gl-summary-count');
    var winTotalsEl = document.getElementById('gl-window-totals');
    var pageInfoEl = document.getElementById('gl-page-info');
    var prevBtn = document.getElementById('gl-prev-btn');
    var nextBtn = document.getElementById('gl-next-btn');
    var deepLink = document.getElementById('gl-deep-link');
    var csvLink = document.getElementById('gl-export-csv');
    var jsonLink = document.getElementById('gl-export-json');
    var queryInput = document.getElementById('gl-query');
    var portSelect = document.getElementById('gl-port');
    var streamSelect = document.getElementById('gl-stream');
    var levelSelect = document.getElementById('gl-level');
    var limitSelect = document.getElementById('gl-limit');
    var autoRefreshEl = document.getElementById('gl-autorefresh');
    var moreWrap = document.getElementById('gl-more-wrap');
    var moreBtn = document.getElementById('gl-more-btn');
    var moreMenu = document.getElementById('gl-more-menu');
    var moreBadge = document.getElementById('gl-more-badge');
    var tsColHead = document.getElementById('gl-ts-col-head');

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

    function updateMoreBadge() {
        if (!moreBadge) return;
        var active = 0;
        if (state.portId) active++;
        if (state.stream) active++;
        if (autoRefreshEl && parseInt(autoRefreshEl.value || '0', 10) > 0) active++;
        moreBadge.textContent = String(active);
        moreBadge.style.display = active > 0 ? 'inline-block' : 'none';
    }

    function setMoreOpen(open) {
        if (!moreMenu || !moreBtn) return;
        moreMenu.style.display = open ? 'block' : 'none';
        moreBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    if (moreBtn && moreMenu) {
        moreBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            setMoreOpen(moreMenu.style.display === 'none');
        });
        document.addEventListener('click', function (ev) {
            if (moreWrap && !moreWrap.contains(ev.target)) {
                setMoreOpen(false);
            }
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') {
                setMoreOpen(false);
            }
        });
    }

    function sevKey(level) {
        if (level === null || level === undefined) return 'unknown';
        if (level <= 3) return 'err';
        if (level === 4) return 'warn';
        return level <= 6 ? 'info' : 'debug';
    }

    function emptyRowHtml() {
        return '<tr><td colspan="5" style="padding:14px;"><div class="gl-empty">' +
            '<div class="gl-empty-icon"><i class="fa fa-inbox" aria-hidden="true"></i></div>' +
            '<div><div class="gl-empty-title">No logs found</div>' +
            '<div class="gl-empty-body">Try a longer time range, or clear the search and filters.</div></div></div></td></tr>';
    }

    function sevBadge(level, name) {
        var cls = 'gl-sev-debug';
        if (level !== null && level <= 3) cls = 'gl-sev-err';
        else if (level === 4) cls = 'gl-sev-warn';
        else if (level !== null && level <= 6) cls = 'gl-sev-info';
        var label = (level !== null ? '(' + level + ') ' : '') + (name || 'Unknown');
        return '<span class="gl-sev-badge ' + cls + '">' + esc(label) + '</span>';
    }

    function formatTs(iso) {
        if (!iso) return '';
        if (state.tzMode !== 'local') return String(iso);
        var d = new Date(iso);
        if (isNaN(d.getTime())) return String(iso);
        return d.getFullYear() + '-' +
            String(d.getMonth() + 1).padStart(2, '0') + '-' +
            String(d.getDate()).padStart(2, '0') + ' ' +
            String(d.getHours()).padStart(2, '0') + ':' +
            String(d.getMinutes()).padStart(2, '0') + ':' +
            String(d.getSeconds()).padStart(2, '0');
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
        p.delete('limit');
        p.delete('page');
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

    function renderSubsystemChips(subsystems) {
        if (!subBar) return;
        if (!subsystems || !subsystems.length) {
            subBar.style.display = 'none';
            subBar.innerHTML = '';
            return;
        }
        subBar.style.display = 'flex';
        subBar.innerHTML = '';

        var lbl = document.createElement('span');
        lbl.className = 'text-muted';
        lbl.style.fontSize = '11px';
        lbl.textContent = 'Subsystems (click to filter, × to hide):';
        subBar.appendChild(lbl);

        subsystems.forEach(function (sub) {
            var token = String(sub.name || '').split('/')[0];
            var escapedTok = token.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
            var chip = document.createElement('span');
            chip.className = 'gl-sub-chip';

            var incBtn = document.createElement('button');
            incBtn.type = 'button';
            incBtn.className = 'gl-sub-chip-btn';
            incBtn.title = 'Filter to ' + sub.name;
            incBtn.textContent = sub.name + ' (' + sub.count + ')';
            incBtn.addEventListener('click', function () { appendQueryTerm('"' + escapedTok + '"'); });

            var excBtn = document.createElement('button');
            excBtn.type = 'button';
            excBtn.className = 'gl-sub-chip-x';
            excBtn.title = 'Exclude ' + token + ' from results';
            excBtn.textContent = '×';
            excBtn.addEventListener('click', function () { appendQueryTerm('NOT "' + escapedTok + '"'); });

            chip.appendChild(incBtn);
            chip.appendChild(excBtn);
            subBar.appendChild(chip);
        });
    }

    function renderHistogram(buckets) {
        if (!buckets || !buckets.length) {
            histoEl.innerHTML = '<div class="text-muted text-center" style="padding-top:26px;font-size:12px;">No messages in selected window</div>';
            return;
        }
        var maxVal = 0;
        buckets.forEach(function (b) { if (b.total > maxVal) maxVal = b.total; });
        if (maxVal === 0) {
            histoEl.innerHTML = '<div class="text-muted text-center" style="padding-top:26px;font-size:12px;">No messages in selected window</div>';
            return;
        }
        var w = 1000, h = 76, padB = 18, plotH = h - padB;
        var step = (w - 10) / buckets.length;
        var barW = Math.max(4, Math.min(48, Math.floor(step) - 2));
        var svg = ['<svg viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none" style="width:100%;height:76px;display:block;">'];
        svg.push('<line x1="5" y1="' + plotH + '" x2="' + (w - 5) + '" y2="' + plotH + '" stroke="currentColor" stroke-opacity="0.15" stroke-width="1" />');

        buckets.forEach(function (b, idx) {
            var x = 5 + idx * step + Math.max(0, (step - barW) / 2);
            var hUnk = ((b.unknown || 0) / maxVal) * plotH;
            var hInfo = (b.info / maxVal) * plotH;
            var hWarn = (b.warning / maxVal) * plotH;
            var hErr = (b.error / maxVal) * plotH;
            var y = plotH;

            if (b.total === 0) {
                svg.push('<rect x="' + x.toFixed(1) + '" y="0" width="' + barW + '" height="' + plotH + '" fill="transparent"><title>' + esc(b.bucket) + ': 0 messages</title></rect>');
            }
            if (hUnk > 0) {
                y -= hUnk;
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hUnk.toFixed(1) + '" style="fill:var(--gl-idle)"><title>' + esc(b.bucket) + ': ' + (b.unknown || 0) + ' unknown severity</title></rect>');
            }
            if (hInfo > 0) {
                y -= hInfo;
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hInfo.toFixed(1) + '" style="fill:var(--gl-info)"><title>' + esc(b.bucket) + ': ' + b.total + ' total (' + b.error + ' err, ' + b.warning + ' warn, ' + b.info + ' info' + ((b.unknown || 0) > 0 ? ', ' + b.unknown + ' unk' : '') + ')</title></rect>');
            }
            if (hWarn > 0) {
                y -= hWarn;
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hWarn.toFixed(1) + '" style="fill:var(--gl-warn)"><title>' + esc(b.bucket) + ': ' + b.warning + ' warning</title></rect>');
            }
            if (hErr > 0) {
                y -= hErr;
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hErr.toFixed(1) + '" style="fill:var(--gl-err)"><title>' + esc(b.bucket) + ': ' + b.error + ' error</title></rect>');
            }
            if (b.start_iso && b.end_iso) {
                svg.push('<rect class="gl-histo-zoom" data-start-iso="' + esc(b.start_iso) + '" data-end-iso="' + esc(b.end_iso) + '" x="' + x.toFixed(1) + '" y="0" width="' + barW + '" height="' + plotH + '" fill="transparent" style="cursor:pointer;"><title>' + esc(b.bucket) + ': ' + b.total + ' total (click to zoom)</title></rect>');
            }
            if (idx === 0 || idx === buckets.length - 1 || idx % Math.max(1, Math.floor(buckets.length / 6)) === 0) {
                svg.push('<text x="' + x.toFixed(1) + '" y="' + (h - 3) + '" font-size="11" fill="currentColor" opacity="0.65">' + esc(b.bucket) + '</text>');
            }
        });
        svg.push('</svg>');
        histoEl.innerHTML = svg.join('');
        histoEl.querySelectorAll('.gl-histo-zoom').forEach(function (rect) {
            rect.addEventListener('click', function () {
                var sIso = rect.getAttribute('data-start-iso');
                var eIso = rect.getAttribute('data-end-iso');
                if (!sIso || !eIso) return;
                state.from = sIso;
                state.to = eIso;
                state.page = 1;
                var absBar = document.getElementById('gl-abs-bar');
                if (absBar) absBar.style.display = 'flex';
                var absFrom = document.getElementById('gl-abs-from');
                var absTo = document.getElementById('gl-abs-to');
                if (absFrom) absFrom.value = sIso.slice(0, 16);
                if (absTo) absTo.value = eIso.slice(0, 16);
                document.querySelectorAll('.gl-range-btn').forEach(function (b) { b.className = 'btn btn-default gl-range-btn'; });
                var absTgl = document.getElementById('gl-abs-toggle');
                if (absTgl) absTgl.className = 'btn btn-primary';
                loadLogs();
            });
        });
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

    function bindExpandableRow(tr, detailTr) {
        tr.setAttribute('tabindex', '0');
        tr.setAttribute('role', 'button');
        tr.setAttribute('aria-expanded', 'false');
        function toggleDetail() {
            var open = detailTr.style.display === 'none';
            detailTr.style.display = open ? '' : 'none';
            tr.setAttribute('aria-expanded', open ? 'true' : 'false');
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
                groups[key] = { sample: row, items: [], firstTs: row.timestamp, lastTs: row.timestamp };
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

            var tr = document.createElement('tr');
            tr.className = 'gl-row';
            tr.setAttribute('data-sev', sevKey(row.level));
            tr.innerHTML =
                '<td style="white-space:nowrap;font-size:12px;">' + tsHtml + '</td>' +
                '<td>' + sevBadge(row.level, row.level_name) + '</td>' +
                '<td>' + (row.subsystem ? '<span class="gl-sub-badge">' + esc(row.subsystem) + '</span>' : '<span class="text-muted">—</span>') + '</td>' +
                '<td style="font-size:12px;"><span class="gl-cnt-badge">&times;' + cnt + '</span></td>' +
                '<td class="gl-msg-cell">' + esc(row.message) + '</td>';

            var detailTr = document.createElement('tr');
            detailTr.className = 'gl-fields-row';
            detailTr.style.display = 'none';
            var td = document.createElement('td');
            td.colSpan = 5;

            if (cnt > 1) {
                var heading = document.createElement('div');
                heading.style.fontSize = '11px';
                heading.style.fontWeight = '600';
                heading.textContent = cnt + ' occurrences in this page:';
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
            bindExpandableRow(tr, detailTr);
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
            var tr = document.createElement('tr');
            tr.className = 'gl-row';
            tr.setAttribute('data-sev', sevKey(row.level));
            var subHtml = row.subsystem ? '<span class="gl-sub-badge">' + esc(row.subsystem) + '</span>' : '<code>' + esc(row.source || row.gl2_remote_ip) + '</code>';
            if (row.normalized_event) {
                subHtml += '<div><span class="gl-ev-tag">' + esc(row.normalized_event) + '</span></div>';
            }
            tr.innerHTML =
                '<td style="white-space:nowrap;font-size:12px;">' + esc(formatTs(row.timestamp)) + '</td>' +
                '<td>' + sevBadge(row.level, row.level_name) + '</td>' +
                '<td>' + subHtml + '</td>' +
                '<td style="font-size:12px;">' + esc(row.facility) + '</td>' +
                '<td class="gl-msg-cell">' + highlightMsg(row.message, state.q) + '</td>';

            var detailTr = document.createElement('tr');
            detailTr.className = 'gl-fields-row';
            detailTr.style.display = 'none';
            var td = document.createElement('td');
            td.colSpan = 5;
            td.appendChild(buildFieldsGrid(row));
            detailTr.appendChild(td);
            bindExpandableRow(tr, detailTr);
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
        tlBody.innerHTML = '<div class="text-muted text-center" style="padding: 16px;">Loading correlated incident timeline…</div>';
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
                    tlBody.innerHTML = '<div class="text-muted text-center" style="padding: 16px;">No correlated incidents, alerts, or notable logs in this window.</div>';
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
                            '<strong>' + esc(formatTs(ev.timestamp)) + '</strong> · <span class="label label-default">' + esc(ev.source_label) + '</span>' + badgeHtml + ifHtml +
                        '</div>' +
                        '<div style="font-weight:600;margin-top:2px;">' + esc(ev.title) + '</div>' +
                        actorHtml + alertFollowHtml +
                        '<div class="gl-msg-cell" style="margin-top:2px;">' + esc(ev.message) + '</div>' +
                    '</div>';
                }).join('');
            })
            .catch(function (e) {
                tlBody.innerHTML = '<div class="alert alert-danger">Timeline failed: ' + esc(e.message) + '</div>';
            });
    }

    function renderTable() {
        if (state.viewMode === 'timeline') {
            if (msgPanel) msgPanel.style.display = 'none';
            if (tlPanel) tlPanel.style.display = '';
            loadTimeline();
            return;
        }
        if (tlPanel) tlPanel.style.display = 'none';
        if (msgPanel) msgPanel.style.display = '';
        var col4 = document.getElementById('gl-col4-head');
        if (col4) col4.textContent = state.viewMode === 'grouped' ? 'Count' : 'Facility';
        if (tsColHead) tsColHead.textContent = state.tzMode === 'local' ? 'Timestamp (Local)' : 'Timestamp (UTC)';
        if (state.viewMode === 'grouped') {
            renderGroupedRows(state.lastRows);
        } else {
            renderRawRows(state.lastRows);
        }
    }

    var activeController = null;
    var inFlight = false;

    function loadLogs(isAutoRefresh) {
        if (isAutoRefresh && inFlight) return;
        if (activeController && typeof activeController.abort === 'function') {
            activeController.abort();
        }
        activeController = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        inFlight = true;

        updateMoreBadge();
        syncShareUrl();
        updateExportLinks();
        errBox.style.display = 'none';
        if (ambigBox) ambigBox.style.display = 'none';
        if (!isAutoRefresh) {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted" style="padding:18px;">Querying Graylog 7…</td></tr>';
        }

        var fetchOpts = { headers: { 'Accept': 'application/json' } };
        if (activeController) fetchOpts.signal = activeController.signal;

        fetch(searchUrl + '?' + buildParams().toString(), fetchOpts)
            .then(parseJsonOrAuthError)
            .then(function (data) {
                if (!data.ok && data.error) {
                    errBox.style.display = 'block';
                    errBox.textContent = data.error;
                }
                state.lastRows = data.rows || [];
                var suppressed = Array.isArray(data.suppressed_aliases) ? data.suppressed_aliases : [];
                if (ambigBox) {
                    if (shouldShowAmbiguousNotice(data, state)) {
                        ambigBox.innerHTML = buildAmbiguousNoticeHtml(suppressed, identityUrl);
                        ambigBox.style.display = 'block';
                    } else {
                        ambigBox.style.display = 'none';
                    }
                }
                renderSubsystemChips(data.subsystems || []);
                renderHistogram(data.histogram || []);
                renderTable();

                var st = data.severity_totals;
                if (st && winTotalsEl) {
                    var unkHtml = Number(st.unknown || 0) > 0
                        ? ' &nbsp; <span class="gl-key-unk">&#9632; Unknown: <strong>' + Number(st.unknown).toLocaleString() + '</strong></span>'
                        : '';
                    winTotalsEl.innerHTML =
                        '<span class="gl-key-err">&#9632; Error (&le;3): <strong>' + Number(st.error || 0).toLocaleString() + '</strong></span> &nbsp; ' +
                        '<span class="gl-key-warn">&#9632; Warning (4): <strong>' + Number(st.warning || 0).toLocaleString() + '</strong></span> &nbsp; ' +
                        '<span class="gl-key-info">&#9632; Info/Debug (5-7): <strong>' + Number(st.info || 0).toLocaleString() + '</strong></span>' +
                        unkHtml;
                }

                var hasExactTotal = typeof data.total === 'number';
                var totalLabel = hasExactTotal
                    ? Number(data.total).toLocaleString()
                    : (state.lastRows.length >= state.limit ? state.limit + ' or more' : state.lastRows.length + ' or more');
                var offset = (state.page - 1) * state.limit;
                var atHardLimit = (offset + state.limit) >= 10000;
                var atEnd = hasExactTotal ? (offset + state.lastRows.length >= data.total) : (state.lastRows.length < state.limit);
                summaryEl.textContent = '(' + state.lastRows.length + ' shown / ' + totalLabel + ' in window)';
                pageInfoEl.textContent = 'Page ' + state.page + ' — showing ' + state.lastRows.length + ' of ' + totalLabel
                    + (atHardLimit ? ' · Narrow the search to see older logs' : '');
                prevBtn.disabled = state.page <= 1;
                nextBtn.disabled = atEnd || atHardLimit;
                if (data.deep_link && deepLink) {
                    deepLink.href = data.deep_link;
                    deepLink.style.display = '';
                }
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') return;
                errBox.style.display = 'block';
                errBox.textContent = 'Request failed: ' + err.message;
                tbody.innerHTML = '';
            })
            .finally(function () {
                inFlight = false;
            });
    }

    document.getElementById('gl-search-form').addEventListener('submit', function (e) {
        e.preventDefault();
        setBaseQuery(queryInput.value);
        state.stream = streamSelect ? streamSelect.value : '';
        state.level = levelSelect ? levelSelect.value : '';
        state.limit = limitSelect ? (parseInt(limitSelect.value, 10) || 50) : 50;
        state.page = 1;
        loadLogs();
    });

    document.getElementById('gl-clear-btn').addEventListener('click', function () {
        setBaseQuery('');
        state.portId = '';
        state.level = '';
        state.stream = '';
        state.page = 1;
        if (portSelect) portSelect.value = '';
        if (levelSelect) levelSelect.value = '';
        if (streamSelect) streamSelect.value = '';
        document.querySelectorAll('#gl-quick-pills .gl-pill').forEach(function (p, i) {
            p.classList.toggle('active', i === 0);
        });
        loadLogs();
    });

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

    [portSelect, streamSelect, levelSelect, limitSelect].forEach(function (el) {
        if (!el) return;
        el.addEventListener('change', function () {
            state.portId = portSelect ? portSelect.value : '';
            state.stream = streamSelect ? streamSelect.value : '';
            state.level = levelSelect ? levelSelect.value : '';
            state.limit = limitSelect ? (parseInt(limitSelect.value, 10) || 50) : 50;
            state.page = 1;
            loadLogs();
        });
    });

    document.querySelectorAll('.gl-range-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.gl-range-btn').forEach(function (b) {
                b.className = 'btn btn-default gl-range-btn';
            });
            btn.className = 'btn btn-primary gl-range-btn';
            var absTgl = document.getElementById('gl-abs-toggle');
            if (absTgl) absTgl.className = 'btn btn-default';
            var absBar = document.getElementById('gl-abs-bar');
            if (absBar) absBar.style.display = 'none';
            state.from = '';
            state.to = '';
            state.range = parseInt(btn.getAttribute('data-range'), 10);
            state.page = 1;
            loadLogs();
        });
    });

    var absToggle = document.getElementById('gl-abs-toggle');
    var absBarEl = document.getElementById('gl-abs-bar');
    var absFromEl = document.getElementById('gl-abs-from');
    var absToEl = document.getElementById('gl-abs-to');
    function toDatetimeLocalUtc(iso) {
        if (!iso) return '';
        var m = String(iso).match(/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2})/);
        return m ? m[1] : '';
    }
    if (absFromEl && state.from) absFromEl.value = toDatetimeLocalUtc(state.from);
    if (absToEl && state.to) absToEl.value = toDatetimeLocalUtc(state.to);
    setBaseQuery(state.q);
    if (absToggle && absBarEl) {
        absToggle.addEventListener('click', function () {
            absBarEl.style.display = absBarEl.style.display === 'none' ? 'flex' : 'none';
        });
    }
    var absApply = document.getElementById('gl-abs-apply');
    if (absApply && absFromEl && absToEl) {
        absApply.addEventListener('click', function () {
            if (!absFromEl.value || !absToEl.value) return;
            state.from = absFromEl.value + ':00Z';
            state.to = absToEl.value + ':00Z';
            state.page = 1;
            document.querySelectorAll('.gl-range-btn').forEach(function (b) { b.className = 'btn btn-default gl-range-btn'; });
            if (absToggle) absToggle.className = 'btn btn-primary';
            loadLogs();
        });
    }
    var absReset = document.getElementById('gl-abs-reset');
    if (absReset) {
        absReset.addEventListener('click', function () {
            state.from = '';
            state.to = '';
            if (absBarEl) absBarEl.style.display = 'none';
            if (absToggle) absToggle.className = 'btn btn-default';
            state.page = 1;
            loadLogs();
        });
    }

    var tzBtn = document.getElementById('gl-tz-btn');
    if (tzBtn) {
        tzBtn.addEventListener('click', function () {
            state.tzMode = state.tzMode === 'utc' ? 'local' : 'utc';
            tzBtn.textContent = state.tzMode === 'utc' ? 'UTC' : 'Local TZ';
            renderTable();
        });
    }

    var copyLinkBtn = document.getElementById('gl-copy-link-btn');
    if (copyLinkBtn) {
        copyLinkBtn.addEventListener('click', function () {
            syncShareUrl();
            copyTextWithFallback(window.location.href, function (ok) {
                copyLinkBtn.innerHTML = ok ? '<i class="fa fa-check"></i> Copied' : '<i class="fa fa-times"></i> Failed';
                setTimeout(function () { copyLinkBtn.innerHTML = '<i class="fa fa-link"></i> Share'; }, 1500);
            });
        });
    }

    var bmKey = 'librenms_graylog_bookmarks_v1';
    var bmBar = document.getElementById('gl-bookmarks-bar');
    var bmBtn = document.getElementById('gl-bookmark-btn');
    function loadBookmarks() {
        try { return JSON.parse(localStorage.getItem(bmKey) || '[]') || []; } catch (e) { return []; }
    }
    function renderBookmarks() {
        if (!bmBar) return;
        var list = loadBookmarks();
        if (!list.length) { bmBar.style.display = 'none'; bmBar.innerHTML = ''; return; }
        bmBar.style.display = 'flex';
        bmBar.innerHTML = '<span class="text-muted"><i class="fa fa-bookmark"></i> Saved:</span>';
        list.forEach(function (bm, idx) {
            var span = document.createElement('span');
            span.className = 'gl-sub-chip';
            var go = document.createElement('button');
            go.type = 'button';
            go.className = 'gl-sub-chip-btn';
            go.textContent = bm.name;
            go.addEventListener('click', function () {
                setBaseQuery(bm.q || '');
                state.level = bm.level || '';
                state.stream = bm.stream || '';
                if (levelSelect) levelSelect.value = state.level;
                if (streamSelect) streamSelect.value = state.stream;
                state.page = 1;
                loadLogs();
            });
            var del = document.createElement('button');
            del.type = 'button';
            del.className = 'gl-sub-chip-x';
            del.textContent = '×';
            del.addEventListener('click', function () {
                var cur = loadBookmarks();
                cur.splice(idx, 1);
                try { localStorage.setItem(bmKey, JSON.stringify(cur)); } catch (e) {}
                renderBookmarks();
            });
            span.appendChild(go);
            span.appendChild(del);
            bmBar.appendChild(span);
        });
    }
    if (bmBtn) {
        bmBtn.addEventListener('click', function () {
            var name = window.prompt('Bookmark name for this search:', state.q || 'Custom filter');
            if (!name || !name.trim()) return;
            var cur = loadBookmarks();
            cur.push({ name: name.trim().slice(0, 40), q: state.q, level: state.level, stream: state.stream });
            try { localStorage.setItem(bmKey, JSON.stringify(cur.slice(-12))); } catch (e) {}
            renderBookmarks();
            setMoreOpen(false);
        });
    }
    renderBookmarks();

    document.querySelectorAll('.gl-view-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.gl-view-btn').forEach(function (b) {
                b.className = 'btn btn-default gl-view-btn';
            });
            btn.className = 'btn btn-primary gl-view-btn';
            state.viewMode = btn.getAttribute('data-view') || 'raw';
            syncShareUrl();
            renderTable();
        });
    });

    document.querySelectorAll('#gl-quick-pills .gl-pill').forEach(function (pill) {
        pill.addEventListener('click', function () {
            document.querySelectorAll('#gl-quick-pills .gl-pill').forEach(function (p) { p.classList.remove('active'); });
            pill.classList.add('active');
            setBaseQuery(pill.getAttribute('data-qf-query') || '');
            state.level = pill.getAttribute('data-qf-level') || '';
            if (levelSelect) levelSelect.value = state.level;
            state.page = 1;
            loadLogs();
        });
    });

    document.getElementById('gl-refresh-btn').addEventListener('click', function () { loadLogs(false); });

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
        aiOut.innerHTML = '<div class="text-muted">Analyzing bounded, redacted evidence…</div>';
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
            if (aiModeBadge) aiModeBadge.textContent = d.mode === 'local_llm' ? 'Local LLM' : 'Deterministic';
            if (aiConfBadge) { aiConfBadge.textContent = d.confidence ? ('Confidence: ' + d.confidence) : ''; aiConfBadge.style.display = d.confidence ? '' : 'none'; }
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
            setMoreOpen(false);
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

    prevBtn.addEventListener('click', function () { if (state.page > 1) { state.page--; loadLogs(); } });
    nextBtn.addEventListener('click', function () { state.page++; loadLogs(); });

    if (autoRefreshEl) {
        autoRefreshEl.addEventListener('change', function (e) {
            if (state.timer) { clearInterval(state.timer); state.timer = null; }
            var sec = parseInt(e.target.value, 10);
            if (sec > 0) { state.timer = setInterval(function () { loadLogs(true); }, sec * 1000); }
            updateMoreBadge();
        });
    }

    loadLogs();
})();
</script>
