@extends('layouts.librenmsv1')

@section('title', 'Graylog 7 — Network Log Explorer')

@section('content')
<style>
    .gl-exp-card { border: 1px solid rgba(128,128,128,.25); border-radius: 4px; padding: 12px; margin-bottom: 12px; }
    .gl-exp-row { cursor: pointer; }
    .gl-exp-msg { font-family: Menlo, Monaco, Consolas, monospace; font-size: 12px; word-break: break-word; }
    .gl-ev-badge { display: inline-block; padding: 1px 6px; border-radius: 3px; font-size: 11px; font-family: monospace; background: rgba(91,192,222,.18); border: 1px solid rgba(91,192,222,.4); }
    .gl-if-badge { display: inline-block; padding: 1px 6px; border-radius: 3px; font-size: 11px; font-family: monospace; background: rgba(128,128,128,.15); }
    .gl-sev { display: inline-block; padding: 1px 6px; border-radius: 3px; font-size: 11px; font-weight: 600; color: #fff; }
    .gl-sev-err { background: #d9534f; }
    .gl-sev-warn { background: #f0ad4e; }
    .gl-sev-info { background: #5bc0de; }
    .gl-sev-unk { background: #777; }
</style>

<div class="container-fluid">
    <div class="row" style="margin-bottom: 12px;">
        <div class="col-md-7">
            <h3 style="margin-top: 6px;">
                <i class="fa fa-search" aria-hidden="true"></i> Network Log Explorer
                <span class="label label-success" style="font-size: 11px; vertical-align: middle;">Live</span>
            </h3>
        </div>
        <div class="col-md-5 text-right" style="padding-top: 6px;">
            <a href="{{ route('graylog_plugin.overview') }}" class="btn btn-default btn-sm">
                <i class="fa fa-dashboard" aria-hidden="true"></i> Fleet Overview
            </a>
            <a id="gl-exp-deeplink" href="{{ $publicUrl ?: '#' }}" target="_blank" rel="noopener noreferrer"
               class="btn btn-default btn-sm" style="margin-left: 4px; {{ $publicUrl === '' ? 'display:none;' : '' }}">
                Open in Graylog <i class="fa fa-external-link" aria-hidden="true"></i>
            </a>
        </div>
    </div>

    @if (! $configured)
        <div class="alert alert-warning">
            <strong>Graylog 7 plugin is not configured yet.</strong> Configure it under Overview &rarr; Plugins &rarr; Graylog &rarr; Settings.
        </div>
    @else
        <div class="gl-exp-card">
            <form id="gl-exp-form">
                <div class="row">
                    <div class="col-sm-6 col-md-3" style="margin-bottom: 8px;">
                        <label style="font-size: 11px;" for="gl-exp-loc">Location</label>
                        <select id="gl-exp-loc" class="form-control input-sm">
                            <option value="">All locations ({{ count($locations) }})</option>
                            @foreach ($locations as $loc)
                                <option value="{{ $loc['id'] }}">{{ $loc['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-6 col-md-3" style="margin-bottom: 8px;">
                        <label style="font-size: 11px;" for="gl-exp-os">Vendor / OS</label>
                        <select id="gl-exp-os" class="form-control input-sm">
                            <option value="">All OS ({{ count($oses) }})</option>
                            @foreach ($oses as $osName)
                                <option value="{{ $osName }}">{{ $osName }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-6 col-md-3" style="margin-bottom: 8px;">
                        <label style="font-size: 11px;" for="gl-exp-group">Device Group</label>
                        <select id="gl-exp-group" class="form-control input-sm">
                            <option value="">All groups ({{ count($deviceGroups) }})</option>
                            @foreach ($deviceGroups as $grp)
                                <option value="{{ $grp['id'] }}">{{ $grp['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-6 col-md-3" style="margin-bottom: 8px;">
                        <label style="font-size: 11px;" for="gl-exp-range">Time Range</label>
                        <select id="gl-exp-range" class="form-control input-sm">
                            <option value="900">Last 15 minutes</option>
                            <option value="3600" selected>Last hour</option>
                            <option value="21600">Last 6 hours</option>
                            <option value="86400">Last 24 hours</option>
                            <option value="604800">Last 7 days</option>
                        </select>
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-6 col-md-3" style="margin-bottom: 8px;">
                        <label style="font-size: 11px;" for="gl-exp-event">Normalized Network Event</label>
                        <select id="gl-exp-event" class="form-control input-sm">
                            <option value="">Any event</option>
                            @foreach ($eventCatalog as $evKey => $evMeta)
                                <option value="{{ $evKey }}">{{ $evMeta['label'] }} ({{ $evKey }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-6 col-md-2" style="margin-bottom: 8px;">
                        <label style="font-size: 11px;" for="gl-exp-level">Max Severity</label>
                        <select id="gl-exp-level" class="form-control input-sm">
                            <option value="">Any severity</option>
                            <option value="3">Error &amp; higher (&le;3)</option>
                            <option value="4">Warning &amp; higher (&le;4)</option>
                            <option value="5">Notice &amp; higher (&le;5)</option>
                            <option value="6">Info &amp; higher (&le;6)</option>
                        </select>
                    </div>
                    <div class="col-sm-12 col-md-7" style="margin-bottom: 8px;">
                        <label style="font-size: 11px;" for="gl-exp-q">Lucene Query</label>
                        <div class="input-group input-group-sm">
                            <input type="text" id="gl-exp-q" class="form-control"
                                   placeholder="e.g. BGP OR OSPF OR adjacency, vpn AND down, MACFLAP">
                            <span class="input-group-btn">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fa fa-search" aria-hidden="true"></i> Search
                                </button>
                                <button type="button" id="gl-exp-reset" class="btn btn-default">Reset</button>
                            </span>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <div id="gl-exp-error" class="alert alert-danger" style="display: none;"></div>
        <div id="gl-exp-meta" class="text-muted" style="font-size: 12px; margin-bottom: 8px;"></div>

        <div class="panel panel-default">
            <div class="table-responsive">
                <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                    <thead>
                        <tr>
                            <th style="width: 155px;">Timestamp (UTC)</th>
                            <th style="width: 170px;">Device / Source</th>
                            <th style="width: 90px;">Severity</th>
                            <th style="width: 155px;">Event / Port</th>
                            <th>Message</th>
                        </tr>
                    </thead>
                    <tbody id="gl-exp-tbody">
                        <tr><td colspan="5" class="text-center text-muted" style="padding: 18px;">Loading logs across authorized devices…</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="panel-footer" style="display: flex; justify-content: space-between; align-items: center;">
                <span id="gl-exp-page-info" class="text-muted" style="font-size: 12px;">Page 1</span>
                <div class="btn-group btn-group-xs">
                    <button type="button" id="gl-exp-prev" class="btn btn-default" disabled>&larr; Prev</button>
                    <button type="button" id="gl-exp-next" class="btn btn-default" disabled>Next &rarr;</button>
                </div>
            </div>
        </div>
    @endif
</div>

@if ($configured)
<script>
(function () {
    var searchUrl = @json(route('graylog_plugin.explorer.search'));
    var deviceBaseUrl = @json(url('device'));
    var state = { page: 1, limit: 50 };

    var tbody = document.getElementById('gl-exp-tbody');
    var errBox = document.getElementById('gl-exp-error');
    var metaEl = document.getElementById('gl-exp-meta');
    var pageInfo = document.getElementById('gl-exp-page-info');
    var prevBtn = document.getElementById('gl-exp-prev');
    var nextBtn = document.getElementById('gl-exp-next');
    var deepLink = document.getElementById('gl-exp-deeplink');

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function sevBadge(level, name) {
        var cls = 'gl-sev-unk';
        if (level !== null && level !== undefined) {
            if (level <= 3) cls = 'gl-sev-err';
            else if (level === 4) cls = 'gl-sev-warn';
            else cls = 'gl-sev-info';
        }
        return '<span class="gl-sev ' + cls + '">' + esc(name || 'Unknown') + '</span>';
    }

    function runSearch() {
        errBox.style.display = 'none';
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted" style="padding: 18px;">Searching Graylog 7…</td></tr>';

        var p = new URLSearchParams();
        p.set('range', document.getElementById('gl-exp-range').value);
        p.set('limit', String(state.limit));
        p.set('page', String(state.page));
        var loc = document.getElementById('gl-exp-loc').value;
        var os = document.getElementById('gl-exp-os').value;
        var grp = document.getElementById('gl-exp-group').value;
        var ev = document.getElementById('gl-exp-event').value;
        var lvl = document.getElementById('gl-exp-level').value;
        var q = document.getElementById('gl-exp-q').value.trim();

        if (loc) p.set('location_id', loc);
        if (os) p.set('os', os);
        if (grp) p.set('group_id', grp);
        if (ev) p.set('event_type', ev);
        if (lvl !== '') p.set('level', lvl);
        if (q) p.set('q', q);

        fetch(searchUrl + '?' + p.toString(), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.ok && data.error) {
                    errBox.style.display = 'block';
                    errBox.textContent = data.error;
                }
                var rows = data.rows || [];
                var matchedDevs = data.matched_devices_count || 0;
                var total = data.total || 0;
                var scopeMsg = 'Scope: ' + matchedDevs.toLocaleString() + ' authorized device(s) · ' + total.toLocaleString() + ' total matching messages';
                if (data.truncated_scope) {
                    scopeMsg += ' · WARNING: Scoped to first ' + (data.scoped_candidates || 150) + ' of ' + (data.total_candidates || 0) + ' source identifiers — narrow Location, OS, or Device Group for complete coverage.';
                }
                metaEl.textContent = scopeMsg;

                if (data.deep_link && deepLink) {
                    deepLink.href = data.deep_link;
                    deepLink.style.display = '';
                }

                if (!rows.length) {
                    tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted" style="padding: 18px;">No messages matched your filters.</td></tr>';
                } else {
                    tbody.innerHTML = '';
                    rows.forEach(function (row) {
                        var tr = document.createElement('tr');
                        var devHtml = row.device_id
                            ? '<a href="' + deviceBaseUrl + '/' + row.device_id + '/graylog7"><strong>' + esc(row.device_hostname || row.source) + '</strong></a>' +
                              (row.device_os ? ' <span class="label label-default" style="font-size:10px;">' + esc(row.device_os) + '</span>' : '')
                            : '<code>' + esc(row.source || row.gl2_remote_ip) + '</code>';
                        var tags = [];
                        if (row.normalized_event) tags.push('<span class="gl-ev-badge">' + esc(row.normalized_event) + '</span>');
                        if (row.interface) {
                            if (row.device_id) {
                                tags.push('<a class="gl-if-badge" href="' + deviceBaseUrl + '/' + row.device_id + '/graylog7?q=' + encodeURIComponent('"' + row.interface + '"') + '">' + esc(row.interface) + '</a>');
                            } else {
                                tags.push('<span class="gl-if-badge">' + esc(row.interface) + '</span>');
                            }
                        }

                        tr.innerHTML =
                            '<td style="white-space:nowrap;font-size:12px;">' + esc(row.timestamp) + '</td>' +
                            '<td>' + devHtml + '</td>' +
                            '<td>' + sevBadge(row.level, row.level_name) + '</td>' +
                            '<td>' + (tags.length ? tags.join(' ') : '<span class="text-muted">—</span>') + '</td>' +
                            '<td class="gl-exp-msg">' + esc(row.message) + '</td>';
                        tbody.appendChild(tr);
                    });
                }

                pageInfo.textContent = 'Page ' + state.page + ' — showing ' + rows.length + ' of ' + total.toLocaleString();
                prevBtn.disabled = state.page <= 1;
                nextBtn.disabled = rows.length < state.limit;
            })
            .catch(function (e) {
                errBox.style.display = 'block';
                errBox.textContent = 'Explorer request failed: ' + e.message;
                tbody.innerHTML = '';
            });
    }

    document.getElementById('gl-exp-form').addEventListener('submit', function (e) {
        e.preventDefault();
        state.page = 1;
        runSearch();
    });

    ['gl-exp-loc', 'gl-exp-os', 'gl-exp-group', 'gl-exp-range', 'gl-exp-event', 'gl-exp-level'].forEach(function (id) {
        document.getElementById(id).addEventListener('change', function () {
            state.page = 1;
            runSearch();
        });
    });

    document.getElementById('gl-exp-reset').addEventListener('click', function () {
        ['gl-exp-loc', 'gl-exp-os', 'gl-exp-group', 'gl-exp-event', 'gl-exp-level', 'gl-exp-q'].forEach(function (id) {
            document.getElementById(id).value = '';
        });
        document.getElementById('gl-exp-range').value = '3600';
        state.page = 1;
        runSearch();
    });

    prevBtn.addEventListener('click', function () { if (state.page > 1) { state.page--; runSearch(); } });
    nextBtn.addEventListener('click', function () { state.page++; runSearch(); });

    runSearch();
})();
</script>
@endif
@endsection
