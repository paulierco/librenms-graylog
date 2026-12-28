@extends('layouts.librenmsv1')

@section('title', 'Graylog 7 — Settings')

@section('content')
<div class="container-fluid" style="max-width: 980px;">
    <div class="row" style="margin-bottom: 14px;">
        <div class="col-sm-8">
            <h3 style="margin-top: 6px;">
                <i class="fa fa-file-text-o" aria-hidden="true"></i> Graylog 7 Plugin — Settings
            </h3>
        </div>
        <div class="col-sm-4 text-right" style="padding-top: 8px;">
            <a href="{{ route('graylog_plugin.overview') }}" class="btn btn-default btn-sm">
                <i class="fa fa-arrow-left" aria-hidden="true"></i> Back to Overview
            </a>
        </div>
    </div>

    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger">
            <ul style="margin-bottom: 0;">
                @foreach ($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div id="gl-test-result" class="alert" style="display: none;"></div>

    <form method="POST" action="{{ route('graylog_plugin.settings.save') }}" id="gl-settings-form">
        @csrf

        <div class="panel panel-default">
            <div class="panel-heading"><strong>Graylog 7.x Connection &amp; Access Mode</strong></div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="gl-url">Graylog Server URL</label>
                            <input type="url" class="form-control" id="gl-url" name="url"
                                   value="{{ old('url', $settings['url'] ?? '') }}"
                                   placeholder="https://graylog.example.com:9000">
                            <p class="help-block">Base URL reachable by LibreNMS (do not append <code>/api</code>).</p>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="gl-public-url">Public Browser URL (optional)</label>
                            <input type="url" class="form-control" id="gl-public-url" name="public_url"
                                   value="{{ old('public_url', $settings['public_url'] ?? '') }}"
                                   placeholder="Defaults to Server URL">
                            <p class="help-block">Used for <em>Open in Graylog ↗</em> deep links if different from internal URL.</p>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="gl-token">Graylog 7 API Access Token</label>
                            <input type="password" class="form-control" id="gl-token" name="token"
                                   autocomplete="new-password"
                                   placeholder="{{ $hasToken ? '•••••••• (saved — leave blank to keep)' : 'Paste Graylog API token' }}">
                            <p class="help-block">
                                Created in Graylog under <strong>System → Users &amp; Teams → Edit tokens</strong>. Stored encrypted at rest.
                                @if ($hasDbToken)
                                    <label style="font-weight: normal; margin-left: 8px;">
                                        <input type="checkbox" name="clear_token" value="1"> Clear saved token
                                    </label>
                                @endif
                            </p>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="gl-access-mode">Plugin Access Mode</label>
                            @php
                                $currentMode = old('access_mode', $settings['access_mode'] ?? 'read_only');
                            @endphp
                            <select class="form-control" id="gl-access-mode" name="access_mode">
                                <option value="read_only" {{ $currentMode === 'read_only' ? 'selected' : '' }}>
                                    Read-Only (Recommended — search, histograms, fleet audits only)
                                </option>
                                <option value="read_write" {{ $currentMode === 'read_write' ? 'selected' : '' }}>
                                    Read-Write (Enables Pause/Resume Streams, Start/Stop Inputs, Add Stream Rules for admins)
                                </option>
                            </select>
                            <p class="help-block">Write endpoints are strictly blocked server-side when set to <code>read_only</code>.</p>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="gl-timeout">HTTP Timeout (s)</label>
                            <input type="number" class="form-control" id="gl-timeout" name="timeout" min="2" max="30"
                                   value="{{ old('timeout', $settings['timeout'] ?? 10) }}">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="gl-cache-ttl">Cache TTL (s)</label>
                            <input type="number" class="form-control" id="gl-cache-ttl" name="cache_ttl" min="0" max="3600"
                                   value="{{ old('cache_ttl', $settings['cache_ttl'] ?? 30) }}">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="gl-default-range">Default Window (s)</label>
                            <input type="number" class="form-control" id="gl-default-range" name="default_range" min="300" max="2592000"
                                   value="{{ old('default_range', $settings['default_range'] ?? 3600) }}">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="gl-default-limit">Default Page Size</label>
                            <input type="number" class="form-control" id="gl-default-limit" name="default_limit" min="10" max="250"
                                   value="{{ old('default_limit', $settings['default_limit'] ?? 50) }}">
                        </div>
                    </div>
                </div>

                <div class="checkbox">
                    <label>
                        <input type="checkbox" id="gl-verify-ssl" name="verify_ssl" value="1"
                               {{ old('verify_ssl', $settings['verify_ssl'] ?? true) ? 'checked' : '' }}>
                        Verify TLS certificates (uncheck only for lab self-signed certificates)
                    </label>
                </div>
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading"><strong>Device Matching &amp; Streams</strong></div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="gl-source-field">Graylog Source Field</label>
                            <input type="text" class="form-control" id="gl-source-field" name="source_field"
                                   value="{{ old('source_field', $settings['source_field'] ?? 'source') }}" placeholder="source">
                        </div>
                    </div>
                    <div class="col-md-8">
                        <div class="form-group">
                            <label for="gl-default-streams">Default Stream IDs (comma-separated, optional)</label>
                            <input type="text" class="form-control" id="gl-default-streams" name="default_streams"
                                   value="{{ old('default_streams', $settings['default_streams'] ?? '') }}"
                                   placeholder="Leave blank to search all permitted streams">
                        </div>
                    </div>
                </div>

                <div class="checkbox" style="margin-bottom: 14px;">
                    <label>
                        <input type="checkbox" name="match_any_address" value="1"
                               {{ old('match_any_address', $settings['match_any_address'] ?? false) ? 'checked' : '' }}>
                        Match any discovered device IPv4/IPv6 address and <code>gl2_remote_ip</code>
                    </label>
                    <p class="help-block" style="margin-top: 4px; margin-bottom: 0;">
                        <strong>Warning:</strong> If a syslog relay is monitored in LibreNMS, enabling this option can expose relayed logs from other devices to anyone who can view the relay device. Leave disabled unless required.
                    </p>
                </div>

                <div class="form-group">
                    <label for="gl-device-map">Device Map Override (JSON)</label>
                    <textarea class="form-control" id="gl-device-map" name="device_map" rows="3"
                              style="font-family: monospace;">{{ old('device_map', $settings['device_map'] ?? '{}') }}</textarea>
                    <p class="help-block">Optional map of LibreNMS <code>device_id</code> or <code>hostname</code> to Graylog source name(s), e.g. <code>{"42":"fw-edge-01","sw1.local":["sw1","10.0.0.1"]}</code>.</p>
                </div>
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center;">
                <strong>Custom Quick Filter Pills</strong>
                <button type="button" class="btn btn-success btn-xs" id="gl-add-filter-btn">
                    <i class="fa fa-plus" aria-hidden="true"></i> Add Filter
                </button>
            </div>
            <div class="panel-body">
                <div class="checkbox" style="margin-top: 0; margin-bottom: 12px;">
                    <label>
                        <input type="checkbox" name="show_builtin_filters" value="1"
                               {{ old('show_builtin_filters', $settings['show_builtin_filters'] ?? true) ? 'checked' : '' }}>
                        Show built-in OS-aware quick filters alongside custom filters
                    </label>
                </div>

                @php
                    $customFilters = old('custom_filters', $settings['custom_filters'] ?? []);
                    if (! is_array($customFilters)) {
                        $customFilters = [];
                    }
                @endphp

                <div class="table-responsive">
                    <table class="table table-condensed" id="gl-custom-filters-table" style="margin-bottom: 6px;">
                        <thead>
                            <tr>
                                <th style="width: 180px;">Label</th>
                                <th>Lucene Query</th>
                                <th style="width: 135px;">Max Severity</th>
                                <th style="width: 150px;">OS Scope</th>
                                <th style="width: 40px;"></th>
                            </tr>
                        </thead>
                        <tbody id="gl-custom-filters-body">
                            @foreach ($customFilters as $i => $cf)
                                <tr>
                                    <td>
                                        <input type="text" class="form-control input-sm" name="custom_filters[{{ $i }}][label]"
                                               value="{{ $cf['label'] ?? '' }}" placeholder="e.g. No Flash Noise" maxlength="60">
                                    </td>
                                    <td>
                                        <input type="text" class="form-control input-sm" name="custom_filters[{{ $i }}][query]"
                                               value="{{ $cf['query'] ?? '' }}" placeholder='e.g. NOT "flashManager"' style="font-family: monospace;">
                                    </td>
                                    <td>
                                        @php
                                            $cfLvl = isset($cf['level']) && $cf['level'] !== '' ? (string) $cf['level'] : '';
                                        @endphp
                                        <select class="form-control input-sm" name="custom_filters[{{ $i }}][level]">
                                            <option value="" {{ $cfLvl === '' ? 'selected' : '' }}>Any</option>
                                            <option value="2" {{ $cfLvl === '2' ? 'selected' : '' }}>&le; 2 Critical</option>
                                            <option value="3" {{ $cfLvl === '3' ? 'selected' : '' }}>&le; 3 Error</option>
                                            <option value="4" {{ $cfLvl === '4' ? 'selected' : '' }}>&le; 4 Warning</option>
                                            <option value="5" {{ $cfLvl === '5' ? 'selected' : '' }}>&le; 5 Event/Notice</option>
                                            <option value="6" {{ $cfLvl === '6' ? 'selected' : '' }}>&le; 6 Info</option>
                                            <option value="7" {{ $cfLvl === '7' ? 'selected' : '' }}>&le; 7 Debug</option>
                                        </select>
                                    </td>
                                    <td>
                                        <input type="text" class="form-control input-sm" name="custom_filters[{{ $i }}][os]"
                                               value="{{ $cf['os'] ?? '' }}" placeholder="* or aos7,aos8">
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-danger btn-xs gl-rm-filter-btn" title="Remove">&times;</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="help-block" style="margin-bottom: 0;">
                    Leave <strong>OS Scope</strong> blank or <code>*</code> to show on all devices, or enter comma-separated LibreNMS OS names (e.g. <code>aos7,aos8</code>, <code>fortigate</code>, <code>routeros</code>). Saved in LibreNMS DB and preserved across plugin upgrades.
                </p>
            </div>
        </div>

        <div style="margin-bottom: 24px;">
            <button type="submit" class="btn btn-primary">
                <i class="fa fa-save" aria-hidden="true"></i> Save Settings
            </button>
            <button type="button" class="btn btn-default" id="gl-test-btn" style="margin-left: 8px;">
                <i class="fa fa-plug" aria-hidden="true"></i> Test Connection
            </button>
        </div>
    </form>
</div>

<script>
(function () {
    var addFilterBtn = document.getElementById('gl-add-filter-btn');
    var filtersBody = document.getElementById('gl-custom-filters-body');
    var nextFilterIdx = filtersBody ? filtersBody.querySelectorAll('tr').length : 0;

    if (filtersBody) {
        filtersBody.addEventListener('click', function (ev) {
            if (ev.target && ev.target.classList.contains('gl-rm-filter-btn')) {
                var tr = ev.target.closest('tr');
                if (tr) tr.remove();
            }
        });
    }

    if (addFilterBtn && filtersBody) {
        addFilterBtn.addEventListener('click', function () {
            var i = nextFilterIdx++;
            var tr = document.createElement('tr');
            tr.innerHTML =
                '<td><input type="text" class="form-control input-sm" name="custom_filters[' + i + '][label]" placeholder="e.g. No Flash Noise" maxlength="60"></td>' +
                '<td><input type="text" class="form-control input-sm" name="custom_filters[' + i + '][query]" placeholder="e.g. NOT &quot;flashManager&quot;" style="font-family: monospace;"></td>' +
                '<td><select class="form-control input-sm" name="custom_filters[' + i + '][level]">' +
                    '<option value="">Any</option>' +
                    '<option value="2">&le; 2 Critical</option>' +
                    '<option value="3">&le; 3 Error</option>' +
                    '<option value="4">&le; 4 Warning</option>' +
                    '<option value="5">&le; 5 Event/Notice</option>' +
                    '<option value="6">&le; 6 Info</option>' +
                    '<option value="7">&le; 7 Debug</option>' +
                '</select></td>' +
                '<td><input type="text" class="form-control input-sm" name="custom_filters[' + i + '][os]" placeholder="* or aos7,aos8"></td>' +
                '<td class="text-center"><button type="button" class="btn btn-danger btn-xs gl-rm-filter-btn" title="Remove">&times;</button></td>';
            filtersBody.appendChild(tr);
        });
    }

    var btn = document.getElementById('gl-test-btn');
    var box = document.getElementById('gl-test-result');
    if (!btn || !box) return;

    btn.addEventListener('click', function () {
        btn.disabled = true;
        box.style.display = 'block';
        box.className = 'alert alert-info';
        box.textContent = 'Testing connection to Graylog 7 API...';

        var body = new URLSearchParams();
        body.append('_token', '{{ csrf_token() }}');
        body.append('url', document.getElementById('gl-url').value);
        body.append('token', document.getElementById('gl-token').value);
        body.append('access_mode', document.getElementById('gl-access-mode').value);
        body.append('timeout', document.getElementById('gl-timeout').value);
        body.append('verify_ssl', document.getElementById('gl-verify-ssl').checked ? '1' : '0');

        fetch('{{ route('graylog_plugin.settings.test') }}', {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data.ok) {
                box.className = 'alert alert-success';
                box.textContent = 'Connected to Graylog ' + (data.version || 'unknown')
                    + ' (' + (data.hostname || 'node') + ') — '
                    + (data.streams_count || 0) + ' stream(s), Search API: '
                    + (data.search_api_ok ? 'OK' : 'Unavailable')
                    + ', Mode: ' + (data.access_mode || 'read_only');
            } else {
                box.className = 'alert alert-danger';
                box.textContent = 'Connection failed: ' + (data.error || 'Unknown error');
            }
        })
        .catch(function (err) {
            box.className = 'alert alert-danger';
            box.textContent = 'Connection error: ' + err.message;
        })
        .finally(function () {
            btn.disabled = false;
        });
    });
})();
</script>
@endsection
