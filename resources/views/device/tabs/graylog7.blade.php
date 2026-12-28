@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
<style>
.gl-wrap { margin-top: 10px; }
.gl-toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 10px; }
.gl-pills { display: flex; flex-wrap: wrap; gap: 5px; margin-bottom: 8px; align-items: center; }
.gl-pill { cursor: pointer; font-size: 12px; padding: 3px 9px; border-radius: 12px; border: 1px solid rgba(128,128,128,0.35); background: transparent; color: inherit; }
.gl-pill:hover, .gl-pill.active { background: #337ab7; color: #fff; border-color: #337ab7; }
.gl-sub-bar { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 10px; font-size: 12px; }
.gl-sub-chip { display: inline-flex; align-items: center; border-radius: 12px; border: 1px solid rgba(128,128,128,0.35); overflow: hidden; font-size: 11px; }
.gl-sub-chip-btn { border: none; background: transparent; color: inherit; padding: 2px 8px; cursor: pointer; }
.gl-sub-chip-btn:hover { background: rgba(51,122,183,0.16); }
.gl-sub-chip-x { border: none; border-left: 1px solid rgba(128,128,128,0.28); background: transparent; color: #d9534f; padding: 2px 6px; cursor: pointer; font-weight: 700; }
.gl-sub-chip-x:hover { background: #d9534f; color: #fff; }
.gl-histo-box { padding: 10px 12px; border: 1px solid rgba(128,128,128,0.25); border-radius: 4px; margin-bottom: 12px; }
.gl-row { cursor: pointer; }
.gl-fields-row { background: rgba(128,128,128,0.06); }
.gl-fields-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 8px 16px; padding: 10px 8px; font-size: 12px; }
.gl-field-item { display: flex; flex-direction: column; gap: 2px; border: 1px solid rgba(128,128,128,0.2); border-radius: 4px; padding: 5px 8px; background: rgba(128,128,128,0.03); min-width: 0; }
.gl-field-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-width: 0; }
.gl-field-key { font-weight: 600; font-size: 11px; opacity: 0.85; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.gl-field-val { font-family: monospace; font-size: 12px; overflow-wrap: anywhere; word-break: normal; }
.gl-field-actions { display: inline-flex; gap: 4px; flex-shrink: 0; white-space: nowrap; }
.gl-field-btn { border: none; background: transparent; cursor: pointer; padding: 0 3px; font-size: 11px; opacity: 0.8; }
.gl-field-btn:hover { opacity: 1; text-decoration: underline; }
.gl-msg-cell { font-family: monospace; font-size: 12px; word-break: break-word; }
.gl-sev-badge { display: inline-block; min-width: 68px; text-align: center; font-size: 11px; padding: 2px 6px; border-radius: 3px; color: #fff; }
.gl-sev-err { background: #c9302c; }
.gl-sev-warn { background: #b86b00; }
.gl-sev-info { background: #0b6b8a; }
.gl-sev-debug { background: #555555; }
.gl-sub-badge { display: inline-block; font-size: 11px; padding: 1px 6px; border-radius: 3px; border: 1px solid rgba(128,128,128,0.35); font-family: monospace; white-space: nowrap; }
.gl-cnt-badge { display: inline-block; min-width: 30px; text-align: center; font-size: 11px; font-weight: 700; padding: 2px 6px; border-radius: 10px; background: #337ab7; color: #fff; }
.gl-group-list { margin: 6px 0 0 0; padding-left: 18px; font-family: monospace; font-size: 11px; max-height: 200px; overflow-y: auto; }
.gl-tl-item { border-left: 3px solid #5bc0de; padding: 6px 12px; margin-bottom: 8px; background: rgba(128,128,128,.04); border-radius: 0 4px 4px 0; }
.gl-tl-danger { border-left-color: #d9534f; }
.gl-tl-warning { border-left-color: #f0ad4e; }
.gl-tl-success { border-left-color: #5cb85c; }
.gl-ev-tag { display: inline-block; font-size: 10px; font-family: monospace; padding: 1px 5px; border-radius: 3px; background: rgba(91,192,222,.18); border: 1px solid rgba(91,192,222,.4); margin-top: 2px; }
</style>

<div class="gl-wrap" id="gl-device-app"
     data-search-url="{{ route('graylog_plugin.device.search', ['device' => $device->device_id]) }}"
     data-timeline-url="{{ route('graylog_plugin.device.timeline', ['device' => $device->device_id]) }}"
     data-investigate-url="{{ route('graylog_plugin.device.investigate', ['device' => $device->device_id]) }}"
     data-export-url="{{ route('graylog_plugin.device.export', ['device' => $device->device_id]) }}"
     data-rule-url="{{ route('graylog_plugin.device.stream_rule', ['device' => $device->device_id]) }}"
     data-default-range="{{ $defaultRange }}"
     data-default-limit="{{ $defaultLimit }}"
     data-initial-q="{{ $initialQuery ?? '' }}"
     data-initial-from="{{ $initialFrom ?? '' }}"
     data-initial-to="{{ $initialTo ?? '' }}"
     data-initial-level="{{ $initialLevel ?? '' }}"
     data-initial-stream="{{ $initialStream ?? '' }}"
     data-initial-view="{{ $initialView ?? 'raw' }}"
     data-initial-port="{{ (int) ($selectedPortId ?? 0) }}"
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
                    <button type="button" class="btn {{ $defaultRange === $sec && empty($initialFrom) ? 'btn-primary' : 'btn-default' }} gl-range-btn" data-range="{{ $sec }}">{{ $label }}</button>
                @endforeach
                <button type="button" id="gl-abs-toggle" class="btn {{ ! empty($initialFrom) ? 'btn-primary' : 'btn-default' }}" title="Custom absolute date/time range">Custom</button>
            </div>

            <div class="btn-group btn-group-xs" id="gl-view-group" role="group" aria-label="View mode">
                <button type="button" class="btn btn-primary gl-view-btn" data-view="raw" title="Chronological log stream">Raw</button>
                <button type="button" class="btn btn-default gl-view-btn" data-view="grouped" title="Collapse repeated log patterns with occurrence counts">Grouped</button>
                <button type="button" class="btn btn-default gl-view-btn" data-view="timeline" title="Unified Incident Timeline: Graylog + LibreNMS Alerts + Eventlog">Timeline</button>
            </div>

            <button type="button" id="gl-ai-btn" class="btn btn-default btn-xs" title="Read-only local diagnosis across bounded, redacted logs &amp; timeline">
                <i class="fa fa-stethoscope" aria-hidden="true"></i> {{ ! empty($hasLocalLlm) ? 'AI Investigation' : 'Quick Diagnosis' }}
            </button>

            <div style="margin-left: auto; display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                <button type="button" id="gl-tz-btn" class="btn btn-default btn-sm" title="Toggle UTC vs Local browser timezone">UTC</button>
                <button type="button" id="gl-copy-link-btn" class="btn btn-default btn-sm" title="Copy shareable investigation URL">
                    <i class="fa fa-link" aria-hidden="true"></i> Share
                </button>
                <button type="button" id="gl-bookmark-btn" class="btn btn-default btn-sm" title="Bookmark current search">
                    <i class="fa fa-bookmark-o" aria-hidden="true"></i> Save
                </button>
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

        {{-- Custom Absolute Date/Time Range Bar --}}
        <div id="gl-abs-bar" class="well well-sm" style="display: {{ ! empty($initialFrom) ? 'flex' : 'none' }}; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 10px; padding: 6px 10px;">
            <strong style="font-size: 11px;">Absolute Window (UTC):</strong>
            <input type="datetime-local" id="gl-abs-from" class="form-control input-sm" style="width: auto; display: inline-block;">
            <span class="text-muted">&rarr;</span>
            <input type="datetime-local" id="gl-abs-to" class="form-control input-sm" style="width: auto; display: inline-block;">
            <button type="button" id="gl-abs-apply" class="btn btn-primary btn-xs">Apply</button>
            <button type="button" id="gl-abs-reset" class="btn btn-default btn-xs">Reset to Relative</button>
            <span id="gl-zoom-hint" class="text-muted" style="font-size: 11px; margin-left: auto;">Tip: Click any histogram bar to zoom into that bucket</span>
        </div>

        {{-- Saved Bookmarks Bar (persisted in localStorage) --}}
        <div id="gl-bookmarks-bar" style="display: none; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 8px; font-size: 11px;"></div>

        {{-- Search & Filter Bar --}}
        <form id="gl-search-form" class="row" style="margin-bottom: 10px;">
            <div class="col-md-4" style="margin-bottom: 6px;">
                <div class="input-group input-group-sm">
                    <span class="input-group-addon"><i class="fa fa-search" aria-hidden="true"></i></span>
                    <input type="text" id="gl-query" class="form-control" value="{{ $initialQuery ?? '' }}"
                           placeholder="Lucene query (e.g. NOT &quot;flashManager&quot;, action:deny)">
                    <span class="input-group-btn">
                        <button type="submit" class="btn btn-primary">Search</button>
                        <button type="button" id="gl-clear-btn" class="btn btn-default" title="Clear query &amp; filters">&times;</button>
                    </span>
                </div>
            </div>
            <div class="col-md-2" style="margin-bottom: 6px;">
                <select id="gl-port" class="form-control input-sm" title="Filter logs to a specific LibreNMS port">
                    <option value="">All Ports ({{ count($devicePorts ?? []) }})</option>
                    @foreach (($devicePorts ?? []) as $dp)
                        <option value="{{ $dp['port_id'] }}" {{ ((int) ($selectedPortId ?? 0)) === $dp['port_id'] ? 'selected' : '' }}>
                            {{ $dp['name'] }}{{ $dp['alias'] !== '' ? ' — '.$dp['alias'] : '' }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2" style="margin-bottom: 6px;">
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
            @php
                $matchMethod = $matchMeta['method'] ?? 'auto';
                $matchConf = $matchMeta['confidence'] ?? 'high';
                $suppressedAliases = $matchMeta['suppressed_aliases'] ?? [];
            @endphp
            <span class="text-muted" style="font-size: 11px; margin-left: auto;">
                Matched {{ $sourceField }} ({{ $matchMethod }}, {{ $matchConf }}):
                @if (! empty($candidates))
                    <code>{{ implode(', ', array_slice($candidates, 0, 5)) }}{{ count($candidates) > 5 ? '…' : '' }}</code>
                @else
                    <span class="label label-danger">unresolved</span>
                @endif
                @if (! empty($suppressedAliases))
                    <span class="label label-warning" title="Short hostname/sysName duplicated on multiple LibreNMS devices and disabled to prevent cross-site log mixing">
                        skipped ambiguous: {{ implode(', ', $suppressedAliases) }}
                    </span>
                @endif
            </span>
        </div>

        {{-- Dynamic Subsystem Facet Chips (Click to focus, × to exclude) --}}
        <div class="gl-sub-bar" id="gl-sub-bar" style="display: none;"></div>

        @if (! empty($pluginLinks) || ! empty($neighbors))
            <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 8px; font-size: 11px;">
                @if (! empty($pluginLinks))
                    <span class="text-muted"><i class="fa fa-plug" aria-hidden="true"></i> Investigate in:</span>
                    @foreach ($pluginLinks as $pl)
                        <a href="{{ $pl['url'] }}" class="btn btn-default btn-xs" title="{{ $pl['description'] }}">
                            <i class="fa {{ $pl['icon'] }}" aria-hidden="true"></i> {{ $pl['label'] }}
                        </a>
                    @endforeach
                @endif
                @if (! empty($neighbors))
                    <span class="text-muted" style="margin-left: 6px;"><i class="fa fa-sitemap" aria-hidden="true"></i> Neighbor Logs:</span>
                    @foreach (array_slice($neighbors, 0, 8) as $nb)
                        <a href="{{ route('device.graylog7', ['device' => $nb['device_id'], 'range' => $defaultRange]) }}"
                           class="btn btn-default btn-xs" title="Inspect Graylog logs on LLDP/CDP neighbor {{ $nb['hostname'] }}">
                            {{ $nb['hostname'] }}
                        </a>
                    @endforeach
                @endif
            </div>
        @endif

        <div id="gl-error-box" class="alert alert-danger" style="display: none;"></div>

        {{-- Read-Only AI Investigation Card (hidden until clicked) --}}
        <div id="gl-ai-panel" class="panel panel-info" style="display: none;">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center;">
                <span>
                    <strong><i class="fa fa-magic" aria-hidden="true"></i> AI Investigation</strong>
                    <span class="label label-success" style="margin-left: 4px;">Read-Only</span>
                    <span id="gl-ai-mode-badge" class="label label-default" style="margin-left: 4px;"></span>
                    <span id="gl-ai-conf-badge" class="label label-warning" style="margin-left: 4px;"></span>
                </span>
                <button type="button" id="gl-ai-close" class="btn btn-default btn-xs">&times;</button>
            </div>
            <div class="panel-body" style="padding: 10px 14px;">
                <form id="gl-ai-form" class="input-group input-group-sm" style="margin-bottom: 10px;">
                    <input type="text" id="gl-ai-question" class="form-control"
                           placeholder="Ask a read-only question (e.g. Why did this switch lose connectivity?)">
                    <span class="input-group-btn">
                        <button type="submit" class="btn btn-info">Analyze Evidence</button>
                    </span>
                </form>
                <div id="gl-ai-output" class="text-muted" style="font-size: 12px;">Click Analyze Evidence to inspect bounded, redacted logs &amp; timeline.</div>
            </div>
        </div>

        {{-- Severity-Stacked Volume Histogram --}}
        <div class="gl-histo-box">
            <div style="display: flex; flex-wrap: wrap; justify-content: space-between; font-size: 11px; margin-bottom: 6px; gap: 6px;">
                <span>
                    <strong>Log Volume by Severity</strong>
                    <span id="gl-summary-count" class="text-muted"></span>
                </span>
                <span id="gl-window-totals">
                    <span style="color:#d9534f;">&#9632; Error (&le;3)</span> &nbsp;
                    <span style="color:#f0ad4e;">&#9632; Warning (4)</span> &nbsp;
                    <span style="color:#5bc0de;">&#9632; Info/Debug (5-7)</span>
                </span>
            </div>
            <div id="gl-histogram" style="height: 84px; width: 100%;"></div>
        </div>

        {{-- Unified Incident Timeline Panel (toggled via Timeline button) --}}
        <div id="gl-timeline-panel" class="panel panel-default" style="display: none;">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center;">
                <strong><i class="fa fa-clock-o" aria-hidden="true"></i> Unified Incident Timeline (Graylog + LibreNMS Alerts + Eventlog)</strong>
                <span id="gl-timeline-counts" class="text-muted" style="font-size: 11px;"></span>
            </div>
            <div id="gl-timeline-body" class="panel-body" style="max-height: 540px; overflow-y: auto;">
                <div class="text-muted text-center">Loading correlated incident timeline…</div>
            </div>
        </div>

        {{-- Messages Table --}}
        <div id="gl-messages-panel" class="panel panel-default">
            <div class="table-responsive">
                <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                    <thead>
                        <tr>
                            <th style="width: 155px;">Timestamp (UTC)</th>
                            <th style="width: 92px;">Severity</th>
                            <th style="width: 145px;">Subsystem</th>
                            <th id="gl-col4-head" style="width: 105px;">Facility</th>
                            <th id="gl-msg-col-head">Message <span class="text-muted" style="font-weight: normal; font-size: 11px;">(click row to inspect structured fields)</span></th>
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

        {{-- Optional Read-Write Control: Add Device Stream Rule (Admin-only) --}}
        @if ($isReadWrite && ! empty($isAdmin) && ! empty($streams))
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
    var timelineUrl = root.getAttribute('data-timeline-url');
    var investigateUrl = root.getAttribute('data-investigate-url');
    var exportUrl = root.getAttribute('data-export-url');
    var ruleUrl = root.getAttribute('data-rule-url');
    var csrf = root.getAttribute('data-csrf');

    var state = {
        range: parseInt(root.getAttribute('data-default-range') || '3600', 10),
        from: root.getAttribute('data-initial-from') || '',
        to: root.getAttribute('data-initial-to') || '',
        limit: parseInt(root.getAttribute('data-default-limit') || '50', 10),
        page: 1,
        q: root.getAttribute('data-initial-q') || '',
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
        var pCsv = buildParams();
        pCsv.set('format', 'csv');
        csvLink.href = exportUrl + '?' + pCsv.toString();

        var pJson = buildParams();
        pJson.set('format', 'json');
        jsonLink.href = exportUrl + '?' + pJson.toString();
    }

    function appendQueryTerm(term) {
        state.q = state.q ? ('(' + state.q + ') AND ' + term) : term;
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
            incBtn.addEventListener('click', function () {
                appendQueryTerm('"' + escapedTok + '"');
            });

            var excBtn = document.createElement('button');
            excBtn.type = 'button';
            excBtn.className = 'gl-sub-chip-x';
            excBtn.title = 'Exclude ' + token + ' from results';
            excBtn.textContent = '×';
            excBtn.addEventListener('click', function () {
                appendQueryTerm('NOT "' + escapedTok + '"');
            });

            chip.appendChild(incBtn);
            chip.appendChild(excBtn);
            subBar.appendChild(chip);
        });
    }

    function renderHistogram(buckets) {
        if (!buckets || !buckets.length) {
            histoEl.innerHTML = '<div class="text-muted text-center" style="padding-top:28px;font-size:12px;">No messages in selected window</div>';
            return;
        }
        var maxVal = 0;
        buckets.forEach(function (b) { if (b.total > maxVal) maxVal = b.total; });
        if (maxVal === 0) {
            histoEl.innerHTML = '<div class="text-muted text-center" style="padding-top:28px;font-size:12px;">No messages in selected window</div>';
            return;
        }
        var w = 1000, h = 80, padB = 18, plotH = h - padB;
        var step = (w - 10) / buckets.length;
        var barW = Math.max(4, Math.min(48, Math.floor(step) - 2));
        var svg = ['<svg viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none" style="width:100%;height:80px;display:block;">'];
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
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hUnk.toFixed(1) + '" fill="#999999"><title>' + esc(b.bucket) + ': ' + (b.unknown || 0) + ' unknown severity</title></rect>');
            }
            if (hInfo > 0) {
                y -= hInfo;
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hInfo.toFixed(1) + '" fill="#5bc0de"><title>' + esc(b.bucket) + ': ' + b.total + ' total (' + b.error + ' err, ' + b.warning + ' warn, ' + b.info + ' info' + ((b.unknown || 0) > 0 ? ', ' + b.unknown + ' unk' : '') + ')</title></rect>');
            }
            if (hWarn > 0) {
                y -= hWarn;
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hWarn.toFixed(1) + '" fill="#f0ad4e"><title>' + esc(b.bucket) + ': ' + b.warning + ' warning</title></rect>');
            }
            if (hErr > 0) {
                y -= hErr;
                svg.push('<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + barW + '" height="' + hErr.toFixed(1) + '" fill="#d9534f"><title>' + esc(b.bucket) + ': ' + b.error + ' error</title></rect>');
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
            tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted" style="padding:18px;">No messages matched this query.</td></tr>';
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
            var tsHtml = esc(g.lastTs);
            if (cnt > 1 && g.firstTs !== g.lastTs) {
                tsHtml += '<div class="text-muted" style="font-size:10px;">since ' + esc(g.firstTs) + '</div>';
            }

            var tr = document.createElement('tr');
            tr.className = 'gl-row';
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
                    li.textContent = '[' + it.timestamp + '] ' + it.message;
                    ul.appendChild(li);
                });
                td.appendChild(ul);
            }

            td.appendChild(buildFieldsGrid(row));
            detailTr.appendChild(td);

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

            tbody.appendChild(tr);
            tbody.appendChild(detailTr);
        });
    }

    function renderRawRows(rows) {
        if (!rows || !rows.length) {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted" style="padding:18px;">No messages matched this query.</td></tr>';
            return;
        }
        tbody.innerHTML = '';
        rows.forEach(function (row) {
            var tr = document.createElement('tr');
            tr.className = 'gl-row';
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

            tbody.appendChild(tr);
            tbody.appendChild(detailTr);
        });
    }

    function loadTimeline() {
        if (!tlBody || !timelineUrl) return;
        tlBody.innerHTML = '<div class="text-muted text-center" style="padding: 16px;">Loading correlated incident timeline…</div>';
        fetch(timelineUrl + '?range=' + encodeURIComponent(String(state.range)), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                var evs = d.events || [];
                var c = d.counts || {};
                if (tlCounts) {
                    tlCounts.textContent = 'Graylog: ' + (c.graylog || 0) + ' · Alerts: ' + (c.alert || 0) + ' · Eventlog: ' + (c.eventlog || 0);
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
                            '<strong>' + esc(ev.timestamp) + '</strong> · <span class="label label-default">' + esc(ev.source_label) + '</span>' + badgeHtml + ifHtml +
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
        if (col4) {
            col4.textContent = state.viewMode === 'grouped' ? 'Count' : 'Facility';
        }
        if (state.viewMode === 'grouped') {
            renderGroupedRows(state.lastRows);
        } else {
            renderRawRows(state.lastRows);
        }
    }

    var activeController = null;
    var inFlight = false;

    function loadLogs(isAutoRefresh) {
        if (isAutoRefresh && inFlight) {
            return;
        }
        if (activeController && typeof activeController.abort === 'function') {
            activeController.abort();
        }
        activeController = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        inFlight = true;

        syncShareUrl();
        updateExportLinks();
        errBox.style.display = 'none';
        if (!isAutoRefresh) {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted" style="padding:18px;">Querying Graylog 7…</td></tr>';
        }

        var fetchOpts = { headers: { 'Accept': 'application/json' } };
        if (activeController) fetchOpts.signal = activeController.signal;

        fetch(searchUrl + '?' + buildParams().toString(), fetchOpts)
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.ok && data.error) {
                    errBox.style.display = 'block';
                    errBox.textContent = data.error;
                }
                state.lastRows = data.rows || [];
                renderSubsystemChips(data.subsystems || []);
                renderHistogram(data.histogram || []);
                renderTable();

                var st = data.severity_totals;
                if (st && winTotalsEl) {
                    var unkHtml = Number(st.unknown || 0) > 0
                        ? ' &nbsp; <span style="color:#999999;">&#9632; Unknown: <strong>' + Number(st.unknown).toLocaleString() + '</strong></span>'
                        : '';
                    winTotalsEl.innerHTML =
                        '<span style="color:#d9534f;">&#9632; Error (&le;3): <strong>' + Number(st.error || 0).toLocaleString() + '</strong></span> &nbsp; ' +
                        '<span style="color:#f0ad4e;">&#9632; Warning (4): <strong>' + Number(st.warning || 0).toLocaleString() + '</strong></span> &nbsp; ' +
                        '<span style="color:#5bc0de;">&#9632; Info/Debug (5-7): <strong>' + Number(st.info || 0).toLocaleString() + '</strong></span>' +
                        unkHtml;
                }

                summaryEl.textContent = '(' + state.lastRows.length + ' shown / ' + Number(data.total || 0).toLocaleString() + ' in window)';
                pageInfoEl.textContent = 'Page ' + state.page + ' — showing ' + state.lastRows.length + ' of ' + Number(data.total || 0).toLocaleString();
                prevBtn.disabled = state.page <= 1;
                nextBtn.disabled = state.lastRows.length < state.limit;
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
        state.q = queryInput.value.trim();
        state.stream = streamSelect.value;
        state.level = levelSelect.value;
        state.limit = parseInt(limitSelect.value, 10) || 50;
        state.page = 1;
        loadLogs();
    });

    document.getElementById('gl-clear-btn').addEventListener('click', function () {
        state.q = '';
        state.portId = '';
        state.level = '';
        state.stream = '';
        state.page = 1;
        queryInput.value = '';
        if (portSelect) portSelect.value = '';
        levelSelect.value = '';
        streamSelect.value = '';
        document.querySelectorAll('#gl-quick-pills .gl-pill').forEach(function (p, i) {
            p.classList.toggle('active', i === 0);
        });
        loadLogs();
    });

    [portSelect, streamSelect, levelSelect, limitSelect].forEach(function (el) {
        if (!el) return;
        el.addEventListener('change', function () {
            state.portId = portSelect ? portSelect.value : '';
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

    // Absolute date/time range controls
    var absToggle = document.getElementById('gl-abs-toggle');
    var absBarEl = document.getElementById('gl-abs-bar');
    var absFromEl = document.getElementById('gl-abs-from');
    var absToEl = document.getElementById('gl-abs-to');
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

    // Timezone toggle (UTC vs Local)
    var tzBtn = document.getElementById('gl-tz-btn');
    if (tzBtn) {
        tzBtn.addEventListener('click', function () {
            state.tzMode = state.tzMode === 'utc' ? 'local' : 'utc';
            tzBtn.textContent = state.tzMode === 'utc' ? 'UTC' : 'Local TZ';
            renderTable();
        });
    }

    // Shareable URL copy button
    var copyLinkBtn = document.getElementById('gl-copy-link-btn');
    if (copyLinkBtn) {
        copyLinkBtn.addEventListener('click', function () {
            syncShareUrl();
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(window.location.href).then(function () {
                    copyLinkBtn.innerHTML = '<i class="fa fa-check"></i> Copied';
                    setTimeout(function () { copyLinkBtn.innerHTML = '<i class="fa fa-link"></i> Share'; }, 1500);
                });
            }
        });
    }

    // Saved Searches / Bookmarks (localStorage)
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
                state.q = bm.q || '';
                state.level = bm.level || '';
                state.stream = bm.stream || '';
                queryInput.value = state.q;
                levelSelect.value = state.level;
                streamSelect.value = state.stream;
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
            renderTable();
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
        body.append('range', String(state.range));
        if (aiQ && aiQ.value.trim()) body.append('question', aiQ.value.trim());

        fetch(investigateUrl, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            if (aiModeBadge) aiModeBadge.textContent = d.mode === 'local_llm' ? 'Local LLM' : 'Deterministic';
            if (aiConfBadge) aiConfBadge.textContent = 'Confidence: ' + (d.confidence || 'medium');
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
            if (isHidden && aiQ) {
                aiQ.focus();
            }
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

    document.getElementById('gl-autorefresh').addEventListener('change', function (e) {
        if (state.timer) { clearInterval(state.timer); state.timer = null; }
        var sec = parseInt(e.target.value, 10);
        if (sec > 0) { state.timer = setInterval(function () { loadLogs(true); }, sec * 1000); }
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
