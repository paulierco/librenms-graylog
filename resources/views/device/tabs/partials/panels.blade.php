<div id="gl-error-box" class="alert alert-danger" style="display: none;"></div>
<div id="gl-ambiguous-notice" class="alert alert-warning" style="display: none;"></div>

{{-- Read-Only Quick Diagnosis / AI Investigation Card (hidden until clicked) --}}
<div id="gl-ai-panel" class="panel panel-info" style="display: none;">
    <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center;">
        <span>
            <strong>
                <i class="fa fa-stethoscope" aria-hidden="true"></i>
                {{ ! empty($hasLocalLlm) ? 'AI Investigation' : 'Quick Diagnosis' }}
            </strong>
            <span class="label label-success" style="margin-left: 4px;">Read-Only</span>
            <span id="gl-ai-mode-badge" class="label label-default" style="margin-left: 4px;"></span>
            <span id="gl-ai-conf-badge" class="label label-warning" style="margin-left: 4px;"></span>
        </span>
        <button type="button" id="gl-ai-close" class="btn btn-default btn-xs" aria-label="Close panel">&times;</button>
    </div>
    <div class="panel-body" style="padding: 10px 14px;">
        <form id="gl-ai-form" class="input-group input-group-sm" style="margin-bottom: 10px;">
            <input type="text" id="gl-ai-question" class="form-control"
                   placeholder="Ask a read-only question (e.g. Why did this switch lose connectivity?)">
            <span class="input-group-btn">
                <button type="submit" class="btn btn-info">Analyze Evidence</button>
            </span>
        </form>
        <div id="gl-ai-output" class="text-muted" style="font-size: 12px;">Click Analyze Evidence to inspect bounded, redacted logs &amp; timeline.</div>
    </div>
</div>

{{-- Severity-Stacked Volume Histogram --}}
<div class="gl-histo-box">
    <div style="display: flex; flex-wrap: wrap; justify-content: space-between; font-size: 11px; margin-bottom: 6px; gap: 6px;">
        <span>
            <strong>Log Volume by Severity</strong>
            <span id="gl-summary-count" class="text-muted"></span>
        </span>
        <span id="gl-window-totals">
            <span style="color:#c9302c;">&#9632; Error (&le;3)</span> &nbsp;
            <span style="color:#b86b00;">&#9632; Warning (4)</span> &nbsp;
            <span style="color:#0b6b8a;">&#9632; Info/Debug (5-7)</span>
        </span>
    </div>
    <div id="gl-histogram" style="height: 80px; width: 100%;"></div>
</div>

{{-- Unified Incident Timeline Panel (toggled via Timeline button) --}}
<div id="gl-timeline-panel" class="panel panel-default" style="display: none;">
    <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center;">
        <strong><i class="fa fa-clock-o" aria-hidden="true"></i> Unified Incident Timeline (Graylog + LibreNMS Alerts + Eventlog)</strong>
        <span id="gl-timeline-counts" class="text-muted" style="font-size: 11px;"></span>
    </div>
    <div id="gl-timeline-body" class="panel-body" style="max-height: 540px; overflow-y: auto;">
        <div class="text-muted text-center">Loading correlated incident timeline…</div>
    </div>
</div>

{{-- Messages Table --}}
<div id="gl-messages-panel" class="panel panel-default">
    <div class="table-responsive">
        <table class="table table-condensed table-hover" style="margin-bottom: 0;">
            <thead>
                <tr>
                    <th style="width: 155px;" id="gl-ts-col-head">Timestamp (UTC)</th>
                    <th style="width: 92px;">Severity</th>
                    <th style="width: 145px;">Subsystem</th>
                    <th id="gl-col4-head" style="width: 105px;">Facility</th>
                    <th id="gl-msg-col-head">Message <span class="text-muted" style="font-weight: normal; font-size: 11px;">(click or press Enter on a row to inspect fields)</span></th>
                </tr>
            </thead>
            <tbody id="gl-tbody">
                <tr><td colspan="5" class="text-center text-muted" style="padding: 18px;">Loading Graylog 7 messages…</td></tr>
            </tbody>
        </table>
    </div>
    <div class="panel-footer" style="display: flex; justify-content: space-between; align-items: center;">
        <span id="gl-page-info" class="text-muted" style="font-size: 12px;">Page 1</span>
        <div class="btn-group btn-group-xs">
            <button type="button" id="gl-prev-btn" class="btn btn-default" disabled>&larr; Prev</button>
            <button type="button" id="gl-next-btn" class="btn btn-default" disabled>Next &rarr;</button>
        </div>
    </div>
</div>
