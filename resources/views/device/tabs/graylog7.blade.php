@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
<style>
.gl-wrap { margin-top: 10px; }
.gl-toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 10px; }
.gl-pills { display: flex; flex-wrap: wrap; gap: 5px; margin-bottom: 10px; }
.gl-pill { cursor: pointer; font-size: 12px; padding: 3px 9px; border-radius: 12px; border: 1px solid rgba(128,128,128,0.35); background: transparent; color: inherit; }
.gl-pill:hover, .gl-pill.active { background: #337ab7; color: #fff; border-color: #337ab7; }
.gl-histo-box { padding: 10px 12px; border: 1px solid rgba(128,128,128,0.25); border-radius: 4px; margin-bottom: 12px; }
.gl-row { cursor: pointer; }
.gl-fields-row { background: rgba(128,128,128,0.06); }
.gl-fields-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 6px 14px; padding: 8px 4px; font-size: 12px; }
.gl-field-item { display: flex; align-items: baseline; gap: 6px; border-bottom: 1px dotted rgba(128,128,128,0.22); padding-bottom: 3px; word-break: break-all; }
.gl-field-key { font-weight: 600; white-space: nowrap; }
.gl-field-actions { margin-left: auto; white-space: nowrap; }
.gl-field-btn { border: none; background: transparent; cursor: pointer; padding: 0 3px; font-size: 11px; opacity: 0.75; }
.gl-field-btn:hover { opacity: 1; text-decoration: underline; }
.gl-msg-cell { font-family: monospace; font-size: 12px; word-break: break-word; }
.gl-sev-badge { display: inline-block; min-width: 68px; text-align: center; font-size: 11px; padding: 2px 6px; border-radius: 3px; color: #fff; }
.gl-sev-err { background: #d9534f; }
.gl-sev-warn { background: #f0ad4e; }
.gl-sev-info { background: #5bc0de; }
.gl-sev-debug { background: #777; }
</style>

<div class="gl-wrap" id="gl-device-app"
     data-search-url="{{ route('graylog_plugin.device.search', ['device' => $device->device_id]) }}"
     data-export-url="{{ route('graylog_plugin.device.export', ['device' => $device->device_id]) }}"
     data-rule-url="{{ route('graylog_plugin.device.stream_rule', ['device' => $device->device_id]) }}"
     data-default-range="{{ $defaultRange }}"
     data-default-limit="{{ $defaultLimit }}"
     data-csrf="{{ csrf_token() }}">

    @if (! $configured)
        <div class="alert alert-warning">
            <strong>Graylog 7 plugin is not configured yet.</strong>
            Configure the Graylog 7 URL and API token under
            <a href="{{ route('graylog_plugin.settings') }}" class="alert-link">Plugins → Graylog → Settings</a>.
        </div>
    @else
        {{-- Top Header & Controls --}}
        <div class="gl-toolbar">
            <div>
                <strong><i class="fa fa-file-text-o" aria-hidden="true"></i> Graylog 7 Logs</strong>
                @if ($isReadWrite)
                    <span class="label label-warning" style="margin-left: 4px;">Read-Write</span>
                @else
                    <span class="label label-info" style="margin-left: 4px;">Read-Only</span>
                @endif
            </div>

            <div class="btn-group btn-group-xs" id="gl-range-group" role="group" aria-label="Time range">
                @foreach ([900 => '15m', 3600 => '1h', 21600 => '6h', 86400 => '24h', 604800 => '7d'] as $sec => $label)
                    <button type="button" class="btn {{ $defaultRange === $sec ? 'btn-primary' : 'btn-default' }} gl-range-btn" data-range="{{ $sec }}">{{ $label }}</button>
                @endforeach
            </div>

            <div style="margin-left: auto; display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                <select id="gl-autorefresh" class="form-control input-sm" style="width: auto;" title="Auto-refresh">
                    <option value="0">Auto-refresh: Off</option>
                    <option value="15">Every 15s</option>
                    <option value="30">Every 30s</option>
                    <option value="60">Every 60s</option>
                </select>
                <button type="button" id="gl-refresh-btn" class="btn btn-default btn-sm">
                    <i class="fa fa-refresh" aria-hidden="true"></i> Refresh
                </button>
                <a id="gl-export-csv" href="#" class="btn btn-default btn-sm" title="Download CSV">
                    <i class="fa fa-download" aria-hidden="true"></i> CSV
                </a>
                <a id="gl-export-json" href="#" class="btn btn-default btn-sm" title="Download JSON">
                    JSON
                </a>
                <a id="gl-deep-link" href="{{ $publicUrl ?: '#' }}" target="_blank" rel="noopener noreferrer"
                   class="btn btn-default btn-sm" style="{{ $publicUrl === '' ? 'display:none;' : '' }}">
                    Open in Graylog <i class="fa fa-external-link" aria-hidden="true"></i>
                </a>
            </div>
        </div>

        {{-- Search & Filter Bar --}}
        <form id="gl-search-form" class="row" style="margin-bottom: 10px;">
            <div class="col-md-5" style="margin-bottom: 6px;">
                <div class="input-group input-group-sm">
                    <span class="input-group-addon"><i class="fa fa-search" aria-hidden="true"></i></span>
                    <input type="text" id="gl-query" class="form-control"
                           placeholder="Lucene query (e.g. action:deny AND dstport:443, NOT healthcheck)">
                    <span class="input-group-btn">
                        <button type="submit" class="btn btn-primary">Search</button>
                    </span>
                </div>
            </div>
            <div class="col-md-3" style="margin-bottom: 6px;">
                <select id="gl-stream" class="form-control input-sm">
                    <option value="">All Streams</option>
                    @foreach ($streams as $st)
                        @php
                            $stId = (string) ($st['id'] ?? '');
                            $stTitle = (string) ($st['title'] ?? $stId);
                        @endphp
                        <option value="{{ $stId }}">{{ $stTitle }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2" style="margin-bottom: 6px;">
                <select id="gl-level" class="form-control input-sm">
                    <option value="">Any Severity</option>
                    <option value="2">&le; 2 Critical</option>
                    <option value="3">&le; 3 Error</option>
                    <option value="4">&le; 4 Warning</option>
                    <option value="5">&le; 5 Notice</option>
                    <option value="6">&le; 6 Info</option>
                    <option value="7">&le; 7 Debug</option>
                </select>
            </div>
            <div class="col-md-2" style="margin-bottom: 6px;">
                <select id="gl-limit" class="form-control input-sm">
                    @foreach ([25, 50, 100, 250] as $lim)
                        <option value="{{ $lim }}" {{ $defaultLimit === $lim ? 'selected' : '' }}>{{ $lim }} rows</option>
                    @endforeach
                </select>
            </div>
        </form>

        {{-- OS-Aware Quick Filter Pills --}}
        <div class="gl-pills" id="gl-quick-pills">
            <button type="button" class="gl-pill active" data-qf-query="" data-qf-level="">All</button>
            @foreach ($quickFilters as $qf)
                <button type="button" class="gl-pill"
                        data-qf-query="{{ $qf['query'] }}"
                        data-qf-level="{{ $qf['level'] !== null ? (string) $qf['level'] : '' }}">
                    {{ $qf['label'] }}
                </button>
            @endforeach
            <span class="text-muted" style="font-size: 11px; margin-left: auto; align-self: center;">
                Matched {{ $sourceField }}: <code>{{ implode(', ', array_slice($candidates, 0, 5)) }}{{ count($candidates) > 5 ? '…' : '' }}</code>
            </span>
        </div>

        <div id="gl-error-box" class="alert alert-danger" style="display: none;"></div>

        {{-- Severity-Stacked Volume Histogram --}}
        <div class="gl-histo-box">
            <div style="display: flex; justify-content: space-between; font-size: 11px; margin-bottom: 6px;">
                <span><strong>Log Volume by Severity</strong> <span id="gl-summary-count" class="text-muted"></span></span>
                <span>
                    <span style="color:#d9534f;">&#9632; Error (&le;3)</span> &nbsp;
                    <span style="color:#f0ad4e;">&#9632; Warning (4)</span> &nbsp;
                    <span style="color:#5bc0de;">&#9632; Info/Debug (5-7)</span>
                </span>
            </div>
            <div id="gl-histogram" style="height: 84px; width: 100%;"></div>
        </div>

        {{-- Messages Table --}}
        <div class="panel panel-default">
            <div class="table-responsive">
                <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                    <thead>
                        <tr>
                            <th style="width: 155px;">Timestamp (UTC)</th>
                            <th style="width: 92px;">Severity</th>
                            <th style="width: 150px;">Source</th>
                            <th style="width: 110px;">Facility</th>
                            <th>Message <span class="text-muted" style="font-weight: normal; font-size: 11px;">(click row to inspect structured fields)</span></th>
                        </tr>
                    </thead>
                    <tbody id="gl-tbody">
                        <tr><td colspan="5" class="text-center text-muted" style="padding: 18px;">Loading Graylog 7 messages…</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="panel-footer" style="display: flex; justify-content: space-between; align-items: center;">
                <span id="gl-page-info" class="text-muted" style="font-size: 12px;">Page 1</span>
                <div class="btn-group btn-group-xs">
                    <button type="button" id="gl-prev-btn" class="btn btn-default" disabled>&larr; Prev</button>
                    <button type="button" id="gl-next-btn" class="btn btn-default" disabled>Next &rarr;</button>
                </div>
            </div>
        </div>

        {{-- Optional Read-Write Control: Add Device Stream Rule --}}
        @if ($isReadWrite && ! empty($streams))
            <div class="panel panel-warning" style="margin-top: 12px;">
                <div class="panel-heading">
                    <strong><i class="fa fa-wrench" aria-hidden="true"></i> Read-Write Action: Route Device to Graylog Stream</strong>
                </div>
                <div class="panel-body">
                    <form id="gl-rule-form" class="form-inline">
                        <div class="form-group" style="margin-right: 8px;">
                            <label for="gl-rule-stream" style="margin-right: 4px;">Stream:</label>
                            <select id="gl-rule-stream" class="form-control input-sm" required>
                                @foreach ($streams as $st)
                                    @if (empty($st['is_default']))
                                        <option value="{{ $st['id'] ?? '' }}">{{ $st['title'] ?? ($st['id'] ?? '') }}</option>
                                    @endif
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group" style="margin-right: 8px;">
                            <label for="gl-rule-value" style="margin-right: 4px;">Match <code>{{ $sourceField }}</code>:</label>
                            <input type="text" id="gl-rule-value" class="form-control input-sm"
                                   value="{{ $candidates[0] ?? $device->hostname }}" required>
                        </div>
                        <button type="submit" class="btn btn-warning btn-sm">Add Exact-Match Rule</button>
                        <span id="gl-rule-status" style="margin-left: 10px; font-size: 12px;"></span>
                    </form>
                </div>
            </div>
        @endif
    @endif
</div>

@if ($configured)
<script>
(function () {
    var root = document.getElementById('gl-device-app');
    if (!root) return;

    var searchUrl = root.getAttribute('data-search-url');
    var exportUrl = root.getAttribute('data-export-url');
    var ruleUrl = root.getAttribute('data-rule-url');
    var csrf = root.getAttribute('data-csrf');

    var state = {
        range: parseInt(root.getAttribute('data-default-range') || '3600', 10),
        limit: parseInt(root.getAttribute('data-default-limit') || '50', 10),
        page: 1,
        q: '',
        stream: '',
        level: '',
        timer: null
    };

    var tbody = document.getElementById('gl-tbody');
    var errBox = document.getElementById('gl-error-box');
    var histoEl = document.getElementById('gl-histogram');
    var summaryEl = document.getElementById('gl-summary-count');
    var pageInfoEl = document.getElementById('gl-page-info');
    var prevBtn = document.getElementById('gl-prev-btn');
    var nextBtn = document.getElementById('gl-next-btn');
    var deepLink = document.getElementById('gl-deep-link');
    var csvLink = document.getElementById('gl-export-csv');
    var jsonLink = document.getElementById('gl-export-json');
    var queryInput = document.getElementById('gl-query');
    var streamSelect = document.getElementById('gl-stream');
    var levelSelect = document.getElementById('gl-level');
    var limitSelect = document.getElementById('gl-limit');

    function esc(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function sevBadge(level, name) {
        var cls = 'gl-sev-debug';
        if (level !== null && level <= 3) cls = 'gl-sev-err';
        else if (level === 4) cls = 'gl-sev-warn';
        else if (level !== null && level <= 6) cls = 'gl-sev-info';
        var label = (level !== null ? '(' + level + ') ' : '') + (name || 'Unknown');
        return '<span class="gl-sev-badge ' + cls + '">' + esc(label) + '</span>';
    }

    function buildParams() {
        var p = new URLSearchParams();
        p.set('range', String(state.range));
        p.set('limit', String(state.limit));
        p.set('page', String(state.page));
        if (state.q) p.set('q', state.q);
        if (state.stream) p.set('stream', state.stream);
        if (state.level !== '') p.set('level', state.level);
        return p;
    }

    function updateExportLinks() {
        var pCsv = buildParams();
        pCsv.set('format', 'csv');
        csvLink.href = exportUrl + '?' + pCsv.toString();

        var pJson = buildParams();
        pJson.set('format', 'json');
        jsonLink.href = exportUrl + '?' + pJson.toString();
    }

    function renderHistogram(buckets) {
        if (!buckets || !buckets.length) {
            histoEl.innerHTML = '<div class="text-muted text-center" style="padding-top:28px;font-size:12px;">No messages in selected window</div>';
            return;
        }
        var maxVal = 1;
        buckets.forEach(function (b) { if (b.total > maxVal) maxVal = b.total; });
        var w = 1000, h = 80, padB = 18, plotH = h - padB;
        var barW = Math.max(4, Math.floor((w - 10) / buckets.length) - 2);
        var step = (w - 10) / buckets.length;
        var svg = ['<svg viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none" style="width:100%;height:80px;display:block;">'];

        buckets.forEach(function (b, idx) {
            var x = 5 + idx * step;
            var hInfo = (b.info / maxVal) * plotH;
            var hWarn = (b.warning / maxVal) * plotH;
            var hErr = (b.error / maxVal) * plotH;
            var y = plotH;

            if (hInfo > 0) {
                y -= hInfo;
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hInfo.toFixed(1) + '" fill="#5bc0de"><title>' + esc(b.bucket) + ': ' + b.total + ' total (' + b.error + ' err, ' + b.warning + ' warn, ' + b.info + ' info)</title></rect>');
            }
            if (hWarn > 0) {
                y -= hWarn;
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hWarn.toFixed(1) + '" fill="#f0ad4e"><title>' + esc(b.bucket) + ': ' + b.warning + ' warning</title></rect>');
            }
            if (hErr > 0) {
                y -= hErr;
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hErr.toFixed(1) + '" fill="#d9534f"><title>' + esc(b.bucket) + ': ' + b.error + ' error</title></rect>');
            }
            if (idx === 0 || idx === buckets.length - 1 || idx % Math.max(1, Math.floor(buckets.length / 6)) === 0) {
                svg.push('<text x="' + x.toFixed(1) + '" y="' + (h - 3) + '" font-size="11" fill="currentColor" opacity="0.65">' + esc(b.bucket) + '</text>');
            }
        });
        svg.push('</svg>');
        histoEl.innerHTML = svg.join('');
    }

    function appendFieldFilter(field, value, exclude) {
        var escapedVal = String(value).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
        var term = (exclude ? 'NOT ' : '') + field + ':"' + escapedVal + '"';
        state.q = state.q ? (state.q + ' AND ' + term) : term;
        queryInput.value = state.q;
        state.page = 1;
        loadLogs();
    }

    function renderRows(rows) {
        if (!rows || !rows.length) {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted" style="padding:18px;">No messages matched this query.</td></tr>';
            return;
        }
        tbody.innerHTML = '';
        rows.forEach(function (row) {
            var tr = document.createElement('tr');
            tr.className = 'gl-row';
            tr.innerHTML =
                '<td style="white-space:nowrap;font-size:12px;">' + esc(row.timestamp) + '</td>' +
                '<td>' + sevBadge(row.level, row.level_name) + '</td>' +
                '<td><code>' + esc(row.source || row.gl2_remote_ip) + '</code></td>' +
                '<td style="font-size:12px;">' + esc(row.facility) + '</td>' +
                '<td class="gl-msg-cell">' + esc(row.message) + '</td>';

            var detailTr = document.createElement('tr');
            detailTr.className = 'gl-fields-row';
            detailTr.style.display = 'none';
            var td = document.createElement('td');
            td.colSpan = 5;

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
                if (v === null || v === undefined || v === '') return;
                var valStr = (typeof v === 'object') ? JSON.stringify(v) : String(v);
                var item = document.createElement('div');
                item.className = 'gl-field-item';

                var keyEl = document.createElement('span');
                keyEl.className = 'gl-field-key';
                keyEl.textContent = k + ':';

                var valEl = document.createElement('span');
                valEl.textContent = valStr;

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
                item.appendChild(keyEl);
                item.appendChild(valEl);
                item.appendChild(acts);
                grid.appendChild(item);
            });

            td.appendChild(grid);
            detailTr.appendChild(td);

            tr.addEventListener('click', function () {
                detailTr.style.display = detailTr.style.display === 'none' ? '' : 'none';
            });

            tbody.appendChild(tr);
            tbody.appendChild(detailTr);
        });
    }

    function loadLogs() {
        updateExportLinks();
        errBox.style.display = 'none';
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted" style="padding:18px;">Querying Graylog 7…</td></tr>';

        fetch(searchUrl + '?' + buildParams().toString(), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.ok && data.error) {
                    errBox.style.display = 'block';
                    errBox.textContent = data.error;
                }
                renderHistogram(data.histogram || []);
                renderRows(data.rows || []);
                summaryEl.textContent = '(' + (data.rows ? data.rows.length : 0) + ' shown / ' + (data.total || 0) + ' total)';
                pageInfoEl.textContent = 'Page ' + state.page + ' — showing ' + (data.rows ? data.rows.length : 0) + ' of ' + (data.total || 0);
                prevBtn.disabled = state.page <= 1;
                nextBtn.disabled = !data.rows || data.rows.length < state.limit;
                if (data.deep_link && deepLink) {
                    deepLink.href = data.deep_link;
                    deepLink.style.display = '';
                }
            })
            .catch(function (err) {
                errBox.style.display = 'block';
                errBox.textContent = 'Request failed: ' + err.message;
                tbody.innerHTML = '';
            });
    }

    document.getElementById('gl-search-form').addEventListener('submit', function (e) {
        e.preventDefault();
        state.q = queryInput.value.trim();
        state.stream = streamSelect.value;
        state.level = levelSelect.value;
        state.limit = parseInt(limitSelect.value, 10) || 50;
        state.page = 1;
        loadLogs();
    });

    [streamSelect, levelSelect, limitSelect].forEach(function (el) {
        el.addEventListener('change', function () {
            state.stream = streamSelect.value;
            state.level = levelSelect.value;
            state.limit = parseInt(limitSelect.value, 10) || 50;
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
            state.range = parseInt(btn.getAttribute('data-range'), 10);
            state.page = 1;
            loadLogs();
        });
    });

    document.querySelectorAll('#gl-quick-pills .gl-pill').forEach(function (pill) {
        pill.addEventListener('click', function () {
            document.querySelectorAll('#gl-quick-pills .gl-pill').forEach(function (p) { p.classList.remove('active'); });
            pill.classList.add('active');
            state.q = pill.getAttribute('data-qf-query') || '';
            state.level = pill.getAttribute('data-qf-level') || '';
            queryInput.value = state.q;
            levelSelect.value = state.level;
            state.page = 1;
            loadLogs();
        });
    });

    document.getElementById('gl-refresh-btn').addEventListener('click', loadLogs);
    prevBtn.addEventListener('click', function () { if (state.page > 1) { state.page--; loadLogs(); } });
    nextBtn.addEventListener('click', function () { state.page++; loadLogs(); });

    document.getElementById('gl-autorefresh').addEventListener('change', function (e) {
        if (state.timer) { clearInterval(state.timer); state.timer = null; }
        var sec = parseInt(e.target.value, 10);
        if (sec > 0) { state.timer = setInterval(loadLogs, sec * 1000); }
    });

    var ruleForm = document.getElementById('gl-rule-form');
    if (ruleForm) {
        ruleForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var stEl = document.getElementById('gl-rule-status');
            stEl.textContent = 'Adding rule…';
            var body = new URLSearchParams();
            body.append('_token', csrf);
            body.append('stream_id', document.getElementById('gl-rule-stream').value);
            body.append('field', '{{ $sourceField }}');
            body.append('value', document.getElementById('gl-rule-value').value);

            fetch(ruleUrl, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                stEl.className = d.ok ? 'text-success' : 'text-danger';
                stEl.textContent = d.ok ? ('Rule added (ID: ' + (d.rule_id || 'ok') + ')') : (d.error || 'Failed');
            })
            .catch(function (err) {
                stEl.className = 'text-danger';
                stEl.textContent = err.message;
            });
        });
    }

    loadLogs();
})();
</script>
@endif
</x-device.page>
@endsection
