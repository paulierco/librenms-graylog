@extends('layouts.librenmsv1')

@section('title', 'Graylog — Fleet Overview')

@section('content')
@include('graylog_plugin::hooks.styles')
@php
    $errorsAvailable = $errorsAvailable ?? true;
    $auditState = (string) ($auditStatus ?? 'ok');
    $auditDown = $auditState === 'graylog_unavailable';
    $totalDevices = (int) ($totals['authorized_devices'] ?? count($topDevices) + count($silentDevices) + count($unknownDevices));
    $invMode = $inventoryMeta['mode'] ?? 'live';
    $invAge = $inventoryMeta['age_seconds'] ?? null;
    $deviceTabEnabled = (bool) \LibreNMS\Plugins\Graylog\Services\SettingsStore::cfg('graylog_plugin.device_tab', true);
    $evCatalog = \LibreNMS\Plugins\Graylog\Services\EventNormalizer::catalog();

    $rangeLabels = [900 => 'Last 15 minutes', 3600 => 'Last hour', 21600 => 'Last 6 hours', 86400 => 'Last 24 hours', 604800 => 'Last 7 days'];
    $rangeHuman = $rangeLabels[$range] ?? ('Last '.max(1, (int) round($range / 60)).' min');

    // Every authorized device is counted EXACTLY once so legend segments always sum to $totalDevices.
    $countLogging = count($topDevices);
    $countUpSilent = 0;
    $countDown = 0;
    $countName = 0;
    $countNotChecked = 0;

    $attentionRows = [];
    foreach ($silentDevices as $sItem) {
        $sDev = $sItem['device'];
        $isUp = ! empty($sItem['reachable']);
        $loc = trim((string) ($sItem['location_name'] ?? ''));
        $metaLine = trim(($sDev->os ?? '').($loc !== '' ? ', '.$loc : ''), ', ');
        $lastLogText = rtrim((string) ($sItem['last_log_label'] ?? 'Last log: unknown.'), '.').'.';
        $hasLastLog = ($sItem['last_active_ts'] ?? null) !== null;
        if ($isUp) {
            $countUpSilent++;
            $attentionRows[] = [
                'category' => 'silent',
                'hostname' => (string) $sDev->hostname,
                'device_id' => (int) $sDev->device_id,
                'meta' => $metaLine,
                'problem' => $hasLastLog ? 'Stopped logging' : 'No logs',
                'detail' => $lastLogText.' LibreNMS can reach it, but Graylog has no logs from it in this window.',
                'action' => 'setup',
                'remediation' => (string) ($sItem['remediation'] ?? ''),
                'badge_class' => 'label-danger',
            ];
        } else {
            $countDown++;
            $attentionRows[] = [
                'category' => 'down',
                'hostname' => (string) $sDev->hostname,
                'device_id' => (int) $sDev->device_id,
                'meta' => $metaLine,
                'problem' => 'Device is down',
                'detail' => 'No logs expected until it is back. '.$lastLogText,
                'action' => 'open',
                'remediation' => '',
                'badge_class' => 'label-default',
            ];
        }
    }

    foreach ($unknownDevices as $uItem) {
        $uDev = $uItem['device'];
        $uState = (string) ($uItem['audit_state'] ?? 'unknown');
        $loc = trim((string) ($uItem['location_name'] ?? ''));
        $metaLine = trim(($uDev->os ?? '').($loc !== '' ? ', '.$loc : ''), ', ');
        if ($uState === 'mapping_ambiguous' || $uState === 'mapping_missing') {
            $countName++;
            $suppressedList = is_array($uItem['suppressed_aliases'] ?? null) ? $uItem['suppressed_aliases'] : [];
            $detail = $uState === 'mapping_ambiguous'
                ? 'Shared name skipped'.($suppressedList !== [] ? ' ('.implode(', ', $suppressedList).')' : '').', so its logs may be hidden.'
                : 'No usable name found to match this device in Graylog.';
            $attentionRows[] = [
                'category' => 'name',
                'hostname' => (string) $uDev->hostname,
                'device_id' => (int) $uDev->device_id,
                'meta' => $metaLine,
                'problem' => $uState === 'mapping_ambiguous' ? 'Name used twice' : 'Name missing',
                'detail' => $detail,
                'action' => 'identity',
                'remediation' => '',
                'badge_class' => 'label-warning',
            ];
        } else {
            $countNotChecked++;
            $reason = $uState === 'other_server'
                ? 'Monitored by another Graylog server.'
                : ($uState === 'graylog_unavailable'
                    ? 'Graylog could not be reached.'
                    : 'This device was not checked in this run.');
            $attentionRows[] = [
                'category' => 'not_checked',
                'hostname' => (string) $uDev->hostname,
                'device_id' => (int) $uDev->device_id,
                'meta' => $metaLine,
                'problem' => 'Not checked',
                'detail' => $reason,
                'action' => 'open',
                'remediation' => '',
                'badge_class' => 'label-info',
            ];
        }
    }

    $attentionCount = $countUpSilent + $countName + $countDown;
    $sumCheck = $countLogging + $countUpSilent + $countName + $countDown + $countNotChecked;

    $devWord = $totalDevices === 1 ? 'device' : 'devices';
    $needVerb = $attentionCount === 1 ? 'needs' : 'need';
    if ($auditDown) {
        $headline = 'Graylog could not be reached — device status is unknown.';
        $subline = $rangeHuman.'. Devices are not marked as silent during an outage.';
    } elseif ($totalDevices === 0) {
        $headline = 'No devices in your view.';
        $subline = $rangeHuman.'.';
    } elseif ($countNotChecked > 0 || $auditState === 'incomplete_results') {
        if ($attentionCount > 0) {
            $headline = "{$attentionCount} of {$totalDevices} {$devWord} {$needVerb} attention ({$countNotChecked} not checked)";
        } else {
            $headline = "{$countNotChecked} of {$totalDevices} {$devWord} could not be checked";
        }
        $subline = number_format($countLogging).' logging normally. '.$rangeHuman.'.';
    } elseif ($attentionCount === 0) {
        $headline = $totalDevices === 1
            ? 'The only device is sending logs'
            : "All {$totalDevices} devices are sending logs";
        $subline = $rangeHuman.'.';
    } else {
        $headline = "{$attentionCount} of {$totalDevices} {$devWord} {$needVerb} attention";
        $subline = number_format($countLogging).' '.($countLogging === 1 ? 'device is' : 'devices are').' sending logs normally. '.$rangeHuman.'.';
    }

    $pct = static fn (int $n): float => $totalDevices > 0 ? round(($n / $totalDevices) * 100, 2) : 0.0;
    $msgSummary = number_format((int) ($totals['total_messages'] ?? 0)).' messages, '
        .($errorsAvailable ? number_format((int) ($totals['total_errors'] ?? 0)).' errors' : 'errors unavailable');
@endphp
<div class="container-fluid gl-wrap">
    @include('graylog_plugin::partials.nav', ['active' => 'overview'])

    @if (! $configured)
        <div class="gl-empty">
            <div class="gl-empty-icon"><i class="fa fa-plug" aria-hidden="true"></i></div>
            <div>
                <div class="gl-empty-title">Graylog isn't connected yet</div>
                <div class="gl-empty-body">Add the Graylog URL and API token to see which devices are logging.{{ $isAdmin ? '' : ' Ask a LibreNMS administrator to set it up.' }}</div>
                @if ($isAdmin)
                    <div class="gl-empty-action"><a href="{{ route('graylog_plugin.settings') }}" class="btn btn-default btn-xs"><i class="fa fa-cog" aria-hidden="true"></i> Open Settings</a></div>
                @endif
            </div>
        </div>
    @else
        {{-- 1. Status headline, time range, sync badge & Refresh --}}
        <div class="gl-status-hero">
            <div>
                <h1 class="gl-status-title">{{ $headline }}</h1>
                <p class="gl-status-sub">
                    {{ $subline }}
                    @if ($invMode === 'cached')
                        &nbsp;·&nbsp; <span class="label label-success" title="Synced at {{ $inventoryMeta['synced_at_iso'] ?? '' }}"><span class="gl-dot" aria-hidden="true"></span>Synced{{ $invAge !== null ? ' '.max(0, (int) floor($invAge / 60)).'m ago' : '' }}</span>
                    @endif
                </p>
            </div>
            <div class="gl-range-bar">
                <div class="btn-group btn-group-sm" role="group" aria-label="Time range">
                    @foreach ([900 => '15m', 3600 => 'Last hour', 21600 => '6h', 86400 => '24h', 604800 => '7d'] as $sec => $label)
                        <a href="{{ route('graylog_plugin.overview', ['range' => $sec]) }}"
                           class="btn {{ $range === $sec ? 'btn-primary' : 'btn-default' }}"
                           {!! $range === $sec ? 'aria-current="true"' : '' !!}>{{ $label }}</a>
                    @endforeach
                </div>
                <a href="{{ route('graylog_plugin.overview', ['range' => $range, 'refresh' => '1']) }}"
                   class="btn btn-default btn-sm">
                    <i class="fa fa-refresh" aria-hidden="true"></i> Refresh
                </a>
            </div>
        </div>

        @if (! empty($errors))
            <div class="alert alert-warning" role="alert">
                @foreach ($errors as $err)
                    <div>{{ $err }}</div>
                @endforeach
            </div>
        @endif

        @if (! empty($inventoryMeta['truncated']) && empty($inventoryMeta['complete']))
            <div class="alert alert-info" role="status">
                <strong>Large fleet:</strong> Graylog hit its per-request bucket limit, so some devices were not checked.
                @if ($isAdmin)
                    Schedule <code>php artisan graylog:sync-inventory --range={{ $range }}</code> every 5–10 minutes for complete fleet checks.
                @endif
            </div>
        @endif

        {{-- 2. Single coloured bar + legend (each device counted once; sums to total) --}}
        @if ($totalDevices > 0)
            <div class="gl-comp-bar" role="img" aria-label="{{ $countLogging }} logging, {{ $countUpSilent }} up but silent, {{ $countName }} name not clear, {{ $countDown }} down, {{ $countNotChecked }} not checked (total {{ $sumCheck }})">
                @if ($countLogging > 0)<div class="gl-comp-seg is-log" style="width:{{ $pct($countLogging) }}%;" title="Logging: {{ $countLogging }}"></div>@endif
                @if ($countUpSilent > 0)<div class="gl-comp-seg is-silent" style="width:{{ $pct($countUpSilent) }}%;" title="Up, but silent: {{ $countUpSilent }}"></div>@endif
                @if ($countName > 0)<div class="gl-comp-seg is-name" style="width:{{ $pct($countName) }}%;" title="Name not clear: {{ $countName }}"></div>@endif
                @if ($countDown > 0)<div class="gl-comp-seg is-down" style="width:{{ $pct($countDown) }}%;" title="Down: {{ $countDown }}"></div>@endif
                @if ($countNotChecked > 0)<div class="gl-comp-seg is-unk" style="width:{{ $pct($countNotChecked) }}%;" title="Not checked: {{ $countNotChecked }}"></div>@endif
            </div>
            <div class="gl-comp-legend">
                <span class="gl-leg-item"><span class="gl-leg-swatch is-log" aria-hidden="true"></span><strong>{{ number_format($countLogging) }}</strong> logging</span>
                <span class="gl-leg-item"><span class="gl-leg-swatch is-silent" aria-hidden="true"></span><strong>{{ number_format($countUpSilent) }}</strong> up, but silent</span>
                <span class="gl-leg-item"><span class="gl-leg-swatch is-name" aria-hidden="true"></span><strong>{{ number_format($countName) }}</strong> name not clear</span>
                <span class="gl-leg-item"><span class="gl-leg-swatch is-down" aria-hidden="true"></span><strong>{{ number_format($countDown) }}</strong> down</span>
                @if ($countNotChecked > 0)
                    <span class="gl-leg-item"><span class="gl-leg-swatch is-unk" aria-hidden="true"></span><strong>{{ number_format($countNotChecked) }}</strong> not checked</span>
                @endif
                <span class="text-muted" style="margin-left:auto;font-size:12px;">{{ $msgSummary }}</span>
            </div>
        @endif

        {{-- 3. Main grid: Needs attention (left) | Most messages & New or unusual messages (right) --}}
        <div class="row">
            <div class="col-md-7">
                <div class="panel panel-default" id="gl-attention-panel">
                    <div class="panel-heading">
                        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;">
                            <strong>Needs attention</strong>
                            <div class="btn-group btn-group-xs" role="group" aria-label="Filter devices needing attention">
                                <button type="button" class="btn btn-primary gl-att-filter" data-filter="all" aria-pressed="true">All {{ count($attentionRows) }}</button>
                                <button type="button" class="btn btn-default gl-att-filter" data-filter="silent" aria-pressed="false">Silent {{ $countUpSilent }}</button>
                                <button type="button" class="btn btn-default gl-att-filter" data-filter="name" aria-pressed="false">Name {{ $countName }}</button>
                                <button type="button" class="btn btn-default gl-att-filter" data-filter="down" aria-pressed="false">Down {{ $countDown }}</button>
                                @if ($countNotChecked > 0)
                                    <button type="button" class="btn btn-default gl-att-filter" data-filter="not_checked" aria-pressed="false">Not checked {{ $countNotChecked }}</button>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="table-responsive gl-stack-wrap">
                        <table class="table table-condensed table-hover gl-stripes gl-stack-table" id="gl-attention-table" role="table">
                            <thead role="rowgroup">
                                <tr role="row">
                                    <th role="columnheader">Device</th>
                                    <th role="columnheader">Problem</th>
                                    <th role="columnheader">What to do</th>
                                </tr>
                            </thead>
                            <tbody role="rowgroup">
                                @forelse ($attentionRows as $idx => $row)
                                    @php
                                        $devUrl = $deviceTabEnabled
                                            ? route('device.graylog7', ['device' => $row['device_id']])
                                            : url('/device/'.$row['device_id']);
                                        $setupId = 'gl-setup-'.$idx;
                                    @endphp
                                    <tr class="gl-att-row" data-cat="{{ $row['category'] }}" role="row">
                                        <td role="cell">
                                            <a href="{{ $devUrl }}"><strong>{{ $row['hostname'] }}</strong></a>
                                            @if ($row['meta'] !== '')
                                                <div class="text-muted" style="font-size:11px;">{{ $row['meta'] }}</div>
                                            @endif
                                        </td>
                                        <td role="cell">
                                            <span class="label {{ $row['badge_class'] }}">{{ $row['problem'] }}</span>
                                            <div class="text-muted" style="font-size:11px;margin-top:3px;">{{ $row['detail'] }}</div>
                                            @if ($row['action'] === 'setup' && $row['remediation'] !== '')
                                                <div class="gl-setup-box" id="{{ $setupId }}" hidden>
                                                    <code>{{ $row['remediation'] }}</code>
                                                    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;">
                                                        @if (str_contains($row['remediation'], '<GRAYLOG_IP>'))
                                                            <span class="text-muted" style="font-size:11px;">Replace <code>&lt;GRAYLOG_IP&gt;</code> with your Graylog address</span>
                                                        @endif
                                                        <button type="button" class="btn btn-default btn-xs gl-copy-btn" data-copy-text="{{ $row['remediation'] }}">Copy</button>
                                                    </div>
                                                </div>
                                            @endif
                                        </td>
                                        <td role="cell" style="white-space:nowrap;">
                                            @if ($row['action'] === 'setup' && $row['remediation'] !== '')
                                                <button type="button" class="btn btn-default btn-xs gl-setup-toggle" aria-expanded="false" aria-controls="{{ $setupId }}">Show syslog setup</button>
                                            @elseif ($row['action'] === 'identity')
                                                @if ($isAdmin)
                                                    <a href="{{ route('graylog_plugin.identity', ['q' => $row['hostname']]) }}" class="btn btn-default btn-xs">Choose a name</a>
                                                @else
                                                    <span class="text-muted" style="font-size:11px;">Ask an admin</span>
                                                @endif
                                            @else
                                                <a href="{{ $devUrl }}" class="btn btn-default btn-xs">Open device</a>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr role="row">
                                        <td colspan="3" role="cell" class="text-center text-muted" style="padding:16px;">
                                            @if ($auditDown)
                                                Graylog could not be reached. No devices are listed as silent.
                                            @elseif ($totalDevices === 0)
                                                No devices in your view.
                                            @else
                                                Nothing needs attention in this window.
                                            @endif
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="panel-footer" id="gl-attention-pager" style="display:none;"></div>
                </div>
            </div>

            <div class="col-md-5">
                {{-- Most messages --}}
                <div class="panel panel-default" id="gl-top-panel">
                    <div class="panel-heading"><strong>Most messages</strong></div>
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover gl-stripes" id="gl-top-table">
                            <thead>
                                <tr>
                                    <th>Device</th>
                                    <th class="text-right">Messages</th>
                                    <th class="text-right">Errors</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($topDevices as $item)
                                    @php
                                        $dev = $item['device'];
                                        $devUrl = $deviceTabEnabled
                                            ? route('device.graylog7', ['device' => $dev->device_id])
                                            : url('/device/'.$dev->device_id);
                                    @endphp
                                    <tr class="gl-page-row">
                                        <td><a href="{{ $devUrl }}">{{ $dev->hostname }}</a></td>
                                        <td class="text-right">{{ number_format((int) $item['messages']) }}</td>
                                        <td class="text-right">
                                            @if (! $errorsAvailable)
                                                <span class="text-muted" title="Error counts unavailable">&mdash;</span>
                                            @elseif ($item['errors'] > 0)
                                                <span class="label label-danger">{{ number_format((int) $item['errors']) }}</span>
                                            @else
                                                <span class="text-muted">0</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="3" class="text-muted text-center">No device logs in this window.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="panel-footer" id="gl-top-pager" style="display:none;"></div>
                </div>

                {{-- New or unusual messages --}}
                <div class="panel panel-default" id="gl-anom-panel">
                    <div class="panel-heading"><strong>New or unusual messages</strong></div>
                    <div class="table-responsive gl-stack-wrap">
                        <table class="table table-condensed table-hover gl-stripes gl-stack-table" id="gl-anom-table" role="table">
                            <thead role="rowgroup">
                                <tr role="row">
                                    <th role="columnheader">Message</th>
                                    <th role="columnheader" class="text-right">Why</th>
                                </tr>
                            </thead>
                            <tbody role="rowgroup">
                                @forelse ($anomalies as $an)
                                    @php
                                        $anCount = (int) ($an['count'] ?? 0);
                                        $anSources = (int) ($an['affected_sources'] ?? 0);
                                        $anText = (string) ($an['template'] ?? '');
                                    @endphp
                                    <tr class="gl-page-row" role="row">
                                        <td role="cell" style="font-size:12px;word-break:break-word;">
                                            @if (! empty($an['normalized_event']))
                                                @php
                                                    $evCode = (string) $an['normalized_event'];
                                                    $evLabel = (string) ($evCatalog[$evCode]['label'] ?? $evCode);
                                                @endphp
                                                <span class="gl-ev-tag" title="{{ $evCode }}">{{ $evLabel }}</span>
                                            @endif
                                            <div class="gl-msg-cell">{{ \Illuminate\Support\Str::limit($anText, 120) }}</div>
                                            <div class="text-muted" style="font-size:11px;">{{ number_format($anCount) }} times on {{ number_format($anSources) }} {{ $anSources === 1 ? 'device' : 'devices' }}</div>
                                        </td>
                                        <td role="cell" class="text-right" style="white-space:nowrap;">
                                            @if (! empty($an['is_new']))
                                                <span class="label label-info">New today</span>
                                            @elseif (($an['change_pct'] ?? null) !== null && $an['change_pct'] >= 100)
                                                @php $mult = max(2, (int) round(1 + ($an['change_pct'] / 100))); @endphp
                                                <span class="label label-danger">{{ $mult }}x more</span>
                                            @elseif ($anSources >= 2)
                                                <span class="label label-warning">Multi-device</span>
                                            @else
                                                <span class="label label-default">Recurring</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="2" class="text-muted text-center">No new or unusual messages in this window.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="panel-footer" id="gl-anom-pager" style="display:none;"></div>
                </div>
            </div>
        </div>

        {{-- 6. Bottom expandable links to the rest --}}
        <div class="gl-more-links">
            @if (! empty($canViewGlobal))
                <details class="gl-more-panel">
                    <summary>
                        <span>{{ number_format(count($shadowSources)) }} {{ count($shadowSources) === 1 ? 'source' : 'sources' }} not in LibreNMS</span>
                        <span class="text-muted" aria-hidden="true">&#9662;</span>
                    </summary>
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover gl-stripes" id="gl-shadow-table">
                            <thead>
                                <tr>
                                    <th>Graylog source</th>
                                    <th class="text-right">Messages</th>
                                    <th class="text-right">Errors</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($shadowSources as $sh)
                                    <tr class="gl-page-row">
                                        <td><code>{{ $sh['source'] }}</code></td>
                                        <td class="text-right">{{ number_format((int) $sh['messages']) }}</td>
                                        <td class="text-right">{{ $errorsAvailable ? number_format((int) $sh['errors']) : '—' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="3" class="text-muted text-center">No unmatched Graylog sources.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="panel-footer" id="gl-shadow-pager" style="display:none;"></div>
                </details>
            @endif

            <details class="gl-more-panel">
                <summary>
                    <span>Coverage by location ({{ number_format(count($locationCoverage)) }})</span>
                    <span class="text-muted" aria-hidden="true">&#9662;</span>
                </summary>
                <div class="table-responsive">
                    <table class="table table-condensed table-hover gl-stripes" id="gl-loc-table">
                        <thead>
                            <tr>
                                <th>Location</th>
                                <th class="text-right">Logging</th>
                                <th class="text-right">Up, silent</th>
                                <th class="text-right">Coverage</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($locationCoverage as $lc)
                                <tr class="gl-page-row">
                                    <td>{{ $lc['location'] }}</td>
                                    <td class="text-right">{{ $lc['logging'] }} / {{ $lc['total'] }}</td>
                                    <td class="text-right">
                                        @if ($lc['reachable_silent'] > 0)
                                            <span class="label label-danger">{{ $lc['reachable_silent'] }}</span>
                                        @else
                                            <span class="text-muted">0</span>
                                        @endif
                                    </td>
                                    <td class="text-right">
                                        <span class="label {{ $lc['coverage_pct'] >= 90 ? 'label-success' : ($lc['coverage_pct'] >= 50 ? 'label-warning' : 'label-danger') }}">
                                            {{ $lc['coverage_pct'] }}%
                                        </span>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-muted text-center">No location data available.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="panel-footer" id="gl-loc-pager" style="display:none;"></div>
            </details>

            <details class="gl-more-panel">
                <summary>
                    <span>{{ number_format(count($events)) }} recent Graylog {{ count($events) === 1 ? 'alert' : 'alerts' }}</span>
                    <span class="text-muted" aria-hidden="true">&#9662;</span>
                </summary>
                <div class="table-responsive">
                    <table class="table table-condensed table-hover gl-stripes" id="gl-events-table">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Message</th>
                                <th>Type</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($events as $evWrap)
                                @php
                                    $ev = is_array($evWrap['event'] ?? null) ? $evWrap['event'] : $evWrap;
                                    $isAlert = ! empty($evWrap['alert']);
                                @endphp
                                <tr class="gl-page-row">
                                    @php $evTs = (string) ($ev['timestamp'] ?? ''); @endphp
                                    <td class="gl-local-ts" data-utc="{{ $evTs }}" title="{{ $evTs }}" style="white-space:nowrap;font-size:11px;">{{ $evTs }}</td>
                                    <td>{{ $ev['message'] ?? '' }}</td>
                                    <td><span class="label {{ $isAlert ? 'label-danger' : 'label-info' }}">{{ $isAlert ? 'Alert' : 'Event' }}</span></td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-muted text-center">No Graylog alerts in this window.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="panel-footer" id="gl-events-pager" style="display:none;"></div>
            </details>
        </div>
    @endif
</div>

<script>
(function () {
    function pad2(n) { return (n < 10 ? '0' : '') + n; }
    function formatTs(iso) {
        if (!iso) return '';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return String(iso);
        return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate())
            + ' ' + pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds());
    }
    document.querySelectorAll('.gl-local-ts').forEach(function (el) {
        var utc = el.getAttribute('data-utc') || '';
        if (utc) {
            el.setAttribute('title', utc);
            el.textContent = formatTs(utc);
        }
    });

    function copyText(text, btn) {
        function done(ok) {
            var old = btn.textContent;
            btn.textContent = ok ? '✓ Copied' : 'Copy failed';
            setTimeout(function () { btn.textContent = old; }, 1500);
        }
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
                done(true);
            } catch (e) {
                done(false);
            }
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { done(true); }).catch(fallback);
        } else {
            fallback();
        }
    }

    // Event delegation for "Show syslog setup" and "Copy" buttons
    var attTable = document.getElementById('gl-attention-table');
    if (attTable) {
        attTable.addEventListener('click', function (ev) {
            var tgl = ev.target.closest('.gl-setup-toggle');
            if (tgl) {
                var boxId = tgl.getAttribute('aria-controls');
                var box = boxId ? document.getElementById(boxId) : null;
                if (box) {
                    var open = box.hasAttribute('hidden');
                    if (open) {
                        box.removeAttribute('hidden');
                        tgl.setAttribute('aria-expanded', 'true');
                        tgl.textContent = 'Hide syslog setup';
                    } else {
                        box.setAttribute('hidden', '');
                        tgl.setAttribute('aria-expanded', 'false');
                        tgl.textContent = 'Show syslog setup';
                    }
                }
                return;
            }
            var cp = ev.target.closest('.gl-copy-btn');
            if (cp) {
                copyText(cp.getAttribute('data-copy-text') || '', cp);
            }
        });
    }

    // Reusable client-side pagination with "Show all" + page controls
    function attachPager(tableId, pagerId, rowSelector, initialSize, pagedSize) {
        var table = document.getElementById(tableId);
        var pager = document.getElementById(pagerId);
        if (!table || !pager) return null;

        var filterFn = function () { return true; };
        var showAll = false;
        var page = 1;

        function render() {
            var allRows = Array.prototype.slice.call(table.querySelectorAll('tbody > ' + rowSelector));
            var matched = allRows.filter(filterFn);
            var total = matched.length;
            var size = showAll ? pagedSize : initialSize;
            var totalPages = Math.max(1, Math.ceil(total / size));
            if (page > totalPages) page = totalPages;
            var start = (page - 1) * size;
            var end = start + size;

            allRows.forEach(function (r) { r.style.display = 'none'; });
            matched.forEach(function (r, idx) {
                r.style.display = (idx >= start && idx < end) ? '' : 'none';
            });

            if (total <= initialSize && !showAll) {
                pager.style.display = 'none';
                pager.innerHTML = '';
                return;
            }

            pager.style.display = '';
            var shownFrom = total === 0 ? 0 : start + 1;
            var shownTo = Math.min(end, total);
            var wrap = document.createElement('div');
            wrap.className = 'gl-pager';

            var info = document.createElement('span');
            info.textContent = 'Showing ' + shownFrom + '–' + shownTo + ' of ' + total;
            wrap.appendChild(info);

            var controls = document.createElement('div');
            controls.style.display = 'inline-flex';
            controls.style.gap = '6px';
            controls.style.alignItems = 'center';

            if (!showAll) {
                var allBtn = document.createElement('button');
                allBtn.type = 'button';
                allBtn.className = 'btn btn-default btn-xs';
                allBtn.textContent = 'Show all ' + total;
                allBtn.addEventListener('click', function () {
                    showAll = true;
                    page = 1;
                    render();
                });
                controls.appendChild(allBtn);
            } else {
                var prevBtn = document.createElement('button');
                prevBtn.type = 'button';
                prevBtn.className = 'btn btn-default btn-xs';
                prevBtn.textContent = 'Prev';
                prevBtn.disabled = page <= 1;
                prevBtn.addEventListener('click', function () { if (page > 1) { page--; render(); } });

                var pgLbl = document.createElement('span');
                pgLbl.textContent = 'Page ' + page + ' / ' + totalPages;

                var nextBtn = document.createElement('button');
                nextBtn.type = 'button';
                nextBtn.className = 'btn btn-default btn-xs';
                nextBtn.textContent = 'Next';
                nextBtn.disabled = page >= totalPages;
                nextBtn.addEventListener('click', function () { if (page < totalPages) { page++; render(); } });

                var lessBtn = document.createElement('button');
                lessBtn.type = 'button';
                lessBtn.className = 'btn btn-default btn-xs';
                lessBtn.textContent = 'Show less';
                lessBtn.addEventListener('click', function () { showAll = false; page = 1; render(); });

                controls.appendChild(prevBtn);
                controls.appendChild(pgLbl);
                controls.appendChild(nextBtn);
                controls.appendChild(lessBtn);
            }

            wrap.appendChild(controls);
            pager.innerHTML = '';
            pager.appendChild(wrap);
        }

        render();
        return {
            setFilter: function (fn) { filterFn = fn; page = 1; render(); }
        };
    }

    var attPager = attachPager('gl-attention-table', 'gl-attention-pager', 'tr.gl-att-row', 10, 25);
    attachPager('gl-top-table', 'gl-top-pager', 'tr.gl-page-row', 10, 25);
    attachPager('gl-anom-table', 'gl-anom-pager', 'tr.gl-page-row', 10, 25);
    attachPager('gl-shadow-table', 'gl-shadow-pager', 'tr.gl-page-row', 10, 25);
    attachPager('gl-loc-table', 'gl-loc-pager', 'tr.gl-page-row', 10, 25);
    attachPager('gl-events-table', 'gl-events-pager', 'tr.gl-page-row', 10, 25);

    document.querySelectorAll('.gl-att-filter').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var want = btn.getAttribute('data-filter') || 'all';
            document.querySelectorAll('.gl-att-filter').forEach(function (b) {
                var active = b === btn;
                b.className = 'btn ' + (active ? 'btn-primary' : 'btn-default') + ' gl-att-filter';
                b.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            if (attPager) {
                attPager.setFilter(function (r) {
                    return want === 'all' || r.getAttribute('data-cat') === want;
                });
            }
        });
    });
})();
</script>
@endsection
