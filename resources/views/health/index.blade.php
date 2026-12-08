@extends('layouts.librenmsv1')

@section('title', 'Graylog 7 — Infrastructure Health')

@section('content')
<div class="container-fluid">
    <div class="row" style="margin-bottom: 12px;">
        <div class="col-md-7">
            <h3 style="margin-top: 6px;">
                <i class="fa fa-heartbeat" aria-hidden="true"></i> Graylog Infrastructure Health
                @php
                    $st = $health['status'] ?? 'unavailable';
                    $stClass = $st === 'healthy' ? 'label-success' : ($st === 'degraded' ? 'label-warning' : 'label-danger');
                @endphp
                <span class="label {{ $stClass }}" style="font-size: 11px; vertical-align: middle;">{{ ucfirst($st) }}</span>
            </h3>
        </div>
        <div class="col-md-5 text-right" style="padding-top: 6px;">
            <a href="{{ route('graylog_plugin.overview') }}" class="btn btn-default btn-sm">
                <i class="fa fa-dashboard" aria-hidden="true"></i> Fleet Overview
            </a>
            <a href="{{ route('graylog_plugin.health.metrics') }}" target="_blank" class="btn btn-default btn-sm" style="margin-left: 4px;">
                <i class="fa fa-code" aria-hidden="true"></i> JSON Metrics
            </a>
        </div>
    </div>

    @if (! $configured)
        <div class="alert alert-warning">Graylog 7 plugin is not configured yet.</div>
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

        <div class="row" style="margin-bottom: 14px;">
            <div class="col-xs-6 col-md-3">
                <div class="panel panel-default text-center">
                    <div class="panel-body" style="padding: 12px;">
                        <div class="text-muted" style="font-size: 11px;">Incoming Messages</div>
                        <div style="font-size: 24px; font-weight: 600;">{{ number_format((int) ($health['throughput_per_sec'] ?? 0)) }}/s</div>
                    </div>
                </div>
            </div>
            <div class="col-xs-6 col-md-3">
                <div class="panel panel-default text-center">
                    <div class="panel-body" style="padding: 12px;">
                        <div class="text-muted" style="font-size: 11px;">Graylog Nodes</div>
                        <div style="font-size: 24px; font-weight: 600;">{{ $health['nodes_running'] ?? 0 }} / {{ $health['nodes_total'] ?? 0 }}</div>
                    </div>
                </div>
            </div>
            <div class="col-xs-6 col-md-3">
                <div class="panel panel-default text-center">
                    <div class="panel-body" style="padding: 12px;">
                        <div class="text-muted" style="font-size: 11px;">Indexer Cluster</div>
                        @php
                            $idxSt = strtolower((string) ($health['indexer']['status'] ?? 'unknown'));
                            $idxCls = $idxSt === 'green' ? 'text-success' : ($idxSt === 'yellow' ? 'text-warning' : 'text-danger');
                        @endphp
                        <div class="{{ $idxCls }}" style="font-size: 24px; font-weight: 600;">{{ strtoupper($idxSt) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-xs-6 col-md-3">
                <div class="panel panel-default text-center">
                    <div class="panel-body" style="padding: 12px;">
                        <div class="text-muted" style="font-size: 11px;">Indexing Failures</div>
                        @php
                            $idxFail = (int) ($health['indexer']['failures'] ?? 0);
                        @endphp
                        <div class="{{ $idxFail > 0 ? 'text-danger' : 'text-success' }}" style="font-size: 24px; font-weight: 600;">{{ number_format($idxFail) }}</div>
                    </div>
                </div>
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
                <table class="table table-condensed table-hover" style="margin-bottom: 0;">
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
