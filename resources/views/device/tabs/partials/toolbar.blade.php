@php
    $matchMethod = $matchMeta['method'] ?? 'auto';
    $matchConf = $matchMeta['confidence'] ?? 'high';
    $suppressedAliases = $matchMeta['suppressed_aliases'] ?? [];
@endphp

{{-- Row 1: Compact Primary Toolbar (Search + Time Range + Severity + View + Refresh + More) --}}
<div class="gl-primary-bar">
    <form id="gl-search-form" class="gl-search-box" style="margin: 0;">
        <div class="input-group input-group-sm">
            <span class="input-group-addon" title="Graylog 7 Logs ({{ $isReadWrite ? 'Read-Write' : 'Read-Only' }})">
                <i class="fa fa-search" aria-hidden="true"></i>
            </span>
            <input type="text" id="gl-query" class="form-control" value="{{ $initialQuery ?? '' }}"
                   placeholder="Lucene query (e.g. NOT &quot;flashManager&quot;, action:deny)">
            <span class="input-group-btn">
                <button type="submit" class="btn btn-primary">Search</button>
                <button type="button" id="gl-clear-btn" class="btn btn-default" title="Clear query &amp; filters">&times;</button>
            </span>
        </div>
    </form>

    <div class="btn-group btn-group-sm" id="gl-range-group" role="group" aria-label="Time range">
        @foreach ([900 => '15m', 3600 => '1h', 21600 => '6h', 86400 => '24h', 604800 => '7d'] as $sec => $label)
            <button type="button" class="btn {{ $defaultRange === $sec && empty($initialFrom) ? 'btn-primary' : 'btn-default' }} gl-range-btn" data-range="{{ $sec }}">{{ $label }}</button>
        @endforeach
        <button type="button" id="gl-abs-toggle" class="btn {{ ! empty($initialFrom) ? 'btn-primary' : 'btn-default' }}" title="Custom absolute date/time range">Custom</button>
    </div>

    <select id="gl-level" class="form-control input-sm" style="width: auto;" aria-label="Severity filter">
        <option value="">Any Severity</option>
        <option value="2" {{ ($initialLevel ?? '') === '2' ? 'selected' : '' }}>&le; 2 Critical</option>
        <option value="3" {{ ($initialLevel ?? '') === '3' ? 'selected' : '' }}>&le; 3 Error</option>
        <option value="4" {{ ($initialLevel ?? '') === '4' ? 'selected' : '' }}>&le; 4 Warning</option>
        <option value="5" {{ ($initialLevel ?? '') === '5' ? 'selected' : '' }}>&le; 5 Notice</option>
        <option value="6" {{ ($initialLevel ?? '') === '6' ? 'selected' : '' }}>&le; 6 Info</option>
        <option value="7" {{ ($initialLevel ?? '') === '7' ? 'selected' : '' }}>&le; 7 Debug</option>
    </select>

    <div class="btn-group btn-group-sm" id="gl-view-group" role="group" aria-label="View mode">
        <button type="button" class="btn {{ ($initialView ?? 'raw') === 'raw' ? 'btn-primary' : 'btn-default' }} gl-view-btn" data-view="raw" title="Chronological log stream">Raw</button>
        <button type="button" class="btn {{ ($initialView ?? 'raw') === 'grouped' ? 'btn-primary' : 'btn-default' }} gl-view-btn" data-view="grouped" title="Collapse repeated log patterns with occurrence counts">Grouped</button>
        <button type="button" class="btn {{ ($initialView ?? 'raw') === 'timeline' ? 'btn-primary' : 'btn-default' }} gl-view-btn" data-view="timeline" title="Unified Incident Timeline: Graylog + LibreNMS Alerts + Eventlog">Timeline</button>
    </div>

    <div style="margin-left: auto; display: inline-flex; gap: 5px; align-items: center;">
        <button type="button" id="gl-refresh-btn" class="btn btn-default btn-sm" title="Refresh logs">
            <i class="fa fa-refresh" aria-hidden="true"></i>
        </button>

        {{-- More Menu (Secondary Filters, Export, Diagnosis, Context & Neighbors) --}}
        <div class="gl-more-wrap" id="gl-more-wrap">
            <button type="button" id="gl-more-btn" class="btn btn-default btn-sm" aria-haspopup="true" aria-expanded="false">
                <i class="fa fa-sliders" aria-hidden="true"></i> More
                <span id="gl-more-badge" class="badge" style="display: none; font-size: 10px; margin-left: 2px;">0</span>
                <span class="caret"></span>
            </button>

            <div id="gl-more-menu" class="gl-more-menu" style="display: none;" role="menu">
                <div class="gl-more-sec">
                    <div class="gl-more-title">Secondary Filters</div>
                    <div class="gl-more-grid">
                        <div>
                            <label for="gl-port" style="font-size: 11px; margin-bottom: 2px;">Port</label>
                            <input type="search" id="gl-port-search" class="form-control input-sm" placeholder="Filter ports…" style="margin-bottom: 4px;" aria-label="Filter port list">
                            <select id="gl-port" class="form-control input-sm" title="Filter logs to a specific LibreNMS port">
                                <option value="">All Ports ({{ count($devicePorts ?? []) }})</option>
                                @foreach (($devicePorts ?? []) as $dp)
                                    <option value="{{ $dp['port_id'] }}" {{ ((int) ($selectedPortId ?? 0)) === $dp['port_id'] ? 'selected' : '' }}>
                                        {{ $dp['name'] }}{{ $dp['alias'] !== '' ? ' — '.$dp['alias'] : '' }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="gl-stream" style="font-size: 11px; margin-bottom: 2px;">Stream</label>
                            <select id="gl-stream" class="form-control input-sm">
                                <option value="">All Streams</option>
                                @foreach ($streams as $st)
                                    @php
                                        $stId = (string) ($st['id'] ?? '');
                                        $stTitle = (string) ($st['title'] ?? $stId);
                                    @endphp
                                    <option value="{{ $stId }}" {{ ($initialStream ?? '') === $stId ? 'selected' : '' }}>{{ $stTitle }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="gl-limit" style="font-size: 11px; margin-bottom: 2px;">Page Size</label>
                            <select id="gl-limit" class="form-control input-sm">
                                @foreach ([25, 50, 100, 250] as $lim)
                                    <option value="{{ $lim }}" {{ $defaultLimit === $lim ? 'selected' : '' }}>{{ $lim }} rows</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="gl-autorefresh" style="font-size: 11px; margin-bottom: 2px;">Auto-Refresh</label>
                            <select id="gl-autorefresh" class="form-control input-sm">
                                <option value="0">Off</option>
                                <option value="15">Every 15s</option>
                                <option value="30">Every 30s</option>
                                <option value="60">Every 60s</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="gl-more-sec">
                    <div class="gl-more-title">Tools &amp; Export</div>
                    <div class="gl-more-actions">
                        <button type="button" id="gl-ai-btn" class="btn btn-info btn-xs" title="Read-only local diagnosis across bounded, redacted logs &amp; timeline">
                            <i class="fa fa-stethoscope" aria-hidden="true"></i> {{ ! empty($hasLocalLlm) ? 'AI Investigation' : 'Quick Diagnosis' }}
                        </button>
                        <button type="button" id="gl-tz-btn" class="btn btn-default btn-xs" title="Toggle UTC vs Local browser timezone">UTC</button>
                        <button type="button" id="gl-copy-link-btn" class="btn btn-default btn-xs" title="Copy shareable investigation URL">
                            <i class="fa fa-link" aria-hidden="true"></i> Share
                        </button>
                        <button type="button" id="gl-bookmark-btn" class="btn btn-default btn-xs" title="Bookmark current search">
                            <i class="fa fa-bookmark-o" aria-hidden="true"></i> Save
                        </button>
                        <a id="gl-export-csv" href="#" class="btn btn-default btn-xs" title="Download CSV">
                            <i class="fa fa-download" aria-hidden="true"></i> CSV
                        </a>
                        <a id="gl-export-json" href="#" class="btn btn-default btn-xs" title="Download JSON">JSON</a>
                        <a id="gl-deep-link" href="{{ $publicUrl ?: '#' }}" target="_blank" rel="noopener noreferrer"
                           class="btn btn-default btn-xs" style="{{ $publicUrl === '' ? 'display:none;' : '' }}">
                            Graylog <i class="fa fa-external-link" aria-hidden="true"></i>
                        </a>
                    </div>
                </div>

                @if (! empty($pluginLinks) || ! empty($neighbors))
                    <div class="gl-more-sec">
                        <div class="gl-more-title">Related Context</div>
                        <div class="gl-more-actions">
                            @foreach (($pluginLinks ?? []) as $pl)
                                <a href="{{ $pl['url'] }}" class="btn btn-default btn-xs" title="{{ $pl['description'] }}">
                                    <i class="fa {{ $pl['icon'] }}" aria-hidden="true"></i> {{ $pl['label'] }}
                                </a>
                            @endforeach
                            @foreach (array_slice($neighbors ?? [], 0, 8) as $nb)
                                <a href="{{ route('device.graylog7', ['device' => $nb['device_id'], 'range' => $defaultRange]) }}"
                                   class="btn btn-default btn-xs" title="Inspect Graylog logs on LLDP/CDP neighbor {{ $nb['hostname'] }}">
                                    <i class="fa fa-sitemap" aria-hidden="true"></i> {{ $nb['hostname'] }}
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div class="gl-more-sec">
                    <div class="gl-more-title">
                        Source Identity
                        <span class="label {{ $isReadWrite ? 'label-warning' : 'label-info' }}" style="float: right; font-size: 10px;">
                            {{ $isReadWrite ? 'Read-Write' : 'Read-Only' }}
                        </span>
                    </div>
                    <div class="text-muted" style="font-size: 11px; line-height: 1.5;">
                        Matched <code>{{ $sourceField }}</code> ({{ $matchMethod }}, {{ $matchConf }}):
                        @if (! empty($candidates))
                            <code>{{ implode(', ', array_slice($candidates, 0, 5)) }}{{ count($candidates) > 5 ? '…' : '' }}</code>
                        @else
                            <span class="label label-danger">unresolved</span>
                        @endif
                        @if (! empty($suppressedAliases))
                            <div style="margin-top: 4px;">
                                <span class="label label-warning">skipped ambiguous: {{ implode(', ', $suppressedAliases) }}</span>
                            </div>
                        @endif
                    </div>
                    @if (! empty($isAdmin))
                        <div style="margin-top: 6px; display: flex; gap: 6px; flex-wrap: wrap;">
                            <a href="{{ route('graylog_plugin.identity') }}" class="btn btn-default btn-xs">
                                <i class="fa fa-id-card-o" aria-hidden="true"></i> Edit Mapping
                            </a>
                            @if ($isReadWrite)
                                <a href="{{ route('graylog_plugin.overview') }}#gl-streams-panel" class="btn btn-warning btn-xs">
                                    <i class="fa fa-wrench" aria-hidden="true"></i> Manage Stream Rules
                                </a>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Row 2: OS-Aware Quick Filter Pills --}}
<div class="gl-pills" id="gl-quick-pills">
    <button type="button" class="gl-pill active" data-qf-query="" data-qf-level="">All</button>
    @foreach ($quickFilters as $qf)
        <button type="button" class="gl-pill"
                data-qf-query="{{ $qf['query'] }}"
                data-qf-level="{{ $qf['level'] !== null ? (string) $qf['level'] : '' }}">
            {{ $qf['label'] }}
        </button>
    @endforeach
    @if (empty($candidates))
        <span class="label label-danger" style="margin-left: auto;" title="No unambiguous Graylog source identifier matched this device">Unresolved source</span>
    @elseif (! empty($suppressedAliases))
        <span class="label label-warning" style="margin-left: auto;" title="Duplicate short hostname/sysName skipped to prevent cross-site log mixing">
            Skipped ambiguous: {{ implode(', ', $suppressedAliases) }}
        </span>
    @endif
</div>

{{-- On-demand Absolute Date/Time Range Bar --}}
<div id="gl-abs-bar" class="well well-sm" style="display: {{ ! empty($initialFrom) ? 'flex' : 'none' }}; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 8px; padding: 6px 10px;">
    <strong style="font-size: 11px;">Absolute Window (UTC):</strong>
    <input type="datetime-local" id="gl-abs-from" class="form-control input-sm" style="width: auto; display: inline-block;">
    <span class="text-muted">&rarr;</span>
    <input type="datetime-local" id="gl-abs-to" class="form-control input-sm" style="width: auto; display: inline-block;">
    <button type="button" id="gl-abs-apply" class="btn btn-primary btn-xs">Apply</button>
    <button type="button" id="gl-abs-reset" class="btn btn-default btn-xs">Reset to Relative</button>
    <span id="gl-zoom-hint" class="text-muted" style="font-size: 11px; margin-left: auto;">Tip: Click any histogram bar to zoom into that bucket</span>
</div>

{{-- On-demand Saved Bookmarks Bar (persisted in localStorage) --}}
<div id="gl-bookmarks-bar" style="display: none; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 8px; font-size: 11px;"></div>

{{-- On-demand Dynamic Subsystem Facet Chips --}}
<div class="gl-sub-bar" id="gl-sub-bar" style="display: none;"></div>
