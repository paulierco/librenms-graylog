@extends('layouts.librenmsv1')

@section('title', 'Graylog 7 — Fleet Overview')

@section('content')
<div class="container-fluid">
    <div class="row" style="margin-bottom: 12px;">
        <div class="col-md-6">
            <h3 style="margin-top: 6px;">
                <i class="fa fa-file-text-o" aria-hidden="true"></i> Graylog 7 — Fleet Overview
                @if ($isReadWrite)
                    <span class="label label-warning" style="font-size: 11px; vertical-align: middle;">Read-Write</span>
                @else
                    <span class="label label-info" style="font-size: 11px; vertical-align: middle;">Read-Only</span>
                @endif
                @php
                    $invMode = $inventoryMeta['mode'] ?? 'live';
                    $invAge = $inventoryMeta['age_seconds'] ?? null;
                    $invTruncated = ! empty($inventoryMeta['truncated']);
                @endphp
                @if ($configured && $invMode === 'cached')
                    <span class="label label-success" style="font-size: 11px; vertical-align: middle;" title="Synced at {{ $inventoryMeta['synced_at_iso'] ?? '' }}">
                        Cached Inventory{{ $invAge !== null ? ' · '.max(0, (int) floor($invAge / 60)).'m ago' : '' }}
                    </span>
                @endif
            </h3>
        </div>
        <div class="col-md-6 text-right" style="padding-top: 6px;">
            <div class="btn-group btn-group-sm" role="group" aria-label="Time window">
                @foreach ([900 => '15m', 3600 => '1h', 21600 => '6h', 86400 => '24h', 604800 => '7d'] as $sec => $label)
                    <a href="{{ route('graylog_plugin.overview', ['range' => $sec]) }}"
                       class="btn {{ $range === $sec ? 'btn-primary' : 'btn-default' }}">{{ $label }}</a>
                @endforeach
            </div>
            <a href="{{ route('graylog_plugin.explorer') }}" class="btn btn-primary btn-sm" style="margin-left: 6px;">
                <i class="fa fa-search" aria-hidden="true"></i> Log Explorer
            </a>
            @if (! empty($canViewGlobal))
                <a href="{{ route('graylog_plugin.health') }}" class="btn btn-default btn-sm" style="margin-left: 4px;" title="Graylog Infrastructure Health">
                    <i class="fa fa-heartbeat" aria-hidden="true"></i> Health
                </a>
            @endif
            @if ($isAdmin)
                <a href="{{ route('graylog_plugin.identity') }}" class="btn btn-default btn-sm" style="margin-left: 4px;" title="Device Source Identity Mapping">
                    <i class="fa fa-id-card-o" aria-hidden="true"></i> Identity
                </a>
            @endif
            <a href="{{ route('graylog_plugin.overview', ['range' => $range, 'refresh' => '1']) }}"
               class="btn btn-default btn-sm" style="margin-left: 4px;">
                <i class="fa fa-refresh" aria-hidden="true"></i> Refresh
            </a>
            @if ($publicUrl !== '')
                <a href="{{ $publicUrl }}" target="_blank" rel="noopener noreferrer"
                   class="btn btn-default btn-sm" style="margin-left: 4px;">
                    Open Graylog <i class="fa fa-external-link" aria-hidden="true"></i>
                </a>
            @endif
            @if ($isAdmin)
                <a href="{{ route('graylog_plugin.settings') }}" class="btn btn-default btn-sm" style="margin-left: 4px;">
                    <i class="fa fa-cog" aria-hidden="true"></i> Settings
                </a>
            @endif
        </div>
    </div>

    @if (! $configured)
        <div class="alert alert-warning">
            <strong>Graylog 7 plugin is not configured yet.</strong>
            @if ($isAdmin)
                <a href="{{ route('graylog_plugin.settings') }}" class="alert-link">Open Settings</a> to enter your Graylog 7 URL, API token, and access mode.
            @else
                Ask a LibreNMS administrator to configure the Graylog 7 plugin.
            @endif
        </div>
    @else
        @if (! empty($errors))
            <div class="alert alert-warning">
                @foreach ($errors as $err)
                    <div>{{ $err }}</div>
                @endforeach
            </div>
        @endif

        @if (! empty($inventoryMeta['truncated']))
            <div class="alert alert-info">
                <strong>Large-fleet notice:</strong> Graylog returned the maximum per-request bucket cap for this window, so some low-volume or shadow sources may be omitted in live mode.
                @if ($isAdmin)
                    Schedule <code>php artisan graylog:sync-inventory --range={{ $range }}</code> via cron (e.g. every 5–10 minutes) for fast, exhaustive fleet audits across 1,000–10,000+ devices.
                @endif
            </div>
        @endif

        <div id="gl-fleet-feedback" class="alert" style="display: none;"></div>

        {{-- KPI Summary Strip --}}
        <div class="row" style="margin-bottom: 14px;">
            <div class="col-xs-6 col-sm-4 col-md-2">
                <div class="panel panel-default text-center" style="margin-bottom: 8px;">
                    <div class="panel-body" style="padding: 10px;">
                        <div class="text-muted" style="font-size: 11px;">Authorized Devices</div>
                        <div style="font-size: 22px; font-weight: 600;">{{ number_format($totals['authorized_devices']) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-xs-6 col-sm-4 col-md-2">
                <div class="panel panel-default text-center" style="margin-bottom: 8px;">
                    <div class="panel-body" style="padding: 10px;">
                        <div class="text-muted" style="font-size: 11px;">Actively Logging</div>
                        <div class="text-success" style="font-size: 22px; font-weight: 600;">{{ number_format($totals['active_logging_devices']) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-xs-6 col-sm-4 col-md-2">
                <div class="panel panel-default text-center" style="margin-bottom: 8px;">
                    <div class="panel-body" style="padding: 10px;">
                        <div class="text-muted" style="font-size: 11px;">Silent Devices</div>
                        @if (($auditStatus ?? 'ok') === 'graylog_unavailable')
                            <div class="text-danger" style="font-size: 22px; font-weight: 600;" title="Graylog unavailable — devices are not classified as silent">&mdash;</div>
                        @else
                            <div class="{{ $totals['silent_devices'] > 0 ? 'text-warning' : 'text-muted' }}" style="font-size: 22px; font-weight: 600;">{{ number_format($totals['silent_devices']) }}</div>
                        @endif
                    </div>
                </div>
            </div>
            @if (! empty($canViewGlobal))
            <div class="col-xs-6 col-sm-4 col-md-2">
                <div class="panel panel-default text-center" style="margin-bottom: 8px;">
                    <div class="panel-body" style="padding: 10px;">
                        <div class="text-muted" style="font-size: 11px;">Shadow Sources</div>
                        <div style="font-size: 22px; font-weight: 600;">{{ number_format($totals['shadow_sources']) }}</div>
                    </div>
                </div>
            </div>
            @endif
            <div class="col-xs-6 col-sm-4 col-md-2">
                <div class="panel panel-default text-center" style="margin-bottom: 8px;">
                    <div class="panel-body" style="padding: 10px;">
                        <div class="text-muted" style="font-size: 11px;">Messages (Matched)</div>
                        <div style="font-size: 22px; font-weight: 600;">{{ number_format($totals['total_messages']) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-xs-6 col-sm-4 col-md-2">
                <div class="panel panel-default text-center" style="margin-bottom: 8px;">
                    <div class="panel-body" style="padding: 10px;">
                        <div class="text-muted" style="font-size: 11px;">Errors (Level &le; 3)</div>
                        <div class="{{ $totals['total_errors'] > 0 ? 'text-danger' : 'text-muted' }}" style="font-size: 22px; font-weight: 600;">{{ number_format($totals['total_errors']) }}</div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Fleet Logging Compliance Progress Strip --}}
        @php
            $compTotal = max(1, (int) ($totals['authorized_devices'] ?? 0));
            $compLog = (int) ($compliance['logging_normally'] ?? 0);
            $compReachSilent = (int) ($compliance['reachable_not_logging'] ?? 0);
            $compUnreach = (int) ($compliance['unreachable'] ?? 0);
            $compUnres = (int) ($compliance['mapping_unresolved'] ?? 0);
            $pctLog = round(($compLog / $compTotal) * 100, 1);
            $pctReachSilent = round(($compReachSilent / $compTotal) * 100, 1);
            $pctUnreach = round(($compUnreach / $compTotal) * 100, 1);
            $pctUnres = round(($compUnres / $compTotal) * 100, 1);
        @endphp
        @if (($totals['authorized_devices'] ?? 0) > 0 && ($auditStatus ?? 'ok') !== 'graylog_unavailable')
            <div class="panel panel-default" style="margin-bottom: 14px;">
                <div class="panel-body" style="padding: 10px 14px;">
                    <div style="display: flex; flex-wrap: wrap; justify-content: space-between; font-size: 12px; margin-bottom: 6px; gap: 8px;">
                        <strong>Fleet Logging Compliance</strong>
                        <span>
                            <span class="text-success"><strong>{{ number_format($compLog) }}</strong> Logging normally ({{ $pctLog }}%)</span> &nbsp;·&nbsp;
                            <span class="text-danger"><strong>{{ number_format($compReachSilent) }}</strong> Reachable, not logging</span> &nbsp;·&nbsp;
                            <span class="text-muted"><strong>{{ number_format($compUnreach) }}</strong> Unreachable</span>
                            @if ($compUnres > 0)
                                &nbsp;·&nbsp; <span class="text-warning"><strong>{{ number_format($compUnres) }}</strong> Mapping unresolved</span>
                            @endif
                        </span>
                    </div>
                    <div class="progress" style="height: 10px; margin-bottom: 0;">
                        <div class="progress-bar progress-bar-success" style="width: {{ $pctLog }}%;" title="Logging normally: {{ $compLog }}"></div>
                        <div class="progress-bar progress-bar-danger" style="width: {{ $pctReachSilent }}%;" title="Reachable but not logging: {{ $compReachSilent }}"></div>
                        <div class="progress-bar progress-bar-warning" style="width: {{ $pctUnres }}%;" title="Mapping unresolved: {{ $compUnres }}"></div>
                    </div>
                </div>
            </div>
        @endif

        <div class="row">
            {{-- Top Noisy Devices --}}
            <div class="col-md-7">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong>Top Noisy Devices</strong></div>
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Device</th>
                                    <th>OS</th>
                                    <th>Matched Source(s)</th>
                                    <th class="text-right">Messages</th>
                                    <th class="text-right">Errors (&le;3)</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse (array_slice($topDevices, 0, 25) as $item)
                                    @php
                                        $dev = $item['device'];
                                    @endphp
                                    <tr>
                                        <td>
                                            <a href="{{ route('device.graylog7', ['device' => $dev->device_id]) }}">
                                                {{ $dev->hostname }}
                                            </a>
                                        </td>
                                        <td><span class="label label-default">{{ $dev->os ?? 'unknown' }}</span></td>
                                        <td><code>{{ implode(', ', $item['matched_sources']) }}</code></td>
                                        <td class="text-right">{{ number_format($item['messages']) }}</td>
                                        <td class="text-right">
                                            @if ($item['errors'] > 0)
                                                <span class="label label-danger">{{ number_format($item['errors']) }}</span>
                                            @else
                                                <span class="text-muted">0</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-muted text-center">No matching device logs found in this window.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            {{-- Silent Devices & Shadow Sources --}}
            <div class="col-md-5">
                <div class="panel panel-default">
                    <div class="panel-heading">
                        <strong>Silent Devices (0 logs in window)</strong>
                        <span class="badge pull-right">{{ ($auditStatus ?? 'ok') === 'graylog_unavailable' ? '—' : count($silentDevices) }}</span>
                    </div>
                    @if (($auditStatus ?? 'ok') === 'graylog_unavailable')
                        <div class="panel-body text-danger" style="font-size: 12px;">
                            <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
                            <strong>Graylog unavailable:</strong> Source aggregation failed, so devices are <em>not</em> classified as silent.
                        </div>
                    @else
                        <div class="table-responsive" style="max-height: 260px; overflow-y: auto;">
                            <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                                <thead>
                                    <tr>
                                        <th>Device</th>
                                        <th>State</th>
                                        <th>Syslog Onboarding Hint</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse (array_slice($silentDevices, 0, 50) as $sItem)
                                        @php
                                            $sDev = $sItem['device'];
                                            $sReach = ! empty($sItem['reachable']);
                                        @endphp
                                        <tr>
                                            <td>
                                                <a href="{{ route('device.graylog7', ['device' => $sDev->device_id]) }}">{{ $sDev->hostname }}</a>
                                                <div class="text-muted" style="font-size: 10px;">{{ $sDev->os ?? '' }} · <code>{{ $sDev->ip ?? '' }}</code></div>
                                            </td>
                                            <td>
                                                <span class="label {{ $sReach ? 'label-danger' : 'label-default' }}">
                                                    {{ $sReach ? 'Up / Silent' : 'Down' }}
                                                </span>
                                            </td>
                                            <td><code style="font-size: 10px; word-break: break-word;">{{ $sItem['remediation'] ?? '' }}</code></td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="3" class="text-center {{ ! empty($unknownDevices) ? 'text-muted' : 'text-success' }}">
                                                {{ ! empty($unknownDevices) ? 'No confirmed silent devices (see Unclassified Devices below).' : 'All authorized devices are logging!' }}
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>

                @if (! empty($unknownDevices))
                <div class="panel panel-warning">
                    <div class="panel-heading">
                        <strong>Unclassified / Unknown State Devices</strong>
                        <span class="badge pull-right">{{ count($unknownDevices) }}</span>
                    </div>
                    <div class="table-responsive" style="max-height: 220px; overflow-y: auto;">
                        <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Device</th>
                                    <th>State</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach (array_slice($unknownDevices, 0, 50) as $uItem)
                                    @php
                                        $uDev = $uItem['device'];
                                        $uState = $uItem['audit_state'] ?? 'unknown';
                                        $uLabel = $uItem['audit_label'] ?? 'Unknown state';
                                    @endphp
                                    <tr>
                                        <td>
                                            <a href="{{ route('device.graylog7', ['device' => $uDev->device_id]) }}">{{ $uDev->hostname }}</a>
                                            @if ($uState === 'mapping_ambiguous' && ! empty($uItem['suppressed_aliases']))
                                                <div class="text-muted" style="font-size: 10px;">
                                                    Ambiguous: <code>{{ implode(', ', $uItem['suppressed_aliases']) }}</code>
                                                    @if ($isAdmin)
                                                        · <a href="{{ route('graylog_plugin.identity') }}">Map in Identity</a>
                                                    @endif
                                                </div>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="label {{ $uState === 'graylog_unavailable' ? 'label-danger' : 'label-warning' }}">{{ $uLabel }}</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                @endif

                @if (! empty($canViewGlobal))
                <div class="panel panel-default">
                    <div class="panel-heading">
                        <strong>Shadow Sources (in Graylog, not in LibreNMS)</strong>
                        <span class="badge pull-right">{{ count($shadowSources) }}</span>
                    </div>
                    <div class="table-responsive" style="max-height: 220px; overflow-y: auto;">
                        <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Graylog Source</th>
                                    <th class="text-right">Messages</th>
                                    <th class="text-right">Errors</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse (array_slice($shadowSources, 0, 30) as $sh)
                                    <tr>
                                        <td><code>{{ $sh['source'] }}</code></td>
                                        <td class="text-right">{{ number_format($sh['messages']) }}</td>
                                        <td class="text-right">{{ number_format($sh['errors']) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="3" class="text-muted text-center">No unmatched Graylog sources.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
                @endif
            </div>
        </div>

        {{-- Detected Log Anomalies & Location Logging Coverage --}}
        @if (! empty($anomalies) || ! empty($locationCoverage))
        <div class="row">
            @if (! empty($anomalies))
            <div class="col-md-7">
                <div class="panel panel-default">
                    <div class="panel-heading">
                        <strong><i class="fa fa-bolt" aria-hidden="true"></i> Detected Log Anomalies</strong>
                        <span class="badge pull-right">{{ count($anomalies) }}</span>
                    </div>
                    <div class="table-responsive" style="max-height: 250px; overflow-y: auto;">
                        <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Pattern / Event</th>
                                    <th class="text-right">Count</th>
                                    <th class="text-right">Sources</th>
                                    <th class="text-right">Signal</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($anomalies as $an)
                                    <tr>
                                        <td style="font-family: monospace; font-size: 11px; word-break: break-word;">
                                            @if (! empty($an['normalized_event']))
                                                <span class="label label-info">{{ $an['normalized_event'] }}</span>
                                            @endif
                                            {{ \Illuminate\Support\Str::limit((string) ($an['template'] ?? ''), 120) }}
                                        </td>
                                        <td class="text-right">{{ number_format((int) ($an['count'] ?? 0)) }}</td>
                                        <td class="text-right">{{ number_format((int) ($an['affected_sources'] ?? 0)) }}</td>
                                        <td class="text-right" style="white-space: nowrap;">
                                            @if (! empty($an['is_new']))
                                                <span class="label label-primary">First seen</span>
                                            @elseif (($an['change_pct'] ?? null) !== null && $an['change_pct'] >= 100)
                                                <span class="label label-danger">+{{ number_format((int) $an['change_pct']) }}%</span>
                                            @elseif (($an['affected_sources'] ?? 0) >= 2)
                                                <span class="label label-warning">Multi-device</span>
                                            @else
                                                <span class="label label-default">Recurring</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            @endif

            @if (! empty($locationCoverage))
            <div class="{{ ! empty($anomalies) ? 'col-md-5' : 'col-md-12' }}">
                <div class="panel panel-default">
                    <div class="panel-heading">
                        <strong><i class="fa fa-map-marker" aria-hidden="true"></i> Logging Coverage by Location</strong>
                    </div>
                    <div class="table-responsive" style="max-height: 250px; overflow-y: auto;">
                        <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Location</th>
                                    <th class="text-right">Logging</th>
                                    <th class="text-right">Up/Silent</th>
                                    <th class="text-right">Coverage</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($locationCoverage as $lc)
                                    <tr>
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
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            @endif
        </div>
        @endif

        <div class="row">
            @if (! empty($canViewGlobal))
            {{-- Streams --}}
            <div class="col-md-6" id="gl-streams-panel">
                <div class="panel panel-default">
                    <div class="panel-heading">
                        <strong>Graylog Streams</strong>
                        @if ($isReadWrite && $isAdmin)
                            <span class="label label-warning pull-right">Controls Enabled</span>
                        @endif
                    </div>
                    <div class="table-responsive">
                        <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Stream</th>
                                    <th>Status</th>
                                    @if ($isReadWrite && $isAdmin)
                                        <th class="text-right">Action</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($streams as $st)
                                    @php
                                        $stDisabled = ! empty($st['disabled']);
                                        $stDefault = ! empty($st['is_default']);
                                        $stId = (string) ($st['id'] ?? '');
                                    @endphp
                                    <tr>
                                        <td>
                                            <strong>{{ $st['title'] ?? $stId }}</strong>
                                            @if ($stDefault)
                                                <span class="label label-default">Default</span>
                                            @endif
                                            @if (! empty($st['description']))
                                                <div class="text-muted" style="font-size: 11px;">{{ $st['description'] }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="label {{ $stDisabled ? 'label-default' : 'label-success' }}">
                                                {{ $stDisabled ? 'Paused' : 'Running' }}
                                            </span>
                                        </td>
                                        @if ($isReadWrite && $isAdmin)
                                            <td class="text-right">
                                                @if (! $stDefault && $stId !== '')
                                                    <button type="button"
                                                            class="btn btn-xs {{ $stDisabled ? 'btn-success' : 'btn-warning' }} gl-stream-toggle"
                                                            data-stream-id="{{ $stId }}"
                                                            data-action="{{ $stDisabled ? 'resume' : 'pause' }}">
                                                        {{ $stDisabled ? 'Resume' : 'Pause' }}
                                                    </button>
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>
                                        @endif
                                    </tr>
                                @empty
                                    <tr><td colspan="3" class="text-muted text-center">No streams returned.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($isReadWrite && $isAdmin && ! empty($streams))
                        <div class="panel-footer">
                            <div style="font-size: 11px; font-weight: 600; margin-bottom: 6px;">
                                <i class="fa fa-wrench" aria-hidden="true"></i> Add Exact-Match Stream Routing Rule
                            </div>
                            <form id="gl-overview-rule-form" class="form-inline" style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                                <select id="gl-overview-rule-stream" class="form-control input-sm" required>
                                    @foreach ($streams as $st)
                                        @if (empty($st['is_default']))
                                            <option value="{{ $st['id'] ?? '' }}">{{ $st['title'] ?? ($st['id'] ?? '') }}</option>
                                        @endif
                                    @endforeach
                                </select>
                                <input type="text" id="gl-overview-rule-field" class="form-control input-sm" style="width: 110px;"
                                       value="{{ $sourceField ?? 'source' }}" placeholder="Field" required>
                                <input type="text" id="gl-overview-rule-value" class="form-control input-sm" style="flex: 1 1 140px;"
                                       placeholder="Hostname or IP value" required>
                                <button type="submit" class="btn btn-warning btn-sm">Add Rule</button>
                            </form>
                        </div>
                    @endif
                </div>
            </div>
            @endif

            {{-- Recent Graylog Events & Inputs --}}
            <div class="{{ ! empty($canViewGlobal) ? 'col-md-6' : 'col-md-12' }}">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong>Recent Graylog Events / Alerts</strong></div>
                    <div class="table-responsive" style="max-height: 240px; overflow-y: auto;">
                        <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Time</th>
                                    <th>Source</th>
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
                                    <tr>
                                        <td style="white-space: nowrap; font-size: 11px;">{{ $ev['timestamp'] ?? '' }}</td>
                                        <td><code>{{ $ev['source'] ?? '' }}</code></td>
                                        <td>{{ $ev['message'] ?? '' }}</td>
                                        <td>
                                            <span class="label {{ $isAlert ? 'label-danger' : 'label-info' }}">
                                                {{ $isAlert ? 'Alert' : 'Event' }}
                                            </span>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="text-muted text-center">No Graylog events in this window.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                @if (! empty($inputs))
                    <div class="panel panel-default">
                        <div class="panel-heading"><strong>Graylog Inputs</strong></div>
                        <div class="table-responsive" style="max-height: 220px; overflow-y: auto;">
                            <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                                <thead>
                                    <tr>
                                        <th>Title</th>
                                        <th>Type</th>
                                        @if ($isReadWrite && $isAdmin)
                                            <th class="text-right">Action</th>
                                        @endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($inputs as $inp)
                                        @php
                                            $inpId = (string) ($inp['id'] ?? '');
                                        @endphp
                                        <tr>
                                            <td>{{ $inp['title'] ?? $inpId }}</td>
                                            <td><code style="font-size: 11px;">{{ $inp['name'] ?? ($inp['type'] ?? '') }}</code></td>
                                            @if ($isReadWrite && $isAdmin)
                                                <td class="text-right">
                                                    @if ($inpId !== '')
                                                        <button type="button" class="btn btn-xs btn-success gl-input-toggle" data-input-id="{{ $inpId }}" data-action="start">Start</button>
                                                        <button type="button" class="btn btn-xs btn-danger gl-input-toggle" data-input-id="{{ $inpId }}" data-action="stop">Stop</button>
                                                    @endif
                                                </td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    @endif
</div>

@if ($isReadWrite && $isAdmin)
<script>
(function () {
    var fb = document.getElementById('gl-fleet-feedback');
    function showFeedback(ok, msg) {
        if (!fb) return;
        fb.style.display = 'block';
        fb.className = 'alert ' + (ok ? 'alert-success' : 'alert-danger');
        fb.textContent = msg;
    }

    document.querySelectorAll('.gl-stream-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var id = btn.getAttribute('data-stream-id');
            var action = btn.getAttribute('data-action');
            if (!confirm('Are you sure you want to ' + action + ' stream ' + id + '?')) return;
            btn.disabled = true;

            var body = new URLSearchParams();
            body.append('_token', '{{ csrf_token() }}');
            body.append('action', action);

            fetch('{{ url('plugin/graylog/streams') }}/' + encodeURIComponent(id) + '/toggle', {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.ok) {
                    showFeedback(true, 'Stream ' + action + 'd successfully. Reloading...');
                    window.location.reload();
                } else {
                    showFeedback(false, d.error || 'Failed to update stream.');
                    btn.disabled = false;
                }
            })
            .catch(function (e) {
                showFeedback(false, e.message);
                btn.disabled = false;
            });
        });
    });

    document.querySelectorAll('.gl-input-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var id = btn.getAttribute('data-input-id');
            var action = btn.getAttribute('data-action');
            if (!confirm('Are you sure you want to ' + action + ' input ' + id + '?')) return;
            btn.disabled = true;

            var body = new URLSearchParams();
            body.append('_token', '{{ csrf_token() }}');
            body.append('action', action);

            fetch('{{ url('plugin/graylog/inputs') }}/' + encodeURIComponent(id) + '/toggle', {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                showFeedback(!!d.ok, d.ok ? ('Input ' + action + ' requested.') : (d.error || 'Failed to update input.'));
            })
            .catch(function (e) { showFeedback(false, e.message); })
            .finally(function () { btn.disabled = false; });
        });
    });
    var ovRuleForm = document.getElementById('gl-overview-rule-form');
    if (ovRuleForm) {
        ovRuleForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var body = new URLSearchParams();
            body.append('_token', '{{ csrf_token() }}');
            body.append('stream_id', document.getElementById('gl-overview-rule-stream').value);
            body.append('field', document.getElementById('gl-overview-rule-field').value);
            body.append('value', document.getElementById('gl-overview-rule-value').value);

            fetch('{{ route('graylog_plugin.streams.rule') }}', {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.ok) {
                    showFeedback(true, 'Stream rule added (ID: ' + (d.rule_id || 'ok') + ').');
                    document.getElementById('gl-overview-rule-value').value = '';
                } else {
                    showFeedback(false, d.error || 'Failed to add stream rule.');
                }
            })
            .catch(function (err) { showFeedback(false, err.message); });
        });
    }
})();
</script>
@endif
@endsection
