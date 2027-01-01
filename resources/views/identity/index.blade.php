@extends('layouts.librenmsv1')

@section('title', 'Graylog 7 — Device Identity Mapping')

@section('content')
@include('graylog_plugin::hooks.styles')
<div class="container-fluid gl-wrap">
    <div class="gl-head">
        <h3>
            <i class="fa fa-id-card-o gl-head-icon" aria-hidden="true"></i> Device Identity
        </h3>
        <div class="gl-head-actions">
            <a href="{{ route('graylog_plugin.overview') }}" class="btn btn-default btn-sm">
                <i class="fa fa-dashboard" aria-hidden="true"></i> Fleet Overview
            </a>
            <a href="{{ route('graylog_plugin.identity.export') }}" class="btn btn-default btn-sm">
                <i class="fa fa-download" aria-hidden="true"></i> Export CSV
            </a>
        </div>
    </div>

    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    <div id="gl-id-feedback" class="alert" style="display: none;"></div>

    <div class="row" style="margin-bottom: 10px;">
        <div class="col-md-6">
            <div class="btn-group btn-group-sm">
                @foreach (['all' => 'All', 'explicit' => 'Explicit', 'exact' => 'Exact', 'ip' => 'IP Match', 'ambiguous' => 'Ambiguous', 'unmatched' => 'Unmatched'] as $key => $lbl)
                    <a href="{{ route('graylog_plugin.identity', ['status' => $key, 'q' => $search]) }}"
                       class="btn {{ $statusFilter === $key ? 'btn-primary' : 'btn-default' }}">
                        {{ $lbl }} <span class="badge">{{ $counts[$key] ?? 0 }}</span>
                    </a>
                @endforeach
            </div>
        </div>
        <div class="col-md-3">
            <form method="GET" action="{{ route('graylog_plugin.identity') }}">
                <input type="hidden" name="status" value="{{ $statusFilter }}">
                <div class="input-group input-group-sm">
                    <input type="text" name="q" class="form-control" value="{{ $search }}" placeholder="Filter hostname, IP, OS…">
                    <span class="input-group-btn">
                        <button type="submit" class="btn btn-default"><i class="fa fa-search"></i></button>
                    </span>
                </div>
            </form>
        </div>
        <div class="col-md-3 text-right">
            <form method="POST" action="{{ route('graylog_plugin.identity.import') }}" enctype="multipart/form-data" class="form-inline">
                @csrf
                <input type="file" name="csv_file" accept=".csv,text/csv" class="form-control input-sm" style="max-width: 155px; display: inline-block;" required>
                <button type="submit" class="btn btn-default btn-sm">Import CSV</button>
                <label style="font-size: 11px; font-weight: normal; display: block; margin-top: 2px;">
                    <input type="checkbox" name="confirm_conflicts" value="1"> Confirm overriding conflicting names
                </label>
            </form>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading">
            <strong>Showing {{ count($rows) }} of {{ $totalFiltered }} devices</strong>
            <span class="text-muted pull-right" style="font-size: 11px;">Enter comma-separated Graylog <code>{{ $sourceField }}</code> aliases to override auto-matching (leave blank for auto)</span>
        </div>
        <div class="table-responsive">
            <table class="table table-condensed table-hover gl-stripes">
                <thead>
                    <tr>
                        <th>Device</th>
                        <th>Auto / Active Candidates</th>
                        <th>Match Status</th>
                        <th style="width: 320px;">Explicit Source Override(s)</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $r)
                        @php
                            $d = $r['device'];
                            $st = $r['status'];
                            $stCls = match ($st) {
                                'explicit' => 'label-primary',
                                'exact' => 'label-success',
                                'ip' => 'label-info',
                                'ambiguous' => 'label-warning',
                                default => 'label-danger',
                            };
                        @endphp
                        <tr>
                            <td>
                                <a href="{{ route('device.graylog7', ['device' => $d->device_id]) }}"><strong>{{ $d->hostname }}</strong></a>
                                <div class="text-muted" style="font-size: 11px;">#{{ $d->device_id }} · {{ $d->os ?? '' }} · <code>{{ $d->ip ?? '' }}</code></div>
                            </td>
                            <td>
                                @if (! empty($r['candidates']))
                                    <code style="font-size: 11px;">{{ implode(', ', array_slice($r['candidates'], 0, 5)) }}{{ count($r['candidates']) > 5 ? '…' : '' }}</code>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                                @if (! empty($r['suppressed_aliases']))
                                    <div class="text-warning" style="font-size: 11px;">Skipped ambiguous: <code>{{ implode(', ', $r['suppressed_aliases']) }}</code></div>
                                @endif
                            </td>
                            <td>
                                <span class="label {{ $stCls }}">{{ ucfirst($st) }}</span>
                                <div class="text-muted" style="font-size: 10px;">{{ $r['method'] }} ({{ $r['confidence'] }})</div>
                            </td>
                            <td>
                                <div class="input-group input-group-xs">
                                    <input type="text" class="form-control gl-id-input" data-device-id="{{ $d->device_id }}"
                                           value="{{ $r['explicit'] }}" placeholder="e.g. ro-core-01, 10.42.0.15">
                                    <span class="input-group-btn">
                                        <button type="button" class="btn btn-default gl-id-test" data-device-id="{{ $d->device_id }}" title="Test count in Graylog (last 1h)">Test</button>
                                        <button type="button" class="btn btn-primary gl-id-save" data-device-id="{{ $d->device_id }}">Save</button>
                                    </span>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted text-center">No devices matched this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if (($lastPage ?? 1) > 1)
            <div class="panel-footer" style="display: flex; justify-content: space-between; align-items: center;">
                <span class="text-muted" style="font-size: 12px;">Page {{ $page ?? 1 }} of {{ $lastPage }}</span>
                <div class="btn-group btn-group-xs">
                    @if (($page ?? 1) > 1)
                        <a href="{{ route('graylog_plugin.identity', ['status' => $statusFilter, 'q' => $search, 'page' => ($page ?? 1) - 1]) }}" class="btn btn-default">&larr; Prev</a>
                    @else
                        <span class="btn btn-default disabled">&larr; Prev</span>
                    @endif
                    @if (($page ?? 1) < $lastPage)
                        <a href="{{ route('graylog_plugin.identity', ['status' => $statusFilter, 'q' => $search, 'page' => ($page ?? 1) + 1]) }}" class="btn btn-default">Next &rarr;</a>
                    @else
                        <span class="btn btn-default disabled">Next &rarr;</span>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>

<script>
(function () {
    var fb = document.getElementById('gl-id-feedback');
    var saveUrl = @json(route('graylog_plugin.identity.save'));
    var testUrl = @json(route('graylog_plugin.identity.test'));
    var csrf = @json(csrf_token());

    function showFb(ok, msg) {
        fb.style.display = 'block';
        fb.className = 'alert ' + (ok ? 'alert-success' : 'alert-danger');
        fb.textContent = msg;
    }

    function parseJsonOrAuthError(r) {
        if (r.status === 401 || r.status === 419) {
            throw new Error('Please log in again (your session expired).');
        }
        var ct = String(r.headers.get('content-type') || '').toLowerCase();
        var respUrl = String(r.url || '');
        if (r.redirected && /\/login\b/i.test(respUrl)) {
            throw new Error('Please log in again (your session expired).');
        }
        if (!ct.includes('application/json')) {
            if (/\/login\b/i.test(respUrl)) {
                throw new Error('Please log in again (your session expired).');
            }
            throw new Error('The server returned an error (HTTP ' + r.status + ').');
        }
        return r.json();
    }

    function saveMapping(id, val, confirmConflict, btn) {
        btn.disabled = true;
        var body = new URLSearchParams();
        body.append('_token', csrf);
        body.append('device_id', id);
        body.append('sources', val);
        if (confirmConflict) body.append('confirm_conflict', '1');

        fetch(saveUrl, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        })
        .then(function (r) { return parseJsonOrAuthError(r).then(function (d) { return { status: r.status, data: d }; }); })
        .then(function (res) {
            if (res.status === 409 && res.data && res.data.conflict && !confirmConflict) {
                if (window.confirm(res.data.error + '\n\nContinue and save anyway?')) {
                    saveMapping(id, val, true, btn);
                    return;
                }
                showFb(false, res.data.error);
                return;
            }
            showFb(!!res.data.ok, res.data.ok ? ('Saved mapping for device #' + id + '.') : (res.data.error || 'Failed to save mapping.'));
        })
        .catch(function (e) { showFb(false, e.message); })
        .finally(function () { btn.disabled = false; });
    }

    document.querySelectorAll('.gl-id-save').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var id = btn.getAttribute('data-device-id');
            var inp = document.querySelector('.gl-id-input[data-device-id="' + id + '"]');
            saveMapping(id, inp ? inp.value.trim() : '', false, btn);
        });
    });

    document.querySelectorAll('.gl-id-test').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var id = btn.getAttribute('data-device-id');
            var inp = document.querySelector('.gl-id-input[data-device-id="' + id + '"]');
            var val = inp ? inp.value.trim() : '';
            if (!val) { showFb(false, 'Enter at least one alias to test.'); return; }
            btn.disabled = true;
            var body = new URLSearchParams();
            body.append('_token', csrf);
            body.append('device_id', id);
            body.append('sources', val);

            fetch(testUrl, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            })
            .then(parseJsonOrAuthError)
            .then(function (d) {
                var countText = (typeof d.count === 'number') ? Number(d.count).toLocaleString() : 'an unknown number of';
                showFb(!!d.ok, d.ok ? ('Graylog matched ' + countText + ' message(s) in the last 1h for: ' + val) : (d.error || 'Test failed.'));
            })
            .catch(function (e) { showFb(false, e.message); })
            .finally(function () { btn.disabled = false; });
        });
    });
})();
</script>
@endsection
