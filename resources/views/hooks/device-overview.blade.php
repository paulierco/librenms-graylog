@once
@include('graylog_plugin::hooks.styles')
@endonce
@php
    $glCardId = 'gl-overview-card-'.(int) $device->device_id;
@endphp
<div class="gl-wrap" style="margin-top:0;">
    <div class="panel panel-default" id="{{ $glCardId }}" data-url="{{ $dataUrl }}" data-logs-url="{{ $logsUrl ?? '' }}">
        <div class="panel-heading">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                <strong><i class="fa fa-file-text-o" aria-hidden="true"></i> {{ $title }}</strong>
                @if (! empty($logsUrl))
                    <a href="{{ $logsUrl }}" class="btn btn-default btn-xs">Open logs</a>
                @endif
            </div>
        </div>
        <div class="panel-body" data-role="body" style="padding:10px 14px;">
            <span class="text-muted" style="font-size:12px;">Loading Graylog summary&hellip;</span>
        </div>
    </div>
</div>
<script>
(function () {
    var card = document.getElementById(@json($glCardId));
    if (!card) return;
    var body = card.querySelector('[data-role="body"]');
    var dataUrl = card.getAttribute('data-url');
    if (!body || !dataUrl) return;

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function renderMessage(cls, text) {
        body.innerHTML = '<div class="text-muted" style="font-size:12px;"><span class="label ' + esc(cls) + '">' + esc(text) + '</span></div>';
    }

    function renderOk(d) {
        var errCls = d.errors > 0 ? ' is-err' : '';
        var warnCls = d.warnings > 0 ? ' is-warn' : '';
        var html = '<div class="gl-kpis" style="margin-bottom:10px;grid-template-columns:repeat(3,minmax(0,1fr));">';
        html += '<div class="gl-kpi' + errCls + '"><div class="gl-kpi-label">Errors</div><div class="gl-kpi-value">' + Number(d.errors).toLocaleString() + '</div></div>';
        html += '<div class="gl-kpi' + warnCls + '"><div class="gl-kpi-label">Warnings</div><div class="gl-kpi-value">' + Number(d.warnings).toLocaleString() + '</div></div>';
        html += '<div class="gl-kpi"><div class="gl-kpi-label">Last log</div><div class="gl-kpi-value" style="font-size:15px;" title="' + esc(d.last_log_iso || '') + '">' + esc(d.last_log_human || '—') + '</div></div>';
        html += '</div>';

        var errs = Array.isArray(d.recent_errors) ? d.recent_errors : [];
        if (!errs.length) {
            html += '<div class="text-muted" style="font-size:12px;">No errors</div>';
        } else {
            html += '<div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.4px;margin-bottom:4px;" class="text-muted">Latest errors</div>';
            html += '<ul style="list-style:none;margin:0;padding:0;">';
            errs.forEach(function (item) {
                var fullMsg = String(item.message || '');
                var titleMsg = fullMsg.slice(0, 500);
                var inner = '<span class="gl-sev-badge gl-sev-err" style="margin-right:6px;">' + esc(item.age || item.timestamp || 'Error') + '</span>'
                    + '<span class="gl-msg-cell" style="display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere;word-break:break-word;" title="' + esc(titleMsg) + '">' + esc(fullMsg) + '</span>';
                html += '<li style="padding:5px 0;border-top:1px solid var(--gl-rule);font-size:12px;">'
                    + (item.url
                        ? '<a href="' + esc(item.url) + '" style="display:block;color:inherit;text-decoration:none;">' + inner + '</a>'
                        : '<div style="display:block;">' + inner + '</div>')
                    + '</li>';
            });
            html += '</ul>';
        }
        body.innerHTML = html;
    }

    fetch(dataUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        })
        .then(function (d) {
            if (!d || d.status === 'unavailable' || d.status === 'not_configured') {
                renderMessage('label-danger', 'Graylog is not available');
                return;
            }
            if (d.status === 'busy') {
                renderMessage('label-warning', d.message || 'Graylog is busy, try again');
                return;
            }
            if (d.status === 'ambiguous') {
                renderMessage('label-warning', 'Name not clear');
                return;
            }
            if (d.status === 'no_logs') {
                renderMessage('label-default', 'No logs in the last 24 hours');
                return;
            }
            renderOk(d);
        })
        .catch(function () {
            renderMessage('label-danger', 'Graylog is not available');
        });
})();
</script>
