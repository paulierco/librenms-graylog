@php
    $matchMethod = $matchMeta['method'] ?? 'auto';
    $matchConf = $matchMeta['confidence'] ?? 'high';
    $suppressedAliases = $matchMeta['suppressed_aliases'] ?? [];
@endphp

<div id="gl-error-box" class="alert alert-danger" style="display:none;" role="alert"></div>
<div id="gl-ambiguous-notice" class="alert alert-warning" style="display:none;" role="status"></div>

{{-- Read-Only Quick Diagnosis / AI Investigation Card (hidden until clicked) --}}
<div id="gl-ai-panel" class="panel panel-info" style="display:none;">
    <div class="panel-heading">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
            <span>
                <strong>
                    <i class="fa fa-stethoscope" aria-hidden="true"></i>
                    {{ ! empty($hasLocalLlm) ? 'AI Investigation' : 'Quick Diagnosis' }}
                </strong>
                <span class="label label-success" style="margin-left:4px;">Read-Only</span>
                <span id="gl-ai-mode-badge" class="label label-default" style="margin-left:4px;display:none;"></span>
                <span id="gl-ai-conf-badge" class="label label-warning" style="margin-left:4px;display:none;"></span>
            </span>
            <button type="button" id="gl-ai-close" class="btn btn-default btn-xs" aria-label="Close diagnosis panel">&times;</button>
        </div>
    </div>
    <div class="panel-body" style="padding:10px 14px;">
        <form id="gl-ai-form" class="input-group input-group-sm" style="margin-bottom:10px;">
            <input type="text" id="gl-ai-question" class="form-control"
                   placeholder="Ask a read-only question (e.g. Why did this switch lose connectivity?)">
            <span class="input-group-btn">
                <button type="submit" class="btn btn-info">Analyze Evidence</button>
            </span>
        </form>
        <div id="gl-ai-output" class="text-muted" style="font-size:12px;">Click Analyze Evidence to inspect bounded, redacted logs &amp; timeline.</div>
    </div>
</div>

<div class="gl-dt-grid">
    {{-- Mobile toggle button (visible below 768 px; sidebar starts closed) --}}
    <button type="button" id="gl-narrow-toggle" class="btn btn-default btn-sm gl-narrow-toggle" aria-expanded="false" aria-controls="gl-narrow-aside">
        <i class="fa fa-filter" aria-hidden="true"></i> Narrow down <span class="badge" id="gl-narrow-badge" style="margin-left:4px;">0</span>
    </button>

    {{-- Left sidebar: Narrow down --}}
    <aside class="gl-dt-aside" id="gl-narrow-aside" aria-label="Narrow down">
        <div>
            <h2 class="gl-facet-head">Severity</h2>
            <div id="gl-facet-severity">
                <div class="gl-facet-na">Loading counts&hellip;</div>
            </div>
        </div>

        <div>
            <h2 class="gl-facet-head">What happened <span class="gl-facet-scope">on this page</span></h2>
            <div id="gl-facet-events">
                <div class="gl-facet-na">Loading&hellip;</div>
            </div>
        </div>

        <div>
            <h2 class="gl-facet-head">Port <span class="gl-facet-scope">on this page</span></h2>
            <div id="gl-facet-ports"></div>
            <div style="padding:4px 6px 0;">
                <input type="search" id="gl-port-search" class="form-control input-sm" placeholder="Filter ports…" style="margin-bottom:4px;height:26px;font-size:11px;" aria-label="Filter port list">
                <select id="gl-port" class="form-control input-sm" style="height:26px;font-size:11px;" aria-label="Select port">
                    <option value="">All ports ({{ count($devicePorts ?? []) }})</option>
                    @foreach (($devicePorts ?? []) as $dp)
                        <option value="{{ $dp['port_id'] }}" {{ ((int) ($selectedPortId ?? 0)) === $dp['port_id'] ? 'selected' : '' }}>
                            {{ $dp['name'] }}{{ $dp['alias'] !== '' ? ' — '.$dp['alias'] : '' }}
                        </option>
                    @endforeach
                </select>
            </div>
        </div>

        <div>
            <h2 class="gl-facet-head">Part of the device <span class="gl-facet-scope">on this page</span></h2>
            <div id="gl-facet-subsystems">
                <div class="gl-facet-na">Loading&hellip;</div>
            </div>
        </div>

        @if (! empty($streams))
            <div>
                <h2 class="gl-facet-head">Stream</h2>
                <div style="padding:0 6px;">
                    <select id="gl-stream" class="form-control input-sm" style="height:26px;font-size:11px;" aria-label="Select stream">
                        <option value="">All streams</option>
                        @foreach ($streams as $st)
                            @php
                                $stId = (string) ($st['id'] ?? '');
                                $stTitle = (string) ($st['title'] ?? $stId);
                            @endphp
                            <option value="{{ $stId }}" {{ ($initialStream ?? '') === $stId ? 'selected' : '' }}>{{ $stTitle }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        @else
            <select id="gl-stream" style="display:none;" aria-hidden="true"><option value="">All streams</option></select>
        @endif
    </aside>

    {{-- Main column: 90px Chart + Views + Messages/Timeline Table --}}
    <div class="gl-dt-main">
        <section class="gl-chart-wrap" aria-label="Log volume chart">
            <div class="gl-chart-top">
                <span>
                    <strong id="gl-summary-count">Loading&hellip;</strong>
                    <span id="gl-window-totals" class="text-muted" style="margin-left:8px;"></span>
                </span>
                <span style="display:inline-flex;flex-wrap:wrap;align-items:center;gap:8px;">
                    <button type="button" id="gl-zoom-out-btn" class="btn btn-default btn-xs" style="display:none;">Zoom out</button>
                    <span class="text-muted">Click a bar to zoom in.</span>
                    <button type="button" id="gl-tz-btn" class="gl-dt-tz-btn" title="Switch between browser local time and UTC">Local time</button>
                </span>
            </div>
            <div id="gl-histogram" style="min-height:90px;position:relative;"></div>
        </section>

        {{-- Unified Views + Messages Card --}}
        <section class="panel panel-default" style="margin-bottom:0;">
            <div class="gl-dt-views">
                <div class="btn-group btn-group-sm" id="gl-view-group" role="group" aria-label="View mode">
                    <button type="button" class="btn {{ ($initialView ?? 'raw') === 'raw' ? 'btn-primary' : 'btn-default' }} gl-view-btn" data-view="raw" aria-pressed="{{ ($initialView ?? 'raw') === 'raw' ? 'true' : 'false' }}">Messages</button>
                    <button type="button" class="btn {{ ($initialView ?? 'raw') === 'grouped' ? 'btn-primary' : 'btn-default' }} gl-view-btn" data-view="grouped" aria-pressed="{{ ($initialView ?? 'raw') === 'grouped' ? 'true' : 'false' }}">Group repeats</button>
                    <button type="button" class="btn {{ ($initialView ?? 'raw') === 'timeline' ? 'btn-primary' : 'btn-default' }} gl-view-btn" data-view="timeline" aria-pressed="{{ ($initialView ?? 'raw') === 'timeline' ? 'true' : 'false' }}">With alerts and changes</button>
                </div>
                <span id="gl-live-status" class="text-muted" style="font-size:11px;display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    <button type="button" id="gl-live-new-btn" class="btn btn-info btn-xs" style="display:none;">New messages - show</button>
                    <label for="gl-autorefresh" style="margin:0;font-weight:400;">Refresh:</label>
                    <select id="gl-autorefresh" class="form-control input-sm" style="height:26px;padding:2px 6px;font-size:11px;width:auto;">
                        <option value="0">Off</option>
                        <option value="15">Every 15s</option>
                        <option value="30">Every 30s</option>
                        <option value="60">Every 60s</option>
                    </select>
                    <button type="button" id="gl-refresh-btn" class="btn btn-default btn-xs" title="Refresh logs">
                        <i class="fa fa-refresh" aria-hidden="true"></i>
                    </button>
                </span>
            </div>

            {{-- Timeline panel (shown when "With alerts and changes" is active) --}}
            <div id="gl-timeline-panel" style="display:none;">
                <div style="padding:7px 12px;border-bottom:1px solid var(--gl-rule);font-size:11px;display:flex;justify-content:space-between;align-items:center;">
                    <span class="text-muted">Graylog messages, LibreNMS alerts and event log</span>
                    <span id="gl-timeline-counts" class="text-muted"></span>
                </div>
                <div id="gl-timeline-body" style="padding:10px 12px;max-height:540px;overflow-y:auto;">
                    <div class="text-muted text-center">Loading alerts and changes&hellip;</div>
                </div>
            </div>

            {{-- Messages / Group repeats table --}}
            <div id="gl-messages-panel">
                <div class="table-responsive gl-dt-msg-table-wrap">
                    <table class="table table-condensed table-hover gl-dt-msg-table" role="table" style="margin-bottom:0;">
                        <thead role="rowgroup">
                            <tr role="row">
                                <th role="columnheader" style="width:140px;" id="gl-ts-col-head">Time</th>
                                <th role="columnheader" style="width:92px;">Severity</th>
                                <th role="columnheader" style="width:155px;" id="gl-col3-head">Event</th>
                                <th role="columnheader">Message <span class="gl-hint">(click or press Enter for actions and fields)</span></th>
                            </tr>
                        </thead>
                        <tbody id="gl-tbody" role="rowgroup">
                            <tr role="row"><td colspan="4" role="cell" class="text-center text-muted" style="padding:18px;">Loading messages&hellip;</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="panel-footer gl-dt-footer">
                    <span id="gl-page-info" class="text-muted" style="font-size:12px;">Page 1</span>
                    <div style="display:inline-flex;align-items:center;gap:8px;flex-wrap:wrap;">
                        @php
                            $knownLimits = [25, 50, 100, 250];
                            $limOptions = $knownLimits;
                            if (! in_array((int) $defaultLimit, $limOptions, true)) {
                                $limOptions[] = (int) $defaultLimit;
                                sort($limOptions);
                            }
                        @endphp
                        <select id="gl-limit" class="form-control input-sm" style="height:26px;padding:2px 6px;font-size:11px;width:auto;" aria-label="Rows per page">
                            @foreach ($limOptions as $lim)
                                <option value="{{ $lim }}" {{ (int) $defaultLimit === (int) $lim ? 'selected' : '' }}>{{ $lim }} rows</option>
                            @endforeach
                        </select>
                        <div class="btn-group btn-group-xs">
                            <button type="button" id="gl-prev-btn" class="btn btn-default" disabled>Newer</button>
                            <button type="button" id="gl-next-btn" class="btn btn-default" disabled>Older</button>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</div>

{{-- Collapsible Device Info & Related Context (nothing lost from the old More menu) --}}
<details class="gl-dt-details">
    <summary>
        <span>
            Device info &amp; related tools
            @if (empty($candidates))
                <span class="label label-danger" style="margin-left:6px;">Name missing</span>
            @elseif (! empty($suppressedAliases))
                <span class="label label-warning" style="margin-left:6px;">Name skipped: {{ implode(', ', $suppressedAliases) }}</span>
            @endif
        </span>
        <span class="text-muted" aria-hidden="true">&#9662;</span>
    </summary>
    <div class="gl-dt-details-body">
        <div>
            <strong>Matched source field:</strong> <code>{{ $sourceField }}</code> ({{ $matchMethod }}, {{ $matchConf }}) &middot;
            @if (! empty($candidates))
                <code>{{ implode(', ', array_slice($candidates, 0, 5)) }}{{ count($candidates) > 5 ? '…' : '' }}</code>
            @else
                <span class="label label-danger">Unresolved</span>
            @endif
            &nbsp;
            <span class="label {{ $isReadWrite ? 'label-warning' : 'label-info' }}">{{ $isReadWrite ? 'Read-Write' : 'Read-Only' }}</span>
            @if (! empty($suppressedAliases))
                <div class="text-muted" style="margin-top:4px;">Skipped shared identifiers to avoid mixing logs from other devices: <code>{{ implode(', ', $suppressedAliases) }}</code></div>
            @endif
            @if (! empty($isAdmin))
                <div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap;">
                    <a href="{{ route('graylog_plugin.identity', ['q' => $device->hostname]) }}" class="btn btn-default btn-xs">Edit Mapping</a>
                    @if ($isReadWrite)
                        <a href="{{ route('graylog_plugin.health') }}#gl-streams-panel" class="btn btn-warning btn-xs">Manage Stream Rules</a>
                    @endif
                </div>
            @endif
        </div>
        @if (! empty($pluginLinks) || ! empty($neighbors))
            <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
                <span class="text-muted">Related:</span>
                @foreach (($pluginLinks ?? []) as $pl)
                    <a href="{{ $pl['url'] }}" class="btn btn-default btn-xs" title="{{ $pl['description'] }}">
                        <i class="fa {{ $pl['icon'] }}" aria-hidden="true"></i> {{ $pl['label'] }}
                    </a>
                @endforeach
                @foreach (array_slice($neighbors ?? [], 0, 8) as $nb)
                    <a href="{{ route('device.graylog7', ['device' => $nb['device_id'], 'range' => $defaultRange]) }}"
                       class="btn btn-default btn-xs" title="Inspect Graylog logs on neighbor {{ $nb['hostname'] }}">
                        <i class="fa fa-sitemap" aria-hidden="true"></i> {{ $nb['hostname'] }}
                    </a>
                @endforeach
            </div>
        @endif
    </div>
</details>
