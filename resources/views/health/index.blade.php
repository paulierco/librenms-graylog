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
                $stClass = $st === 'healthy' ? 'label-success' : ($st === 'degraded' ? 'label-warning' : 'label-danger');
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

        @php
            $nRun = (int) ($health['nodes_running'] ?? 0);
            $nTot = (int) ($health['nodes_total'] ?? 0);
            $idxSt = strtolower((string) ($health['indexer']['status'] ?? 'unknown'));
            $idxFail = (int) ($health['indexer']['failures'] ?? 0);
        @endphp
        <div class="gl-kpis">
            <div class="gl-kpi">
                <div class="gl-kpi-label">Incoming</div>
                <div class="gl-kpi-value">{{ number_format((int) ($health['throughput_per_sec'] ?? 0)) }} <span class="gl-kpi-unit">msg/s</span></div>
            </div>
            <div class="gl-kpi {{ $nRun < $nTot ? 'is-warn' : 'is-ok' }}">
                <div class="gl-kpi-label">Nodes running</div>
                <div class="gl-kpi-value">{{ $nRun }} <span class="gl-kpi-unit">of {{ $nTot }}</span></div>
            </div>
            <div class="gl-kpi {{ $idxSt === 'green' ? 'is-ok' : ($idxSt === 'yellow' ? 'is-warn' : 'is-err') }}">
                <div class="gl-kpi-label">Indexer</div>
                <div class="gl-kpi-value">{{ ucfirst($idxSt) }}</div>
            </div>
            <div class="gl-kpi {{ $idxFail > 0 ? 'is-err' : '' }}">
                <div class="gl-kpi-label">Indexing failures</div>
                <div class="gl-kpi-value">{{ number_format($idxFail) }}</div>
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading"><strong>Journal &amp; Buffer Utilization</strong></div>
            <div class="panel-body">
                @php
                    $bars = [
                        ['label' => 'Message journal utilization (uncommitted: '.number_format((int) ($health['journal']['uncommitted_entries'] ?? 0)).')', 'pct' => (int) ($health['journal']['utilization_pct'] ?? 0)],
                        ['label' => 'Input buffer', 'pct' => (int) ($health['buffers']['input_pct'] ?? 0)],
                        ['label' => 'Processing buffer', 'pct' => (int) ($health['buffers']['process_pct'] ?? 0)],
                        ['label' => 'Output buffer', 'pct' => (int) ($health['buffers']['output_pct'] ?? 0)],
                    ];
                @endphp
                @foreach ($bars as $bar)
                    @php
                        $bCls = $bar['pct'] >= 80 ? 'progress-bar-danger' : ($bar['pct'] >= 60 ? 'progress-bar-warning' : 'progress-bar-success');
                    @endphp
                    <div style="margin-bottom: 10px;">
                        <div style="display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 3px;">
                            <span>{{ $bar['label'] }}</span>
                            <strong>{{ $bar['pct'] }}%</strong>
                        </div>
                        <div class="progress" style="height: 10px; margin-bottom: 0;">
                            <div class="progress-bar {{ $bCls }}" style="width: {{ max(1, $bar['pct']) }}%;"></div>
                        </div>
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
                            <tr>
                                <td><strong>{{ $node['hostname'] }}</strong></td>
                                <td><code>{{ $node['version'] }}</code></td>
                                <td><span class="label {{ strtolower($node['lifecycle']) === 'running' ? 'label-success' : 'label-warning' }}">{{ $node['lifecycle'] }}</span></td>
                                <td><span class="label {{ $node['is_processing'] ? 'label-success' : 'label-danger' }}">{{ $node['is_processing'] ? 'Active' : 'Paused' }}</span></td>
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
