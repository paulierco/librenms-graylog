@extends('layouts.librenmsv1')

@section('title', 'Graylog — Settings')

@section('content')
@include('graylog_plugin::hooks.styles')
@php
    $advError = $errors->has('timeout') || $errors->has('cache_ttl') || $errors->has('default_range') || $errors->has('default_limit');
    $currentMode = old('access_mode', $settings['access_mode'] ?? 'read_only');
    $savedStreamList = (string) old('default_streams', $settings['default_streams'] ?? '');
    $hadOldStreamList = old('default_streams_mode') === 'list';
    $oldStreamIds = $hadOldStreamList ? (array) old('default_streams_ids', []) : null;
    $useStreamList = ! empty($streamsLoaded);
@endphp
<div class="container-fluid gl-wrap" style="max-width:980px;">
    @include('graylog_plugin::partials.nav', ['active' => 'settings'])

    <div class="gl-head">
        <h3><i class="fa fa-cog gl-head-icon" aria-hidden="true"></i> Settings</h3>
    </div>

    @if (session('status'))
        <div class="alert alert-success" role="status">{{ session('status') }}</div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger" role="alert">
            <ul style="margin-bottom:0;">
                @foreach ($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div id="gl-test-result" class="alert" style="display:none;" role="status"></div>

    <form method="POST" action="{{ route('graylog_plugin.settings.save') }}" id="gl-settings-form">
        @csrf

        {{-- Section 1: Connection --}}
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Connection</strong></div>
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
                            <p class="help-block">Used for <em>Open in Graylog</em> links when different from the internal URL.</p>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="gl-token">Graylog API Access Token</label>
                            <input type="password" class="form-control" id="gl-token" name="token" value=""
                                   autocomplete="new-password"
                                   placeholder="{{ $hasToken ? 'Leave blank to keep the saved token' : 'Paste Graylog API token' }}">
                            <p class="help-block">
                                @if ($hasToken)
                                    The token is never shown. Leave this field blank to keep the saved token.
                                @else
                                    Created in Graylog under <strong>System → Users &amp; Teams → Edit tokens</strong>. Stored encrypted at rest.
                                @endif
                                @if ($hasDbToken)
                                    <label style="font-weight:normal;margin-left:8px;">
                                        <input type="checkbox" name="clear_token" value="1"> Clear saved token
                                    </label>
                                @endif
                            </p>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="gl-access-mode">Plugin Access Mode</label>
                            <select class="form-control" id="gl-access-mode" name="access_mode">
                                <option value="read_only" {{ $currentMode === 'read_only' ? 'selected' : '' }}>
                                    Read-Only (Recommended — search, charts, fleet audits only)
                                </option>
                                <option value="read_write" {{ $currentMode === 'read_write' ? 'selected' : '' }}>
                                    Read-Write (Allows admins to manage streams, inputs, and stream rules)
                                </option>
                            </select>
                            <p class="help-block">Write endpoints stay blocked on the server when set to <code>read_only</code>.</p>
                        </div>
                    </div>
                </div>

                <div class="checkbox" style="margin-bottom:10px;">
                    <label>
                        <input type="checkbox" id="gl-verify-ssl" name="verify_ssl" value="1"
                               {{ old('verify_ssl', $settings['verify_ssl'] ?? true) ? 'checked' : '' }}>
                        Verify TLS certificates (uncheck only for lab self-signed certificates)
                    </label>
                </div>

                <details id="gl-settings-advanced" class="gl-dt-details" style="margin-top:8px;" {{ $advError ? 'open' : '' }}>
                    <summary>
                        <span>Advanced</span>
                        <span class="text-muted" aria-hidden="true">&#9662;</span>
                    </summary>
                    <div class="gl-dt-details-body">
                        <div class="row">
                            <div class="col-sm-6 col-md-3">
                                <div class="form-group {{ $errors->has('timeout') ? 'has-error' : '' }}" style="margin-bottom:0;">
                                    <label for="gl-timeout">HTTP Timeout (s)</label>
                                    <input type="number" class="form-control" id="gl-timeout" name="timeout" min="2" max="30"
                                           value="{{ old('timeout', $settings['timeout'] ?? 10) }}">
                                </div>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <div class="form-group {{ $errors->has('cache_ttl') ? 'has-error' : '' }}" style="margin-bottom:0;">
                                    <label for="gl-cache-ttl">Cache TTL (s)</label>
                                    <input type="number" class="form-control" id="gl-cache-ttl" name="cache_ttl" min="0" max="3600"
                                           value="{{ old('cache_ttl', $settings['cache_ttl'] ?? 30) }}">
                                </div>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <div class="form-group {{ $errors->has('default_range') ? 'has-error' : '' }}" style="margin-bottom:0;">
                                    <label for="gl-default-range">Default Time Range (s)</label>
                                    <input type="number" class="form-control" id="gl-default-range" name="default_range" min="300" max="2592000"
                                           value="{{ old('default_range', $settings['default_range'] ?? 3600) }}">
                                </div>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <div class="form-group {{ $errors->has('default_limit') ? 'has-error' : '' }}" style="margin-bottom:0;">
                                    <label for="gl-default-limit">Rows per Page</label>
                                    <input type="number" class="form-control" id="gl-default-limit" name="default_limit" min="10" max="250"
                                           value="{{ old('default_limit', $settings['default_limit'] ?? 50) }}">
                                </div>
                            </div>
                        </div>
                    </div>
                </details>
            </div>
        </div>

        {{-- Section 2: Devices and streams --}}
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Devices and streams</strong></div>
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
                            <label for="gl-default-streams">Default Streams (optional)</label>
                            @if ($useStreamList)
                                <input type="hidden" name="default_streams_mode" value="list">
                                <div id="gl-streams-checklist" style="max-height:190px;overflow-y:auto;border:1px solid var(--gl-border);border-radius:var(--gl-radius-sm);padding:8px 10px;background:var(--gl-stripe);">
                                    @forelse (($streamChoices ?? []) as $sc)
                                        @php
                                            $isChecked = is_array($oldStreamIds)
                                                ? in_array($sc['id'], $oldStreamIds, true)
                                                : ! empty($sc['checked']);
                                        @endphp
                                        <div class="checkbox" style="margin:3px 0;">
                                            <label>
                                                <input type="checkbox" name="default_streams_ids[]" value="{{ $sc['id'] }}" {{ $isChecked ? 'checked' : '' }}>
                                                <strong>{{ $sc['title'] }}</strong>
                                                @if (! empty($sc['missing']))
                                                    <span class="label label-warning" style="margin-left:4px;">Not found in Graylog</span>
                                                @else
                                                    <code style="margin-left:4px;font-size:10px;">{{ $sc['id'] }}</code>
                                                @endif
                                            </label>
                                        </div>
                                    @empty
                                        <div class="text-muted" style="font-size:12px;">No streams returned by Graylog. Leave empty to search all permitted streams.</div>
                                    @endforelse
                                </div>
                                <p class="help-block" style="margin-bottom:0;">Leave all unchecked to search all permitted streams. Saved streams that Graylog does not return stay checked as <em>Not found in Graylog</em> until you uncheck them.</p>
                            @else
                                <input type="hidden" name="default_streams_mode" value="text">
                                <input type="text" class="form-control" id="gl-default-streams" name="default_streams"
                                       value="{{ $savedStreamList }}"
                                       placeholder="Leave blank to search all permitted streams (comma-separated IDs)">
                                <p class="help-block" style="margin-bottom:0;">
                                    @if (! empty($streamsError))
                                        Could not load stream names from Graylog ({{ $streamsError }}). Using text field so saved stream IDs are preserved.
                                    @else
                                        Connect to Graylog above to pick streams by name, or enter comma-separated stream IDs.
                                    @endif
                                </p>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="checkbox" style="margin-bottom:12px;">
                    <label>
                        <input type="checkbox" name="match_any_address" value="1"
                               {{ old('match_any_address', $settings['match_any_address'] ?? false) ? 'checked' : '' }}>
                        Match any discovered device IPv4/IPv6 address and <code>gl2_remote_ip</code>
                    </label>
                    <p class="help-block" style="margin-top:4px;margin-bottom:0;">
                        <strong>Warning:</strong> If a syslog relay is monitored in LibreNMS, enabling this option can expose relayed logs from other devices to anyone who can view the relay device. Leave disabled unless required.
                    </p>
                </div>

                <p class="help-block" style="margin-bottom:0;">
                    Manual device name mappings are managed on the <a href="{{ route('graylog_plugin.identity') }}"><strong>Identity</strong></a> page so saving Settings never overwrites them. <code>GRAYLOG_PLUGIN_DEVICE_MAP</code> in <code>.env</code> is still supported as a fallback.
                </p>
            </div>
        </div>

        {{-- Section 3: Saved searches --}}
        <div class="panel panel-default">
            <div class="panel-heading">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                    <strong>Saved searches</strong>
                    <button type="button" class="btn btn-success btn-xs" id="gl-add-filter-btn">
                        <i class="fa fa-plus" aria-hidden="true"></i> Add search
                    </button>
                </div>
            </div>
            <div class="panel-body">
                <div class="checkbox" style="margin-top:0;margin-bottom:12px;">
                    <label>
                        <input type="checkbox" name="show_builtin_filters" value="1"
                               {{ old('show_builtin_filters', $settings['show_builtin_filters'] ?? true) ? 'checked' : '' }}>
                        Show built-in OS-aware quick searches alongside custom saved searches
                    </label>
                </div>

                @php
                    $customFilters = old('custom_filters', $settings['custom_filters'] ?? []);
                    if (! is_array($customFilters)) {
                        $customFilters = [];
                    }
                @endphp

                <div class="table-responsive">
                    <table class="table table-condensed" id="gl-custom-filters-table" style="margin-bottom:6px;">
                        <thead>
                            <tr>
                                <th style="width:180px;">Label</th>
                                <th>Query</th>
                                <th style="width:140px;">Max Severity</th>
                                <th style="width:145px;">OS Scope</th>
                                <th style="width:40px;"></th>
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
                                               value="{{ $cf['query'] ?? '' }}" placeholder='e.g. NOT "flashManager"' style="font-family:monospace;">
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
                                        <button type="button" class="btn btn-danger btn-xs gl-rm-filter-btn" title="Remove" aria-label="Remove saved search">&times;</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="help-block" style="margin-bottom:0;">
                    Leave <strong>OS Scope</strong> blank or <code>*</code> to show on all devices, or enter comma-separated LibreNMS OS names (e.g. <code>aos7,aos8</code>, <code>fortigate</code>, <code>routeros</code>). Shown under <strong>Saved searches</strong> on the Device Graylog tab.
                </p>
            </div>
        </div>

        <div style="margin-bottom:24px;">
            <button type="submit" class="btn btn-primary">
                <i class="fa fa-save" aria-hidden="true"></i> Save Settings
            </button>
            <button type="button" class="btn btn-default" id="gl-test-btn" style="margin-left:8px;">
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
                '<td class="text-center"><button type="button" class="btn btn-danger btn-xs gl-rm-filter-btn" title="Remove" aria-label="Remove saved search">&times;</button></td>';
            filtersBody.appendChild(tr);
        });
    }

    var settingsForm = document.getElementById('gl-settings-form');
    var advDetails = document.getElementById('gl-settings-advanced');
    if (settingsForm && advDetails) {
        settingsForm.addEventListener('invalid', function (ev) {
            if (ev.target && advDetails.contains(ev.target)) {
                advDetails.open = true;
                setTimeout(function () { try { ev.target.focus(); } catch (e) {} }, 0);
            }
        }, true);
    }

    var btn = document.getElementById('gl-test-btn');
    var box = document.getElementById('gl-test-result');
    if (!btn || !box) return;

    btn.addEventListener('click', function () {
        btn.disabled = true;
        box.style.display = 'block';
        box.className = 'alert alert-info';
        box.textContent = 'Testing connection to Graylog API...';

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
