@extends('layouts.librenmsv1')

@section('title', 'Graylog — Log Explorer')

@section('content')
@include('graylog_plugin::hooks.styles')
@php
    $knownRanges = [900, 3600, 21600, 86400, 604800];
    $rangeInt = (int) ($initialRange ?? $defaultRange ?? 3600);
    $hasCustomPreset = ! in_array($rangeInt, $knownRanges, true);
    $selRangeVal = ! empty($initialFrom) ? 'custom' : (string) $rangeInt;
    $humanRange = static function (int $sec): string {
        if ($sec % 86400 === 0) {
            $d = intdiv($sec, 86400);

            return $d === 1 ? 'Last day' : "Last {$d} days";
        }
        if ($sec % 3600 === 0) {
            $h = intdiv($sec, 3600);

            return $h === 1 ? 'Last hour' : "Last {$h} hours";
        }
        $m = max(1, (int) round($sec / 60));

        return $m === 1 ? 'Last 1 minute' : "Last {$m} minutes";
    };
    $initLimit = (int) ($initialLimit ?? $defaultLimit ?? 50);
    $limOptions = [25, 50, 100, 250];
    if (! in_array($initLimit, $limOptions, true)) {
        $limOptions[] = $initLimit;
        sort($limOptions);
    }
@endphp
<div class="container-fluid gl-wrap" id="gl-explorer-app"
     data-search-url="{{ route('graylog_plugin.explorer.search') }}"
     data-export-url="{{ ! empty($canExport) ? route('graylog_plugin.explorer.export') : '' }}"
     data-device-base-url="{{ url('/device') }}"
     data-device-tab-enabled="{{ ! empty($deviceTabEnabled) ? '1' : '0' }}"
     data-identity-url="{{ ! empty($isAdmin) ? route('graylog_plugin.identity') : '' }}"
     data-default-range="{{ $rangeInt }}"
     data-default-limit="{{ $initLimit }}"
     data-settings-limit="{{ (int) ($settingsDefaultLimit ?? 50) }}"
     data-initial-q="{{ $initialQuery ?? '' }}"
     data-initial-loc="{{ (int) ($initialLocationId ?? 0) }}"
     data-initial-os="{{ $initialOs ?? '' }}"
     data-initial-group="{{ (int) ($initialGroupId ?? 0) }}"
     data-initial-event="{{ $initialEventType ?? '' }}"
     data-initial-level="{{ $initialLevel ?? '' }}"
     data-initial-device="{{ (int) ($initialDeviceId ?? 0) }}"
     data-initial-from="{{ $initialFrom ?? '' }}"
     data-initial-to="{{ $initialTo ?? '' }}"
     data-event-catalog-json='@json($eventCatalog ?? [])'>
    @include('graylog_plugin::partials.nav', ['active' => 'explorer'])

    @if (! $configured)
        <div class="gl-empty">
            <div class="gl-empty-icon"><i class="fa fa-plug" aria-hidden="true"></i></div>
            <div>
                <div class="gl-empty-title">Graylog isn't connected yet</div>
                <div class="gl-empty-body">An administrator can add the Graylog URL and API token on the plugin's Settings page.</div>
            </div>
        </div>
    @else
        {{-- 1. All filters in one row --}}
        <form id="gl-exp-form" class="gl-dt-search-row" style="margin-bottom:8px;">
            <input type="text" id="gl-exp-q" list="gl-exp-q-suggest" class="form-control input-sm" style="flex:1 1 200px;min-width:140px;"
                   aria-label="Search logs" value="{{ $initialQuery ?? '' }}"
                   placeholder="Search logs, for example: ospf">
            <datalist id="gl-exp-q-suggest"></datalist>

            <select id="gl-exp-loc" class="form-control input-sm" style="width:auto;max-width:155px;" aria-label="Location">
                <option value="">All locations</option>
                @foreach ($locations as $loc)
                    <option value="{{ $loc['id'] }}" {{ ((int) ($initialLocationId ?? 0)) === $loc['id'] ? 'selected' : '' }}>{{ $loc['name'] }}</option>
                @endforeach
            </select>

            <select id="gl-exp-os" class="form-control input-sm" style="width:auto;max-width:145px;" aria-label="System">
                <option value="">All systems</option>
                @foreach ($oses as $osName)
                    <option value="{{ $osName }}" {{ ($initialOs ?? '') === $osName ? 'selected' : '' }}>{{ $osName }}</option>
                @endforeach
            </select>

            <select id="gl-exp-group" class="form-control input-sm" style="width:auto;max-width:155px;" aria-label="Device group">
                <option value="">All groups</option>
                @foreach ($deviceGroups as $grp)
                    <option value="{{ $grp['id'] }}" {{ ((int) ($initialGroupId ?? 0)) === $grp['id'] ? 'selected' : '' }}>{{ $grp['name'] }}</option>
                @endforeach
            </select>

            <select id="gl-exp-event" class="form-control input-sm" style="width:auto;max-width:160px;" aria-label="Event">
                <option value="">Any event</option>
                @foreach ($eventCatalog as $evKey => $evMeta)
                    <option value="{{ $evKey }}" {{ ($initialEventType ?? '') === $evKey ? 'selected' : '' }}>{{ $evMeta['label'] }}</option>
                @endforeach
            </select>

            <select id="gl-exp-level" class="form-control input-sm" style="width:auto;max-width:150px;" aria-label="Severity">
                <option value="">Any severity</option>
                <option value="3" {{ ($initialLevel ?? '') === '3' ? 'selected' : '' }}>Error or worse</option>
                <option value="4" {{ ($initialLevel ?? '') === '4' ? 'selected' : '' }}>Warning or worse</option>
                <option value="5" {{ ($initialLevel ?? '') === '5' ? 'selected' : '' }}>Notice or worse</option>
                <option value="6" {{ ($initialLevel ?? '') === '6' ? 'selected' : '' }}>Info or worse</option>
            </select>

            <select id="gl-exp-range" class="form-control input-sm gl-dt-range-sel" aria-label="Time range">
                <option value="900" {{ $selRangeVal === '900' ? 'selected' : '' }}>Last 15 min</option>
                <option value="3600" {{ $selRangeVal === '3600' ? 'selected' : '' }}>Last hour</option>
                <option value="21600" {{ $selRangeVal === '21600' ? 'selected' : '' }}>Last 6 hours</option>
                <option value="86400" {{ $selRangeVal === '86400' ? 'selected' : '' }}>Last 24 hours</option>
                <option value="604800" {{ $selRangeVal === '604800' ? 'selected' : '' }}>Last 7 days</option>
                @if ($hasCustomPreset)
                    <option value="{{ $rangeInt }}" {{ $selRangeVal === (string) $rangeInt ? 'selected' : '' }}>{{ $humanRange($rangeInt) }}</option>
                @endif
                <option value="custom" {{ $selRangeVal === 'custom' ? 'selected' : '' }}>Choose dates</option>
            </select>

            <button type="submit" class="btn btn-primary btn-sm">Search</button>
        </form>

        {{-- Custom date range bar --}}
        <div id="gl-exp-abs-bar" class="well well-sm" style="display:{{ ! empty($initialFrom) ? 'flex' : 'none' }};flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px;padding:7px 10px;">
            <strong style="font-size:12px;" id="gl-exp-abs-tz-label">Choose dates:</strong>
            <input type="datetime-local" id="gl-exp-abs-from" class="form-control input-sm" style="width:auto;display:inline-block;" aria-label="Start date and time">
            <span class="text-muted">&rarr;</span>
            <input type="datetime-local" id="gl-exp-abs-to" class="form-control input-sm" style="width:auto;display:inline-block;" aria-label="End date and time">
            <button type="button" id="gl-exp-abs-apply" class="btn btn-primary btn-xs">Apply</button>
            <button type="button" id="gl-exp-abs-reset" class="btn btn-default btn-xs">Reset to Last hour</button>
        </div>

        {{-- 2. Active filter chips + Clear all + Share/Export/Open in Graylog --}}
        <div class="gl-dt-filters-row" id="gl-exp-filters-bar">
            <span class="text-muted">Filters:</span>
            <span id="gl-exp-chips" style="display:inline-flex;flex-wrap:wrap;gap:6px;align-items:center;"></span>
            <button type="button" id="gl-exp-clear" class="gl-dt-link-btn" style="display:none;">Clear all</button>
            <button type="button" id="gl-exp-bookmark-btn" class="gl-dt-link-btn">Save this search</button>
            <div class="gl-dt-tools-right">
                <div class="gl-dt-dd-wrap" id="gl-exp-saved-wrap">
                    <button type="button" id="gl-exp-saved-btn" class="btn btn-default btn-xs" aria-haspopup="true" aria-expanded="false">
                        <i class="fa fa-bookmark-o" aria-hidden="true"></i> Saved searches <span class="caret"></span>
                    </button>
                    <div id="gl-exp-saved-menu" class="gl-dt-dd-menu" style="display:none;" role="menu">
                        <div class="gl-dt-dd-head">Saved in this browser</div>
                        <div id="gl-exp-bookmarks-list"><div class="gl-facet-na">No saved searches yet.</div></div>
                    </div>
                </div>
                <div class="gl-dt-dd-wrap" id="gl-exp-cols-wrap">
                    <button type="button" id="gl-exp-cols-btn" class="btn btn-default btn-xs" aria-expanded="false">
                        <i class="fa fa-columns" aria-hidden="true"></i> Columns <span class="caret"></span>
                    </button>
                    <div id="gl-exp-cols-menu" class="gl-dt-dd-menu" style="display:none;" role="group" aria-label="Show columns">
                        <div class="gl-dt-dd-head">Show columns</div>
                        <label class="gl-dt-dd-item" style="font-weight:400;margin:0;opacity:.65;cursor:default;">
                            <span><input type="checkbox" checked disabled style="margin:0 6px 0 0;vertical-align:middle;">Time</span>
                        </label>
                        <label class="gl-dt-dd-item" style="font-weight:400;margin:0;">
                            <span><input type="checkbox" data-col-toggle="device" checked style="margin:0 6px 0 0;vertical-align:middle;">Device</span>
                        </label>
                        <label class="gl-dt-dd-item" style="font-weight:400;margin:0;">
                            <span><input type="checkbox" data-col-toggle="severity" checked style="margin:0 6px 0 0;vertical-align:middle;">Severity</span>
                        </label>
                        <label class="gl-dt-dd-item" style="font-weight:400;margin:0;">
                            <span><input type="checkbox" data-col-toggle="event" checked style="margin:0 6px 0 0;vertical-align:middle;">Event</span>
                        </label>
                        <label class="gl-dt-dd-item" style="font-weight:400;margin:0;opacity:.65;cursor:default;">
                            <span><input type="checkbox" checked disabled style="margin:0 6px 0 0;vertical-align:middle;">Message</span>
                        </label>
                        <div class="gl-dt-dd-sep"></div>
                        <button type="button" id="gl-exp-cols-reset" class="gl-dt-dd-item">Reset to default</button>
                    </div>
                </div>
                <button type="button" id="gl-exp-share" class="btn btn-default btn-xs">Share link</button>
                @if (! empty($canExport))
                    <div class="gl-dt-dd-wrap" id="gl-exp-export-wrap">
                        <button type="button" id="gl-exp-export-btn" class="btn btn-default btn-xs" aria-haspopup="true" aria-expanded="false">
                            Export <span class="caret"></span>
                        </button>
                        <div id="gl-exp-export-menu" class="gl-dt-dd-menu" style="display:none;" role="menu">
                            <a id="gl-exp-csv" href="#" class="gl-dt-dd-item" role="menuitem"><i class="fa fa-download" aria-hidden="true"></i> Export CSV</a>
                            <a id="gl-exp-json" href="#" class="gl-dt-dd-item" role="menuitem"><i class="fa fa-file-code-o" aria-hidden="true"></i> Export JSON</a>
                        </div>
                    </div>
                @endif
                <a id="gl-exp-deeplink" href="{{ ($publicUrl ?? '') !== '' ? $publicUrl : '#' }}" target="_blank" rel="noopener noreferrer"
                   class="gl-dt-link-btn" style="{{ ($publicUrl ?? '') === '' ? 'display:none;' : '' }}">
                    Open in Graylog <i class="fa fa-external-link" aria-hidden="true"></i>
                </a>
            </div>
        </div>

        {{-- 3. Result title + scope warning banner --}}
        <div id="gl-exp-scope-warn" class="alert alert-warning" style="display:none;" role="status"></div>
        <div style="margin-bottom:10px;">
            <h1 id="gl-exp-title" class="gl-status-title" style="font-size:20px;">Searching logs&hellip;</h1>
            <div id="gl-exp-sub" class="gl-status-sub"></div>
        </div>

        <div id="gl-exp-error" class="alert alert-danger" style="display:none;" role="alert"></div>

        <div class="gl-dt-grid">
            {{-- Mobile toggle (below 768 px) --}}
            <button type="button" id="gl-exp-narrow-toggle" class="btn btn-default btn-sm gl-narrow-toggle" aria-expanded="false" aria-controls="gl-exp-aside">
                <i class="fa fa-server" aria-hidden="true"></i> Which devices <span class="badge" id="gl-exp-narrow-badge">0</span>
            </button>

            {{-- 4. Left sidebar: Which devices (sorted by first reporter) --}}
            <aside class="gl-dt-aside" id="gl-exp-aside" aria-label="Which devices">
                <div>
                    <h2 class="gl-facet-head">Which devices <span class="gl-facet-scope">on this page</span></h2>
                    <div id="gl-exp-devices">
                        <div class="gl-facet-na">Loading&hellip;</div>
                    </div>
                    <div class="text-muted" style="font-size:11px;padding:6px 7px 0;">Sorted by who reported it first. Click a device to show only its messages.</div>
                </div>
            </aside>

            {{-- Main column: 90px Chart + Messages table --}}
            <div class="gl-dt-main">
                <section class="gl-chart-wrap" aria-label="Log volume chart">
                    <div class="gl-chart-top">
                        <span id="gl-exp-totals" class="text-muted">Loading counts&hellip;</span>
                        <span style="display:inline-flex;flex-wrap:wrap;align-items:center;gap:8px;">
                            <button type="button" id="gl-exp-zoom-out" class="btn btn-default btn-xs" style="display:none;">Zoom out</button>
                            <span class="text-muted">Click a bar to zoom in.</span>
                            <button type="button" id="gl-exp-tz-btn" class="gl-dt-tz-btn" title="Switch between browser local time and UTC">Local time</button>
                        </span>
                    </div>
                    <div id="gl-exp-histogram" style="min-height:90px;position:relative;"></div>
                </section>

                <section class="panel panel-default" style="margin-bottom:0;">
                    <div class="table-responsive gl-dt-msg-table-wrap">
                        <table class="table table-condensed table-hover gl-dt-msg-table" role="table" style="margin-bottom:0;">
                            <thead role="rowgroup">
                                <tr role="row">
                                    <th role="columnheader" data-col="time" style="width:135px;" id="gl-exp-ts-head">Time</th>
                                    <th role="columnheader" data-col="device" style="width:155px;">Device</th>
                                    <th role="columnheader" data-col="severity" style="width:88px;">Severity</th>
                                    <th role="columnheader" data-col="event" style="width:140px;">Event</th>
                                    <th role="columnheader" data-col="message">Message <span class="gl-hint">(click or press Enter for actions and fields)</span></th>
                                </tr>
                            </thead>
                            <tbody id="gl-exp-tbody" role="rowgroup">
                                <tr role="row"><td colspan="5" role="cell" class="text-center text-muted" style="padding:18px;">Loading logs&hellip;</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="panel-footer gl-dt-footer">
                        <span id="gl-exp-page-info" class="text-muted" style="font-size:12px;"></span>
                        <div style="display:inline-flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <select id="gl-exp-limit" class="form-control input-sm" style="height:26px;padding:2px 6px;font-size:11px;width:auto;" aria-label="Rows per page">
                                @foreach ($limOptions as $lim)
                                    <option value="{{ $lim }}" {{ $initLimit === $lim ? 'selected' : '' }}>{{ $lim }} rows</option>
                                @endforeach
                            </select>
                            <div class="btn-group btn-group-xs">
                                <button type="button" id="gl-exp-prev" class="btn btn-default" disabled>Newer</button>
                                <button type="button" id="gl-exp-next" class="btn btn-default" disabled>Older</button>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    @endif
</div>

@if ($configured)
@include('graylog_plugin::partials.log-helpers')
<script>
(function () {
    var H = window.__glLogHelpers;
    var root = document.getElementById('gl-explorer-app');
    if (!root || !H) return;

    var searchUrl = root.getAttribute('data-search-url');
    var exportUrl = root.getAttribute('data-export-url') || '';
    var deviceBaseUrl = String(root.getAttribute('data-device-base-url') || '/device').replace(/\/+$/, '');
    var deviceTabEnabled = root.getAttribute('data-device-tab-enabled') !== '0';
    var identityUrl = root.getAttribute('data-identity-url') || '';
    var eventCatalog = {};
    try { eventCatalog = JSON.parse(root.getAttribute('data-event-catalog-json') || '{}') || {}; } catch (e) {}

    var initParsed = H.parseFlatQuery(root.getAttribute('data-initial-q') || '');

    var tzKey = 'librenms_graylog_tz_v1';
    var savedTz = 'local';
    try {
        var rawTz = localStorage.getItem(tzKey);
        if (rawTz === 'utc' || rawTz === 'local') savedTz = rawTz;
    } catch (e) {}

    var colsKey = 'librenms_graylog_explorer_columns_v1';

    function normalizeExplorerColumns(raw) {
        var d = { device: true, severity: true, event: true };
        if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return d;
        return {
            device: raw.device !== false,
            severity: raw.severity !== false,
            event: raw.event !== false
        };
    }

    function parseExplorerColumns(json) {
        try {
            return normalizeExplorerColumns(JSON.parse(String(json || '{}')));
        } catch (e) {
            return { device: true, severity: true, event: true };
        }
    }

    function visibleExplorerColCount(cols) {
        var c = normalizeExplorerColumns(cols);
        return 2 + (c.device ? 1 : 0) + (c.severity ? 1 : 0) + (c.event ? 1 : 0);
    }

    var savedCols = { device: true, severity: true, event: true };
    try {
        savedCols = parseExplorerColumns(localStorage.getItem(colsKey) || '{}');
    } catch (e) {}

    var state = {
        q: root.getAttribute('data-initial-q') || '',
        baseQuery: initParsed.baseQuery,
        extraTerms: initParsed.extraTerms,
        locationId: root.getAttribute('data-initial-loc') !== '0' ? (root.getAttribute('data-initial-loc') || '') : '',
        os: root.getAttribute('data-initial-os') || '',
        groupId: root.getAttribute('data-initial-group') !== '0' ? (root.getAttribute('data-initial-group') || '') : '',
        eventType: root.getAttribute('data-initial-event') || '',
        level: root.getAttribute('data-initial-level') || '',
        deviceId: root.getAttribute('data-initial-device') !== '0' ? (root.getAttribute('data-initial-device') || '') : '',
        deviceLabel: '',
        range: parseInt(root.getAttribute('data-default-range') || '3600', 10),
        from: root.getAttribute('data-initial-from') || '',
        to: root.getAttribute('data-initial-to') || '',
        prevWindow: null,
        limit: parseInt(root.getAttribute('data-default-limit') || '50', 10),
        settingsLimit: parseInt(root.getAttribute('data-settings-limit') || '50', 10),
        page: 1,
        tzMode: savedTz,
        tzName: H.detectTimeZoneName(),
        cols: savedCols,
        openRowKeys: {},
        portsByDevice: {},
        lastRows: [],
        lastMeta: null,
        reqSeq: 0
    };

    var qEl = document.getElementById('gl-exp-q');
    var locEl = document.getElementById('gl-exp-loc');
    var osEl = document.getElementById('gl-exp-os');
    var grpEl = document.getElementById('gl-exp-group');
    var evEl = document.getElementById('gl-exp-event');
    var lvlEl = document.getElementById('gl-exp-level');
    var rangeEl = document.getElementById('gl-exp-range');
    var limEl = document.getElementById('gl-exp-limit');
    var absBar = document.getElementById('gl-exp-abs-bar');
    var absFrom = document.getElementById('gl-exp-abs-from');
    var absTo = document.getElementById('gl-exp-abs-to');
    var absTzLbl = document.getElementById('gl-exp-abs-tz-label');
    var chipsEl = document.getElementById('gl-exp-chips');
    var clearBtn = document.getElementById('gl-exp-clear');
    var titleEl = document.getElementById('gl-exp-title');
    var subEl = document.getElementById('gl-exp-sub');
    var scopeWarnEl = document.getElementById('gl-exp-scope-warn');
    var errBox = document.getElementById('gl-exp-error');
    var devListEl = document.getElementById('gl-exp-devices');
    var histoEl = document.getElementById('gl-exp-histogram');
    var totalsEl = document.getElementById('gl-exp-totals');
    var zoomOutBtn = document.getElementById('gl-exp-zoom-out');
    var tzBtn = document.getElementById('gl-exp-tz-btn');
    var tsHead = document.getElementById('gl-exp-ts-head');
    var tbody = document.getElementById('gl-exp-tbody');
    var pageInfo = document.getElementById('gl-exp-page-info');
    var prevBtn = document.getElementById('gl-exp-prev');
    var nextBtn = document.getElementById('gl-exp-next');
    var deepLink = document.getElementById('gl-exp-deeplink');
    var csvLink = document.getElementById('gl-exp-csv');
    var jsonLink = document.getElementById('gl-exp-json');
    var narrowToggle = document.getElementById('gl-exp-narrow-toggle');
    var narrowAside = document.getElementById('gl-exp-aside');
    var narrowBadge = document.getElementById('gl-exp-narrow-badge');

    var setExportOpen = H.wireDropdown('gl-exp-export-wrap', 'gl-exp-export-btn', 'gl-exp-export-menu');
    var setSavedOpen = H.wireDropdown('gl-exp-saved-wrap', 'gl-exp-saved-btn', 'gl-exp-saved-menu');
    H.wireDropdown('gl-exp-cols-wrap', 'gl-exp-cols-btn', 'gl-exp-cols-menu');
    var setSuggestRows = H.wireQuerySuggest('gl-exp-q', 'gl-exp-q-suggest');

    var colResetBtn = document.getElementById('gl-exp-cols-reset');

    function applyExplorerColumns(reRenderRows) {
        var c = normalizeExplorerColumns(state.cols);
        state.cols = c;
        ['device', 'severity', 'event'].forEach(function (key) {
            var th = root.querySelector('th[data-col="' + key + '"]');
            if (th) {
                th.style.display = c[key] ? '' : 'none';
                th.hidden = !c[key];
            }
            var cb = root.querySelector('input[data-col-toggle="' + key + '"]');
            if (cb) cb.checked = c[key];
        });
        if (reRenderRows) {
            if (state.lastRows && state.lastRows.length) {
                renderRows(state.lastRows);
            } else if (tbody) {
                var single = tbody.querySelector('td[colspan]');
                if (single) single.setAttribute('colspan', String(visibleExplorerColCount(c)));
            }
        }
    }

    function saveExplorerColumns() {
        try { localStorage.setItem(colsKey, JSON.stringify(normalizeExplorerColumns(state.cols))); } catch (e) {}
    }

    function selectedText(sel) {
        if (!sel || !sel.value) return '';
        var o = sel.options[sel.selectedIndex];
        return o ? o.text : sel.value;
    }

    function updateTzUi() {
        if (tzBtn) {
            tzBtn.textContent = state.tzMode === 'utc'
                ? 'UTC · Switch to local time'
                : 'Local time (' + state.tzName + ') · Switch to UTC';
        }
        if (absTzLbl) {
            absTzLbl.textContent = state.tzMode === 'utc'
                ? 'Choose dates (UTC):'
                : 'Choose dates (' + state.tzName + '):';
        }
        if (absFrom && state.from) absFrom.value = H.isoToDatetimeLocalInput(state.from, state.tzMode);
        if (absTo && state.to) absTo.value = H.isoToDatetimeLocalInput(state.to, state.tzMode);
        if (tsHead) tsHead.textContent = state.tzMode === 'utc' ? 'Time (UTC)' : 'Time (' + state.tzName + ')';
    }

    function syncUnsaved() {
        if (!qEl) return;
        var cur = String(qEl.value || '').trim();
        var composed = H.composeFlatQuery(state.baseQuery, state.extraTerms);
        if (cur !== composed) {
            var parsed = H.parseFlatQuery(cur);
            state.baseQuery = parsed.baseQuery;
            state.extraTerms = parsed.extraTerms;
            state.q = cur;
        }
    }

    function appendFlatTerm(term) {
        var clean = String(term == null ? '' : term).trim();
        if (!clean) return;
        syncUnsaved();
        if (state.extraTerms.indexOf(clean) === -1) {
            state.extraTerms.push(clean);
        }
        state.q = H.composeFlatQuery(state.baseQuery, state.extraTerms);
        if (qEl) qEl.value = state.q;
        state.page = 1;
        runSearch();
    }

    function removeQueryChip(term) {
        var res = H.removeQueryPart(qEl ? qEl.value : state.q, state.q, state.baseQuery, state.extraTerms, term);
        state.baseQuery = res.baseQuery;
        state.extraTerms = res.extraTerms;
        state.q = res.q;
        if (qEl) qEl.value = res.q;
        state.page = 1;
        runSearch();
    }

    function formatExplorerHeader(data) {
        var d = data || {};
        var rows = Array.isArray(d.rows) ? d.rows : [];
        var whichCount = Array.isArray(d.which_devices) ? d.which_devices.length : 0;
        var matched = Number(d.matched_devices_count || 0);
        var searched = Number(d.searched_devices_count != null ? d.searched_devices_count : matched);
        var hasExact = typeof d.total === 'number';
        var total = hasExact ? Number(d.total) : rows.length;
        var msgWord = total === 1 ? 'message' : 'messages';
        var devWord = matched === 1 ? 'device' : 'devices';
        var pageNum = Number(d.page || 1);

        var title = '';
        var notes = [];
        if (hasExact && (rows.length < total || pageNum > 1)) {
            title = total.toLocaleString() + ' ' + msgWord;
            notes.push('The ' + rows.length.toLocaleString() + ' ' + (rows.length === 1 ? 'message' : 'messages') + ' on this page are from ' + whichCount.toLocaleString() + ' ' + (whichCount === 1 ? 'device' : 'devices') + '. ' + searched.toLocaleString() + ' ' + (searched === 1 ? 'device' : 'devices') + ' searched.');
        } else if (hasExact) {
            title = total.toLocaleString() + ' ' + msgWord + ' on ' + whichCount.toLocaleString() + ' of ' + matched.toLocaleString() + ' ' + devWord;
        } else {
            title = rows.length.toLocaleString() + ' shown on ' + whichCount.toLocaleString() + ' of ' + matched.toLocaleString() + ' ' + devWord;
        }
        if (d.includes_unmanaged) {
            notes.push('Includes sources not in LibreNMS.');
        }
        if (Number(d.other_server_count || 0) > 0) {
            var oc = Number(d.other_server_count);
            notes.push(oc.toLocaleString() + ' ' + (oc === 1 ? 'device is' : 'devices are') + ' on another Graylog server and not searched.');
        }
        return { title: title, subtitle: notes.join(' ') };
    }

    function computeExplorerPaging(ctx) {
        var c = ctx || {};
        var page = Number(c.page || 1);
        var limit = Number(c.limit || 50);
        var rowCount = Number(c.rowCount || 0);
        var hasExact = typeof c.total === 'number';
        var offset = (page - 1) * limit;
        var fromRow = rowCount > 0 ? offset + 1 : 0;
        var toRow = offset + rowCount;
        var atHardLimit = (offset + limit) >= 10000;
        var label = '0 messages';
        if (rowCount > 0) {
            label = hasExact
                ? (fromRow + ' to ' + toRow + ' of ' + Number(c.total).toLocaleString())
                : (fromRow + ' to ' + toRow);
            if (atHardLimit) label += ' · Narrow the search to see older logs';
        }
        return {
            label: label,
            disablePrev: page <= 1,
            disableNext: atHardLimit || (hasExact ? toRow >= Number(c.total) : rowCount < limit)
        };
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
        if (state.locationId) p.set('location_id', state.locationId);
        if (state.os) p.set('os', state.os);
        if (state.groupId) p.set('group_id', state.groupId);
        if (state.eventType) p.set('event_type', state.eventType);
        if (state.level !== '') p.set('level', state.level);
        if (state.deviceId) p.set('device_id', state.deviceId);
        return p;
    }

    function syncUrl() {
        if (!window.history || !window.history.replaceState) return;
        var p = buildParams();
        if (state.page === 1) p.delete('page');
        if (state.limit === state.settingsLimit) p.delete('limit');
        var qs = p.toString();
        window.history.replaceState(null, '', window.location.pathname + (qs ? '?' + qs : ''));
    }

    function updateExports() {
        if (!exportUrl) return;
        if (csvLink) {
            var p1 = buildParams();
            p1.set('format', 'csv');
            csvLink.href = exportUrl + '?' + p1.toString();
        }
        if (jsonLink) {
            var p2 = buildParams();
            p2.set('format', 'json');
            jsonLink.href = exportUrl + '?' + p2.toString();
        }
    }

    function renderChips() {
        if (!chipsEl) return;
        chipsEl.innerHTML = '';
        var cnt = 0;
        function add(label, isExc, aria, onRm) {
            cnt++;
            var sp = document.createElement('span');
            sp.className = 'gl-dt-chip' + (isExc ? ' is-exc' : '');
            sp.appendChild(document.createTextNode(label + ' '));
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'gl-dt-chip-x';
            b.setAttribute('aria-label', aria);
            b.textContent = '×';
            b.addEventListener('click', onRm);
            sp.appendChild(b);
            chipsEl.appendChild(sp);
        }
        if (state.baseQuery) {
            var baseChip = H.formatTermChipLabel(state.baseQuery, eventCatalog);
            var bLabel = baseChip.isEvent ? baseChip.label : ('Search: ' + (state.baseQuery.length > 36 ? state.baseQuery.slice(0, 36) + '…' : state.baseQuery));
            add(bLabel, baseChip.isExc, 'Remove search text', function () {
                removeQueryChip(null);
            });
        }
        (state.extraTerms || []).forEach(function (term) {
            var info = H.formatTermChipLabel(term, eventCatalog);
            add(info.label, info.isExc, (info.isExc ? 'Stop hiding ' : 'Remove ') + info.label, function () {
                removeQueryChip(term);
            });
        });
        if (state.locationId) add(selectedText(locEl) || ('Location #' + state.locationId), false, 'Remove location filter', function () { syncUnsaved(); state.locationId = ''; if (locEl) locEl.value = ''; state.page = 1; runSearch(); });
        if (state.os) add(state.os, false, 'Remove system filter', function () { syncUnsaved(); state.os = ''; if (osEl) osEl.value = ''; state.page = 1; runSearch(); });
        if (state.groupId) add(selectedText(grpEl) || ('Group #' + state.groupId), false, 'Remove group filter', function () { syncUnsaved(); state.groupId = ''; if (grpEl) grpEl.value = ''; state.page = 1; runSearch(); });
        if (state.eventType) add((eventCatalog[state.eventType] && eventCatalog[state.eventType].label) || state.eventType, false, 'Remove event filter', function () { syncUnsaved(); state.eventType = ''; if (evEl) evEl.value = ''; state.page = 1; runSearch(); });
        if (state.level !== '') add(selectedText(lvlEl) || ('Level <= ' + state.level), false, 'Remove severity filter', function () { syncUnsaved(); state.level = ''; if (lvlEl) lvlEl.value = ''; state.page = 1; runSearch(); });
        if (state.deviceId) add('Device: ' + (state.deviceLabel || ('#' + state.deviceId)), false, 'Remove device filter', function () { syncUnsaved(); state.deviceId = ''; state.deviceLabel = ''; state.page = 1; runSearch(); });
        if (state.from && state.to) add(H.formatTsInMode(state.from, state.tzMode) + ' → ' + H.formatTsInMode(state.to, state.tzMode), false, 'Remove custom date range', function () { syncUnsaved(); resetLastHour(); });
        if (clearBtn) clearBtn.style.display = cnt > 0 ? '' : 'none';
        if (zoomOutBtn) zoomOutBtn.style.display = Boolean(state.prevWindow) ? '' : 'none';
    }

    function ensureRangeOpt(sec) {
        if (!rangeEl) return;
        var val = String(sec);
        for (var i = 0; i < rangeEl.options.length; i++) {
            if (rangeEl.options[i].value === val) { rangeEl.value = val; return; }
        }
        var opt = document.createElement('option');
        opt.value = val;
        opt.text = H.humanRangeLabel(sec);
        var cust = rangeEl.querySelector('option[value="custom"]');
        if (cust) rangeEl.insertBefore(opt, cust);
        else rangeEl.appendChild(opt);
        rangeEl.value = val;
    }

    function resetLastHour() {
        state.from = '';
        state.to = '';
        state.range = 3600;
        state.prevWindow = null;
        state.page = 1;
        if (absBar) absBar.style.display = 'none';
        ensureRangeOpt(3600);
        runSearch();
    }

    function restoreZoom() {
        var prev = state.prevWindow;
        state.prevWindow = null;
        state.page = 1;
        if (prev && prev.from && prev.to) {
            state.from = prev.from;
            state.to = prev.to;
            if (rangeEl) rangeEl.value = 'custom';
            if (absBar) absBar.style.display = 'flex';
            updateTzUi();
        } else {
            state.from = '';
            state.to = '';
            state.range = (prev && prev.range) ? prev.range : 3600;
            if (absBar) absBar.style.display = 'none';
            ensureRangeOpt(state.range);
        }
        runSearch();
    }

    function renderWhichDevices(list) {
        if (!devListEl) return;
        devListEl.innerHTML = '';
        var items = Array.isArray(list) ? list : [];
        if (narrowBadge) narrowBadge.textContent = String(items.length);
        if (!items.length) {
            var empty = document.createElement('div');
            empty.className = 'gl-facet-na';
            empty.textContent = 'No matched devices on this page.';
            devListEl.appendChild(empty);
            return;
        }
        items.forEach(function (d) {
            var isSel = state.deviceId === String(d.device_id);
            var row = document.createElement('div');
            row.className = 'gl-facet-row';
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'gl-facet-btn' + (isSel ? ' is-active' : '');
            var left = document.createElement('span');
            left.style.minWidth = '0';
            left.style.display = 'flex';
            left.style.flexDirection = 'column';
            var name = document.createElement('span');
            name.className = 'gl-facet-label';
            name.style.fontWeight = '600';
            name.textContent = d.hostname;
            var meta = document.createElement('span');
            meta.className = 'text-muted';
            meta.style.fontSize = '10px';
            meta.textContent = d.first_ts ? ('First at ' + H.formatAxisTimeInMode(d.first_ts, state.tzMode)) : '';
            left.appendChild(name);
            left.appendChild(meta);
            if (d.name_ambiguous) {
                var amb = document.createElement('span');
                amb.className = 'label label-warning';
                amb.style.fontSize = '9px';
                amb.style.alignSelf = 'flex-start';
                amb.style.marginTop = '2px';
                amb.title = 'Logs sent with a shared name are not included';
                amb.textContent = 'Name not clear';
                left.appendChild(amb);
            }
            var cnt = document.createElement('span');
            cnt.className = 'gl-facet-count';
            cnt.textContent = Number(d.count || 0).toLocaleString();
            btn.appendChild(left);
            btn.appendChild(cnt);
            btn.addEventListener('click', function () {
                syncUnsaved();
                if (isSel) {
                    state.deviceId = '';
                    state.deviceLabel = '';
                } else {
                    state.deviceId = String(d.device_id);
                    state.deviceLabel = d.hostname;
                }
                state.page = 1;
                runSearch();
            });
            row.appendChild(btn);
            if (isSel) {
                var x = document.createElement('button');
                x.type = 'button';
                x.className = 'gl-facet-x';
                x.setAttribute('aria-label', 'Remove device filter ' + d.hostname);
                x.textContent = '×';
                x.addEventListener('click', function () {
                    syncUnsaved();
                    state.deviceId = '';
                    state.deviceLabel = '';
                    state.page = 1;
                    runSearch();
                });
                row.appendChild(x);
            }
            devListEl.appendChild(row);
        });
    }

    function renderRows(rows) {
        if (!tbody) return;
        var cols = normalizeExplorerColumns(state.cols);
        var colSpanCount = visibleExplorerColCount(cols);
        if (!rows || !rows.length) {
            tbody.innerHTML = '<tr role="row"><td colspan="' + colSpanCount + '" role="cell" style="padding:14px;"><div class="gl-empty">' +
                '<div class="gl-empty-icon"><i class="fa fa-inbox" aria-hidden="true"></i></div>' +
                '<div><div class="gl-empty-title">No logs found</div>' +
                '<div class="gl-empty-body">Try a longer time range, or clear some filters.</div></div></div></td></tr>';
            return;
        }
        tbody.innerHTML = '';
        rows.forEach(function (row) {
            var rKey = H.rowStableKey(row);
            var tr = document.createElement('tr');
            tr.className = 'gl-row';
            tr.setAttribute('role', 'row');
            tr.setAttribute('data-sev', H.sevKey(row.level));

            var devPorts = row.device_id ? (state.portsByDevice[String(row.device_id)] || []) : [];
            var devUrlBase = row.device_url || (row.device_id ? (deviceBaseUrl + '/' + row.device_id) : '');
            var devLinkHref = deviceTabEnabled ? (devUrlBase + '/graylog7') : devUrlBase;
            var devHtml = row.device_id
                ? '<a href="' + H.esc(devLinkHref) + '" onclick="event.stopPropagation();"><strong>' + H.esc(row.device_hostname || row.source) + '</strong></a>'
                : '<code>' + H.esc(row.source || row.gl2_remote_ip) + '</code>';

            var evParts = [];
            if (row.normalized_event) {
                var eLbl = (eventCatalog[row.normalized_event] && eventCatalog[row.normalized_event].label) || row.normalized_event;
                evParts.push('<span class="gl-ev-tag" title="' + H.esc(row.normalized_event) + '">' + H.esc(eLbl) + '</span>');
            }
            var pid = H.findMatchingPortId(row, devPorts);
            if (pid !== null) {
                for (var pi = 0; pi < devPorts.length; pi++) {
                    if (Number(devPorts[pi].port_id) === Number(pid)) {
                        evParts.push('<div class="text-muted" style="font-size:11px;">' + H.esc(devPorts[pi].name) + '</div>');
                        break;
                    }
                }
            } else if (row.interface) {
                evParts.push('<div class="text-muted" style="font-size:11px;">' + H.esc(row.interface) + '</div>');
            }

            var cellsHtml = [
                '<td role="cell" data-col="time" style="white-space:nowrap;font-size:11px;" title="' + H.esc(row.timestamp || '') + '">' + H.esc(H.formatTsInMode(row.timestamp, state.tzMode)) + '</td>'
            ];
            if (cols.device) {
                cellsHtml.push('<td role="cell" data-col="device">' + devHtml + '</td>');
            }
            if (cols.severity) {
                cellsHtml.push('<td role="cell" data-col="severity">' + H.sevBadge(row.level, row.level_name) + '</td>');
            }
            if (cols.event) {
                cellsHtml.push('<td role="cell" data-col="event">' + (evParts.length ? evParts.join('') : '<span class="text-muted">—</span>') + '</td>');
            }
            cellsHtml.push('<td role="cell" data-col="message" class="gl-dt-msg-wrap">' + H.highlightMsg(row.message, state.q) + '</td>');
            tr.innerHTML = cellsHtml.join('');

            var detailTr = document.createElement('tr');
            detailTr.className = 'gl-fields-row';
            detailTr.setAttribute('role', 'row');
            var td = document.createElement('td');
            td.colSpan = colSpanCount;
            td.setAttribute('role', 'cell');

            td.appendChild(H.buildRowActions(row, {
                tzMode: state.tzMode,
                ports: devPorts,
                deviceUrlBase: devUrlBase,
                onShowAround: function (r) {
                    syncUnsaved();
                    var d = new Date(r.timestamp || '');
                    if (isNaN(d.getTime())) return;
                    if (!state.prevWindow) state.prevWindow = { range: state.range, from: state.from, to: state.to };
                    state.from = new Date(d.getTime() - 150000).toISOString();
                    state.to = new Date(d.getTime() + 150000).toISOString();
                    state.page = 1;
                    if (rangeEl) rangeEl.value = 'custom';
                    if (absBar) absBar.style.display = 'flex';
                    updateTzUi();
                    runSearch();
                },
                onHidePattern: function (pat) {
                    var escPat = String(pat).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
                    appendFlatTerm('NOT "' + escPat + '"');
                }
            }));
            td.appendChild(H.buildFieldsGrid(row, function (field, val, exclude) {
                var ev = String(val).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
                appendFlatTerm((exclude ? 'NOT ' : '') + field + ':"' + ev + '"');
            }));
            detailTr.appendChild(td);
            H.bindExpandableRow(tr, detailTr, rKey, state.openRowKeys);
            tbody.appendChild(tr);
            tbody.appendChild(detailTr);
        });
    }

    function updateHeader(data) {
        if (scopeWarnEl) {
            if (data && data.truncated_scope && data.scope_warning) {
                scopeWarnEl.textContent = data.scope_warning;
                scopeWarnEl.style.display = 'block';
            } else {
                scopeWarnEl.style.display = 'none';
            }
        }
        var h = formatExplorerHeader(data);
        if (titleEl) titleEl.textContent = h.title;
        if (subEl) subEl.textContent = h.subtitle;
    }

    function updatePaging() {
        var pg = computeExplorerPaging({
            page: state.page,
            limit: state.limit,
            rowCount: state.lastRows.length,
            total: state.lastMeta ? state.lastMeta.total : null
        });
        if (pageInfo) pageInfo.textContent = pg.label;
        if (prevBtn) prevBtn.disabled = pg.disablePrev;
        if (nextBtn) nextBtn.disabled = pg.disableNext;
    }

    var activeCtrl = null;
    var activeFacCtrl = null;

    function loadFacets(seq, params) {
        if (activeFacCtrl && typeof activeFacCtrl.abort === 'function') activeFacCtrl.abort();
        activeFacCtrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        var fp = new URLSearchParams(params.toString());
        fp.set('facets_only', '1');
        var opts = { headers: { 'Accept': 'application/json' } };
        if (activeFacCtrl) opts.signal = activeFacCtrl.signal;
        fetch(searchUrl + '?' + fp.toString(), opts)
            .then(H.parseJsonOrAuthError)
            .then(function (fd) {
                if (seq !== state.reqSeq) return;
                if (!fd || !fd.ok || !fd.severity_totals) {
                    if (totalsEl) totalsEl.textContent = 'Numbers not available';
                    H.renderHistogramBars(histoEl, [], { unavailable: true, tzMode: state.tzMode });
                    return;
                }
                var st = fd.severity_totals;
                if (totalsEl) {
                    totalsEl.innerHTML =
                        '<span class="gl-key-err">&#9632; ' + Number(st.error || 0).toLocaleString() + ' err</span> &nbsp;' +
                        '<span class="gl-key-warn">&#9632; ' + Number(st.warning || 0).toLocaleString() + ' warn</span> &nbsp;' +
                        '<span class="gl-key-info">&#9632; ' + Number(st.info || 0).toLocaleString() + ' info</span>';
                }
                if (typeof fd.total === 'number' && state.lastMeta) {
                    state.lastMeta.total = fd.total;
                    updateHeader(state.lastMeta);
                    updatePaging();
                }
                H.renderHistogramBars(histoEl, fd.histogram || [], {
                    tzMode: state.tzMode,
                    onZoom: function (sIso, eIso) {
                        syncUnsaved();
                        if (!state.prevWindow) state.prevWindow = { range: state.range, from: state.from, to: state.to };
                        state.from = sIso;
                        state.to = eIso;
                        state.page = 1;
                        if (rangeEl) rangeEl.value = 'custom';
                        if (absBar) absBar.style.display = 'flex';
                        updateTzUi();
                        runSearch();
                    }
                });
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') return;
                if (seq !== state.reqSeq) return;
                if (totalsEl) totalsEl.textContent = 'Numbers not available';
                H.renderHistogramBars(histoEl, [], { unavailable: true, tzMode: state.tzMode });
            });
    }

    function runSearch() {
        if (activeCtrl && typeof activeCtrl.abort === 'function') activeCtrl.abort();
        if (activeFacCtrl && typeof activeFacCtrl.abort === 'function') activeFacCtrl.abort();
        activeCtrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        var mySeq = ++state.reqSeq;
        state.openRowKeys = {};
        state.lastRows = [];
        state.lastMeta = null;

        renderChips();
        syncUrl();
        updateExports();
        if (errBox) errBox.style.display = 'none';
        if (tbody) tbody.innerHTML = '<tr role="row"><td colspan="' + visibleExplorerColCount(state.cols) + '" role="cell" class="text-center text-muted" style="padding:18px;">Searching logs&hellip;</td></tr>';

        var params = buildParams();
        var mp = new URLSearchParams(params.toString());
        mp.set('defer_facets', '1');
        var opts = { headers: { 'Accept': 'application/json' } };
        if (activeCtrl) opts.signal = activeCtrl.signal;

        fetch(searchUrl + '?' + mp.toString(), opts)
            .then(H.parseJsonOrAuthError)
            .then(function (data) {
                if (mySeq !== state.reqSeq) return;
                if (!data.ok && data.error) {
                    if (errBox) { errBox.style.display = 'block'; errBox.textContent = data.error; }
                    if (titleEl) titleEl.textContent = 'Logs could not be loaded';
                    if (subEl) subEl.textContent = '';
                    if (pageInfo) pageInfo.textContent = '';
                    if (totalsEl) totalsEl.textContent = 'Numbers not available';
                    if (tbody) tbody.innerHTML = '';
                    renderWhichDevices([]);
                    H.renderHistogramBars(histoEl, [], { unavailable: true, tzMode: state.tzMode });
                    return;
                }
                state.lastMeta = data;
                state.lastRows = data.rows || [];
                setSuggestRows(state.lastRows);
                state.portsByDevice = data.ports_by_device || {};
                if (state.deviceId && !state.deviceLabel && Array.isArray(data.which_devices)) {
                    for (var i = 0; i < data.which_devices.length; i++) {
                        if (String(data.which_devices[i].device_id) === state.deviceId) {
                            state.deviceLabel = data.which_devices[i].hostname;
                            renderChips();
                            break;
                        }
                    }
                }
                updateHeader(data);
                renderWhichDevices(data.which_devices || []);
                renderRows(state.lastRows);
                updatePaging();
                if (data.deep_link && deepLink) { deepLink.href = data.deep_link; deepLink.style.display = ''; }

                if (data.facets_deferred && state.lastRows.length >= 0 && Number(data.matched_devices_count || 0) > 0) {
                    loadFacets(mySeq, params);
                } else {
                    if (totalsEl) totalsEl.textContent = '0 messages';
                    H.renderHistogramBars(histoEl, [], { tzMode: state.tzMode });
                }
            })
            .catch(function (e) {
                if (e && e.name === 'AbortError') return;
                if (mySeq !== state.reqSeq) return;
                if (errBox) { errBox.style.display = 'block'; errBox.textContent = 'Explorer request failed: ' + e.message; }
                if (titleEl) titleEl.textContent = 'Logs could not be loaded';
                if (subEl) subEl.textContent = '';
                if (pageInfo) pageInfo.textContent = '';
                if (totalsEl) totalsEl.textContent = 'Numbers not available';
                if (tbody) tbody.innerHTML = '';
                renderWhichDevices([]);
                H.renderHistogramBars(histoEl, [], { unavailable: true, tzMode: state.tzMode });
            });
    }

    document.getElementById('gl-exp-form').addEventListener('submit', function (e) {
        e.preventDefault();
        syncUnsaved();
        state.page = 1;
        runSearch();
    });

    [[locEl, 'locationId'], [osEl, 'os'], [grpEl, 'groupId'], [evEl, 'eventType'], [lvlEl, 'level'], [limEl, 'limit']].forEach(function (pair) {
        if (!pair[0]) return;
        pair[0].addEventListener('change', function () {
            syncUnsaved();
            state[pair[1]] = pair[1] === 'limit' ? (parseInt(pair[0].value, 10) || 50) : pair[0].value;
            state.page = 1;
            runSearch();
        });
    });

    if (rangeEl) {
        rangeEl.addEventListener('change', function () {
            syncUnsaved();
            if (rangeEl.value === 'custom') {
                if (absBar) absBar.style.display = 'flex';
                if (!state.from || !state.to) {
                    var now = new Date();
                    var prev = new Date(now.getTime() - state.range * 1000);
                    if (absFrom) absFrom.value = H.isoToDatetimeLocalInput(prev.toISOString(), state.tzMode);
                    if (absTo) absTo.value = H.isoToDatetimeLocalInput(now.toISOString(), state.tzMode);
                }
                updateTzUi();
                return;
            }
            if (absBar) absBar.style.display = 'none';
            state.from = '';
            state.to = '';
            state.prevWindow = null;
            state.range = parseInt(rangeEl.value, 10) || 3600;
            state.page = 1;
            runSearch();
        });
    }

    var absApply = document.getElementById('gl-exp-abs-apply');
    if (absApply) absApply.addEventListener('click', function () {
        syncUnsaved();
        var f = H.datetimeLocalInputToUtcIso(absFrom.value, state.tzMode);
        var t = H.datetimeLocalInputToUtcIso(absTo.value, state.tzMode);
        if (!f || !t) return;
        state.prevWindow = null;
        state.from = f;
        state.to = t;
        state.page = 1;
        runSearch();
    });
    var absReset = document.getElementById('gl-exp-abs-reset');
    if (absReset) absReset.addEventListener('click', function () { syncUnsaved(); resetLastHour(); });
    if (zoomOutBtn) zoomOutBtn.addEventListener('click', function () { syncUnsaved(); restoreZoom(); });

    if (clearBtn) clearBtn.addEventListener('click', function () {
        state.q = ''; state.baseQuery = ''; state.extraTerms = [];
        state.locationId = ''; state.os = ''; state.groupId = ''; state.eventType = '';
        state.level = ''; state.deviceId = ''; state.deviceLabel = ''; state.page = 1;
        [qEl, locEl, osEl, grpEl, evEl, lvlEl].forEach(function (el) { if (el) el.value = ''; });
        if (state.from && state.to) { resetLastHour(); return; }
        runSearch();
    });

    if (tzBtn) tzBtn.addEventListener('click', function () {
        state.tzMode = state.tzMode === 'local' ? 'utc' : 'local';
        try { localStorage.setItem(tzKey, state.tzMode); } catch (e) {}
        updateTzUi();
        renderChips();
        if (state.lastMeta) renderWhichDevices(state.lastMeta.which_devices || []);
        if (state.lastRows.length) renderRows(state.lastRows);
        if (state.lastMeta) loadFacets(state.reqSeq, buildParams());
    });

    var shareBtn = document.getElementById('gl-exp-share');
    if (shareBtn) shareBtn.addEventListener('click', function () {
        syncUrl();
        H.copyTextWithFallback(window.location.href, function (ok) {
            shareBtn.textContent = ok ? '✓ Copied' : 'Copy failed';
            setTimeout(function () { shareBtn.textContent = 'Share link'; }, 1500);
        });
    });

    // Saved searches in this browser (distinct key from Device tab)
    var expBmKey = 'librenms_graylog_explorer_bookmarks_v1';
    var expBmListEl = document.getElementById('gl-exp-bookmarks-list');
    var expBmBtn = document.getElementById('gl-exp-bookmark-btn');

    function normalizeExplorerBookmark(raw) {
        if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
        var name = String(raw.name == null ? '' : raw.name).trim().slice(0, 40);
        if (!name) return null;
        var cleanId = function (v) {
            var s = String(v == null ? '' : v).trim();
            return /^[1-9]\d*$/.test(s) ? s : '';
        };
        var cleanLevel = function (v) {
            var s = String(v == null ? '' : v).trim();
            return /^[0-7]$/.test(s) ? s : '';
        };
        var q = String(raw.q == null ? '' : raw.q).trim();
        var locationId = cleanId(raw.locationId);
        var os = String(raw.os == null ? '' : raw.os).trim();
        var groupId = cleanId(raw.groupId);
        var eventType = String(raw.eventType == null ? '' : raw.eventType).trim();
        var level = cleanLevel(raw.level);
        var deviceId = cleanId(raw.deviceId);
        var deviceLabel = String(raw.deviceLabel == null ? '' : raw.deviceLabel).trim();
        var hasFilter = q !== '' || locationId !== '' || os !== '' || groupId !== ''
            || eventType !== '' || level !== '' || deviceId !== '';
        if (!hasFilter) return null;
        return {
            name: name,
            q: q,
            locationId: locationId,
            os: os,
            groupId: groupId,
            eventType: eventType,
            level: level,
            deviceId: deviceId,
            deviceLabel: deviceLabel
        };
    }

    function parseExplorerBookmarks(json) {
        var parsed;
        try { parsed = JSON.parse(String(json || '[]')); } catch (e) { return []; }
        if (!Array.isArray(parsed)) return [];
        var clean = [];
        for (var i = 0; i < parsed.length; i++) {
            var item = normalizeExplorerBookmark(parsed[i]);
            if (item) clean.push(item);
        }
        return clean.slice(-12);
    }

    function loadExplorerBookmarks() {
        try { return parseExplorerBookmarks(localStorage.getItem(expBmKey) || '[]'); } catch (e) { return []; }
    }

    function flashBmBtn(msg) {
        if (!expBmBtn) return;
        expBmBtn.textContent = msg;
        setTimeout(function () { expBmBtn.textContent = 'Save this search'; }, 2000);
    }

    function renderExplorerBookmarks() {
        if (!expBmListEl) return;
        var list = loadExplorerBookmarks();
        expBmListEl.innerHTML = '';
        if (!list.length) {
            var empty = document.createElement('div');
            empty.className = 'gl-facet-na';
            empty.textContent = 'No saved searches yet.';
            expBmListEl.appendChild(empty);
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
                var parsedQ = H.parseFlatQuery(bm.q || '');
                state.q = bm.q || '';
                state.baseQuery = parsedQ.baseQuery;
                state.extraTerms = parsedQ.extraTerms;
                if (qEl) qEl.value = state.q;
                state.locationId = bm.locationId || '';
                state.os = bm.os || '';
                state.groupId = bm.groupId || '';
                state.eventType = bm.eventType || '';
                state.level = bm.level || '';
                state.deviceId = bm.deviceId || '';
                state.deviceLabel = bm.deviceId ? (bm.deviceLabel || ('#' + bm.deviceId)) : '';
                if (locEl) locEl.value = state.locationId;
                if (osEl) osEl.value = state.os;
                if (grpEl) grpEl.value = state.groupId;
                if (evEl) evEl.value = state.eventType;
                if (lvlEl) lvlEl.value = state.level;
                state.page = 1;
                setSavedOpen(false);
                runSearch();
            });
            var del = document.createElement('button');
            del.type = 'button';
            del.className = 'gl-facet-x';
            del.setAttribute('aria-label', 'Delete ' + bm.name);
            del.textContent = '×';
            del.addEventListener('click', function (ev) {
                ev.stopPropagation();
                var cur = loadExplorerBookmarks();
                cur.splice(idx, 1);
                try { localStorage.setItem(expBmKey, JSON.stringify(cur)); } catch (e) {}
                renderExplorerBookmarks();
            });
            row.appendChild(go);
            row.appendChild(del);
            expBmListEl.appendChild(row);
        });
    }

    if (expBmBtn) {
        expBmBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            var curQ = qEl ? String(qEl.value || '').trim() : String(state.q || '').trim();
            var candidate = normalizeExplorerBookmark({
                name: 'tmp',
                q: curQ,
                locationId: state.locationId,
                os: state.os,
                groupId: state.groupId,
                eventType: state.eventType,
                level: state.level,
                deviceId: state.deviceId,
                deviceLabel: state.deviceLabel
            });
            if (!candidate) {
                flashBmBtn('Add a search or filter first.');
                return;
            }
            var defaultName = curQ || selectedText(locEl) || state.os || selectedText(grpEl) || selectedText(evEl) || selectedText(lvlEl) || state.deviceLabel || 'Saved search';
            var name = window.prompt('Name for this saved search:', defaultName.slice(0, 40));
            if (!name || !name.trim()) return;
            var entry = normalizeExplorerBookmark({
                name: name,
                q: curQ,
                locationId: state.locationId,
                os: state.os,
                groupId: state.groupId,
                eventType: state.eventType,
                level: state.level,
                deviceId: state.deviceId,
                deviceLabel: state.deviceLabel
            });
            if (!entry) return;
            var cur = loadExplorerBookmarks();
            cur.push(entry);
            try {
                localStorage.setItem(expBmKey, JSON.stringify(cur.slice(-12)));
            } catch (e) {
                flashBmBtn('Could not save');
                return;
            }
            renderExplorerBookmarks();
            setSavedOpen(true);
        });
    }

    if (csvLink) csvLink.addEventListener('click', function () { setExportOpen(false); });
    if (jsonLink) jsonLink.addEventListener('click', function () { setExportOpen(false); });

    if (narrowToggle && narrowAside) {
        narrowToggle.addEventListener('click', function () {
            var open = narrowAside.classList.toggle('is-open');
            narrowToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    if (prevBtn) prevBtn.addEventListener('click', function () { if (state.page > 1) { state.page--; runSearch(); } });
    if (nextBtn) nextBtn.addEventListener('click', function () { state.page++; runSearch(); });

    Array.prototype.forEach.call(root.querySelectorAll('input[data-col-toggle]'), function (cb) {
        cb.addEventListener('change', function () {
            var key = cb.getAttribute('data-col-toggle');
            if (key === 'device' || key === 'severity' || key === 'event') {
                state.cols[key] = Boolean(cb.checked);
                saveExplorerColumns();
                applyExplorerColumns(true);
            }
        });
    });
    if (colResetBtn) {
        colResetBtn.addEventListener('click', function () {
            state.cols = { device: true, severity: true, event: true };
            saveExplorerColumns();
            applyExplorerColumns(true);
        });
    }

    updateTzUi();
    applyExplorerColumns(false);
    renderExplorerBookmarks();
    runSearch();
})();
</script>
@endif
@endsection
