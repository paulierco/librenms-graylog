@once
@include('graylog_plugin::hooks.styles')
@endonce
@php
    $glPortCardId = 'gl-port-tab-'.(int) $port->port_id;
@endphp
<div class="gl-wrap">
    <div class="panel panel-default" id="{{ $glPortCardId }}" data-url="{{ $dataUrl }}" data-logs-url="{{ $logsUrl ?? '' }}">
        <div class="panel-heading">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                <strong><i class="fa fa-file-text-o" aria-hidden="true"></i> {{ $title }}</strong>
                @if (! empty($logsUrl))
                    <a href="{{ $logsUrl }}" class="btn btn-default btn-xs">Open in Graylog tab</a>
                @endif
            </div>
        </div>
        <div class="panel-body" data-role="body" style="padding:10px 14px;">
            <span class="text-muted" style="font-size:12px;">Loading port logs&hellip;</span>
        </div>
    </div>
</div>
<script>
(function () {
    var card = document.getElementById(@json($glPortCardId));
    if (!card) return;
    var body = card.querySelector('[data-role="body"]');
    var dataUrl = card.getAttribute('data-url');
    if (!body || !dataUrl) return;

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function pad2(n) { return (n < 10 ? '0' : '') + n; }
    function formatTs(iso) {
        if (!iso) return '';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return String(iso);
        return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate())
            + ' ' + pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds());
    }

    function sevClass(level) {
        if (level === null || level === undefined) return 'gl-sev-unk';
        if (level <= 3) return 'gl-sev-err';
        if (level === 4) return 'gl-sev-warn';
        return level <= 6 ? 'gl-sev-info' : 'gl-sev-debug';
    }

    function renderMessage(cls, text) {
        body.innerHTML = '<div class="text-muted" style="font-size:12px;"><span class="label ' + esc(cls) + '">' + esc(text) + '</span></div>';
    }

    function toggleRow(tr) {
        var msg = tr.querySelector('.gl-port-msg');
        if (!msg) return;
        var expanded = tr.getAttribute('aria-expanded') === 'true';
        if (expanded) {
            tr.setAttribute('aria-expanded', 'false');
            msg.style.display = '-webkit-box';
            msg.style.webkitLineClamp = '3';
            msg.style.overflow = 'hidden';
        } else {
            tr.setAttribute('aria-expanded', 'true');
            msg.style.display = 'block';
            msg.style.webkitLineClamp = 'unset';
            msg.style.overflow = 'visible';
        }
    }

    function renderOk(d) {
        var s = d.summary || {};
        var scope = s.scope_label ? ' <span class="text-muted gl-hint">(' + esc(s.scope_label) + ')</span>' : '';
        var html = '<div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:10px;font-size:12px;">'
            + '<span class="label ' + (s.link_down > 0 ? 'label-danger' : 'label-default') + '">Link down: ' + Number(s.link_down || 0).toLocaleString() + '</span>'
            + '<span class="label ' + (s.mac_moves > 0 ? 'label-warning' : 'label-default') + '">MAC moves: ' + Number(s.mac_moves || 0).toLocaleString() + '</span>'
            + '<span class="label ' + (s.errors > 0 ? 'label-danger' : 'label-default') + '">Errors: ' + Number(s.errors || 0).toLocaleString() + '</span>'
            + scope
            + '</div>';

        var rows = Array.isArray(d.rows) ? d.rows : [];
        html += '<div class="table-responsive"><table class="table table-condensed table-hover gl-stripes" style="table-layout:fixed;width:100%;min-width:420px;">'
            + '<thead><tr><th style="width:140px;">Time</th><th style="width:95px;">Event</th><th>Message</th></tr></thead><tbody>';
        rows.forEach(function (r) {
            var ev = r.event_label || r.normalized_event || '';
            var evCell = ev ? '<span class="gl-ev-tag">' + esc(ev) + '</span>' : '<span class="gl-sev-badge ' + sevClass(r.level) + '">' + esc(r.level_name || 'Unknown') + '</span>';
            var sevKey = (r.level !== null && r.level !== undefined) ? (r.level <= 3 ? 'err' : (r.level === 4 ? 'warn' : (r.level <= 6 ? 'info' : 'debug'))) : 'unknown';
            html += '<tr class="gl-row" data-sev="' + sevKey + '" tabindex="0" role="button" aria-expanded="false">'
                + '<td style="white-space:nowrap;font-size:11px;overflow:hidden;text-overflow:ellipsis;" title="' + esc(r.timestamp || '') + '">' + esc(formatTs(r.timestamp || '')) + '</td>'
                + '<td style="overflow:hidden;text-overflow:ellipsis;">' + evCell + '</td>'
                + '<td><div class="gl-msg-cell gl-port-msg" style="display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere;word-break:break-word;">' + esc(r.message || '') + '</div></td>'
                + '</tr>';
        });
        html += '</tbody></table></div>';
        body.innerHTML = html;

        body.querySelectorAll('tr.gl-row').forEach(function (tr) {
            tr.addEventListener('click', function () { toggleRow(tr); });
            tr.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter' || ev.key === ' ') {
                    ev.preventDefault();
                    toggleRow(tr);
                }
            });
        });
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
            if (d.status === 'no_port_name') {
                renderMessage('label-default', d.message || 'This port has no name to search for');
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
