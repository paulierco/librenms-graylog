@extends('layouts.librenmsv1')

@section('title', 'Graylog 7 — Infrastructure Health')

@section('content')
@include('graylog_plugin::hooks.styles')
<div class="container-fluid gl-wrap">
    <div class="gl-head">
        <h3>
            <i class="fa fa-heartbeat gl-head-icon" aria-hidden="true"></i> Graylog Health
            @php
                $st = $health['status'] ?? 'unavailable';
                $stClass = match ($st) {
                    'healthy' => 'label-success',
                    'degraded' => 'label-warning',
                    'unknown' => 'label-default',
                    default => 'label-danger',
                };
            @endphp
            <span class="label {{ $stClass }}"><span class="gl-dot" aria-hidden="true"></span>{{ ucfirst($st) }}</span>
        </h3>
        <div class="gl-head-actions">
            <a href="{{ route('graylog_plugin.overview') }}" class="btn btn-default btn-sm">
                <i class="fa fa-dashboard" aria-hidden="true"></i> Fleet Overview
            </a>
            <a href="{{ route('graylog_plugin.health.metrics') }}" target="_blank" class="btn btn-default btn-sm">
                <i class="fa fa-code" aria-hidden="true"></i> JSON Metrics
            </a>
        </div>
    </div>

    @if (! $configured)
        <div class="gl-empty">
            <div class="gl-empty-icon"><i class="fa fa-plug" aria-hidden="true"></i></div>
            <div>
                <div class="gl-empty-title">Graylog isn't connected yet</div>
                <div class="gl-empty-body">Add the Graylog URL and API token on the plugin's Settings page.</div>
            </div>
        </div>
    @elseif (empty($health['ok']))
        <div class="alert alert-danger">
            <strong>Graylog unavailable:</strong> {{ $health['error'] ?? 'Could not reach Graylog cluster API.' }}
        </div>
    @else
        @if (! empty($health['degraded_reasons']))
            <div class="alert alert-warning">
                <strong>Degraded indicators:</strong> {{ implode(' · ', $health['degraded_reasons']) }}
            </div>
        @endif
        @if (! empty($health['unavailable_reasons']))
            <div class="alert alert-info">
                <strong>Some health metrics are not available:</strong> {{ implode(' · ', $health['unavailable_reasons']) }}
            </div>
        @endif
        @if (! empty($health['no_permission_reasons']))
            <div class="alert alert-info">
                <strong>Limited Graylog token permissions:</strong> {{ implode(' · ', $health['no_permission_reasons']) }}
            </div>
        @endif

        @php
            $tp = $health['throughput_per_sec'] ?? null;
            $nRun = $health['nodes_running'] ?? null;
            $nTot = $health['nodes_total'] ?? null;
            $idxSt = $health['indexer']['status'] ?? null;
            $idxStLow = is_string($idxSt) ? strtolower($idxSt) : null;
            $idxFail = $health['indexer']['failures'] ?? null;
            $idxWin = (string) ($health['indexer']['failures_window'] ?? 'last 24 hours');
            $jInfo = is_array($health['journal'] ?? null) ? $health['journal'] : [];
            $bInfo = is_array($health['buffers'] ?? null) ? $health['buffers'] : [];
        @endphp
        <div class="gl-kpis">
            <div class="gl-kpi {{ $tp === null ? 'is-warn' : '' }}">
                <div class="gl-kpi-label">Incoming</div>
                @if ($tp !== null)
                    <div class="gl-kpi-value">{{ number_format((int) $tp) }} <span class="gl-kpi-unit">msg/s</span></div>
                @else
                    @php $tpErr = (string) ($health['errors']['throughput'] ?? 'Unavailable'); @endphp
                    <div class="gl-kpi-value" style="font-size: 14px;">{{ str_starts_with($tpErr, 'Not available') ? $tpErr : 'Not available' }}</div>
                    @if (! str_starts_with($tpErr, 'Not available'))
                        <div class="text-muted" style="font-size: 11px;">{{ $tpErr }}</div>
                    @endif
                @endif
            </div>
            <div class="gl-kpi {{ ($nRun === null || $nTot === null) ? 'is-warn' : ((int) $nRun < (int) $nTot ? 'is-warn' : 'is-ok') }}">
                <div class="gl-kpi-label">Nodes running</div>
                @if ($nRun !== null && $nTot !== null)
                    <div class="gl-kpi-value">{{ (int) $nRun }} <span class="gl-kpi-unit">of {{ (int) $nTot }}</span></div>
                @else
                    <div class="gl-kpi-value" style="font-size: 15px;">Not available</div>
                    <div class="text-muted" style="font-size: 11px;">{{ $health['errors']['cluster'] ?? 'Unavailable' }}</div>
                @endif
            </div>
            <div class="gl-kpi {{ $idxStLow === 'green' ? 'is-ok' : ($idxStLow === 'yellow' ? 'is-warn' : ($idxStLow === 'red' ? 'is-err' : 'is-warn')) }}">
                <div class="gl-kpi-label">Indexer</div>
                @if ($idxStLow !== null)
                    <div class="gl-kpi-value">{{ ucfirst($idxStLow) }}</div>
                @else
                    <div class="gl-kpi-value" style="font-size: 15px;">Not available</div>
                    <div class="text-muted" style="font-size: 11px;">{{ $health['indexer']['error'] ?? 'Unavailable' }}</div>
                @endif
            </div>
            <div class="gl-kpi {{ $idxFail === null ? 'is-warn' : ((int) $idxFail > 0 ? 'is-err' : '') }}">
                <div class="gl-kpi-label">Indexing failures ({{ $idxWin }})</div>
                @if ($idxFail !== null)
                    <div class="gl-kpi-value">{{ number_format((int) $idxFail) }}</div>
                @else
                    @php $failErr = (string) ($health['indexer']['failures_error'] ?? 'Unavailable'); @endphp
                    <div class="gl-kpi-value" style="font-size: 14px;">{{ str_starts_with($failErr, 'Not available') ? $failErr : 'Not available' }}</div>
                    @if (! str_starts_with($failErr, 'Not available'))
                        <div class="text-muted" style="font-size: 11px;">{{ $failErr }}</div>
                    @endif
                @endif
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading">
                <strong>Journal &amp; Buffer Utilization</strong>
                <span class="text-muted pull-right" style="font-size: 11px;">
                    Journal scope: {{ ($jInfo['scope'] ?? 'cluster') === 'cluster' ? 'worst across responding nodes' : 'responding node only' }}
                    · Buffers: {{ ($bInfo['scope'] ?? 'cluster') === 'cluster' ? 'worst across responding nodes' : 'responding node only' }}
                </span>
            </div>
            <div class="panel-body">
                @php
                    $jPct = $jInfo['utilization_pct'] ?? null;
                    $jUnc = $jInfo['uncommitted_entries'] ?? null;
                    $bars = [
                        [
                            'label' => 'Message journal utilization'.($jUnc !== null ? ' (uncommitted: '.number_format((int) $jUnc).')' : ''),
                            'pct' => $jPct,
                            'error' => $jInfo['error'] ?? null,
                        ],
                        [
                            'label' => 'Input buffer',
                            'pct' => $bInfo['input_pct'] ?? null,
                            'error' => $bInfo['error'] ?? null,
                        ],
                        [
                            'label' => 'Processing buffer',
                            'pct' => $bInfo['process_pct'] ?? null,
                            'error' => $bInfo['error'] ?? null,
                        ],
                        [
                            'label' => 'Output buffer',
                            'pct' => $bInfo['output_pct'] ?? null,
                            'error' => $bInfo['error'] ?? null,
                        ],
                    ];
                @endphp
                @foreach ($bars as $bar)
                    <div style="margin-bottom: 10px;">
                        <div style="display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 3px;">
                            <span>{{ $bar['label'] }}</span>
                            @if ($bar['pct'] !== null)
                                <strong>{{ (int) $bar['pct'] }}%</strong>
                            @else
                                @php $barErr = (string) ($bar['error'] ?? ''); @endphp
                                <span class="text-muted">{{ str_starts_with($barErr, 'Not available') ? $barErr : 'Not available'.($barErr !== '' ? ' — '.$barErr : '') }}</span>
                            @endif
                        </div>
                        @if ($bar['pct'] !== null)
                            @php
                                $pctInt = (int) $bar['pct'];
                                $bCls = $pctInt >= 80 ? 'progress-bar-danger' : ($pctInt >= 60 ? 'progress-bar-warning' : 'progress-bar-success');
                            @endphp
                            <div class="progress" style="height: 10px; margin-bottom: 0;">
                                <div class="progress-bar {{ $bCls }}" style="width: {{ max(1, $pctInt) }}%;"></div>
                            </div>
                        @else
                            <div class="progress" style="height: 10px; margin-bottom: 0; opacity: 0.4;">
                                <div class="progress-bar" style="width: 0%;"></div>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading"><strong>Graylog Cluster Nodes</strong></div>
            <div class="table-responsive">
                <table class="table table-condensed table-hover gl-stripes">
                    <thead>
                        <tr>
                            <th>Hostname</th>
                            <th>Version</th>
                            <th>Lifecycle</th>
                            <th>Processing</th>
                            <th>LB Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse (($health['nodes'] ?? []) as $node)
                            @php
                                $nodeResp = $node['responding'] ?? true;
                                $lifeLow = strtolower((string) ($node['lifecycle'] ?? 'unknown'));
                                $lifeCls = ! $nodeResp ? 'label-danger' : ($lifeLow === 'running' ? 'label-success' : 'label-warning');
                            @endphp
                            <tr>
                                <td><strong>{{ $node['hostname'] }}</strong></td>
                                <td>@if (! empty($node['version']))<code>{{ $node['version'] }}</code>@else<span class="text-muted">—</span>@endif</td>
                                <td><span class="label {{ $lifeCls }}">{{ $node['lifecycle'] }}</span></td>
                                <td>
                                    @if (! $nodeResp)
                                        <span class="label label-danger">Not responding</span>
                                    @else
                                        <span class="label {{ $node['is_processing'] ? 'label-success' : 'label-danger' }}">{{ $node['is_processing'] ? 'Active' : 'Paused' }}</span>
                                    @endif
                                </td>
                                <td>{{ $node['lb_status'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-muted text-center">No cluster node metadata returned.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endsection
