@php
    $knownRanges = [900, 3600, 21600, 86400, 604800];
    $rangeInt = (int) $defaultRange;
    $hasCustomPreset = ! in_array($rangeInt, $knownRanges, true);
    $humanRange = static function (int $sec): string {
        if ($sec % 86400 === 0) {
            $d = intdiv($sec, 86400);

            return $d === 1 ? 'Last day' : "Last {$d} days";
        }
        if ($sec % 3600 === 0) {
            $h = intdiv($sec, 3600);

            return $h === 1 ? 'Last hour' : "Last {$h} hours";
        }
        $m = max(1, (int) round($sec / 60));

        return $m === 1 ? 'Last 1 minute' : "Last {$m} minutes";
    };
    $selRangeVal = ! empty($initialFrom) ? 'custom' : (string) $rangeInt;
@endphp

{{-- Row 1: Single Search Row (no "More" menu) --}}
<div class="gl-dt-search-row">
    <form id="gl-search-form" class="gl-dt-search-form">
        <input type="text" id="gl-query" list="gl-query-suggest" class="form-control input-sm" value="{{ $initialQuery ?? '' }}"
               aria-label="Search logs"
               placeholder="Search this device's logs, for example: port 1/1/48">
        <datalist id="gl-query-suggest"></datalist>
        <button type="submit" class="btn btn-primary btn-sm">Search</button>
    </form>

    <select id="gl-range-select" class="form-control input-sm gl-dt-range-sel" aria-label="Time range">
        <option value="900" {{ $selRangeVal === '900' ? 'selected' : '' }}>Last 15 min</option>
        <option value="3600" {{ $selRangeVal === '3600' ? 'selected' : '' }}>Last hour</option>
        <option value="21600" {{ $selRangeVal === '21600' ? 'selected' : '' }}>Last 6 hours</option>
        <option value="86400" {{ $selRangeVal === '86400' ? 'selected' : '' }}>Last 24 hours</option>
        <option value="604800" {{ $selRangeVal === '604800' ? 'selected' : '' }}>Last 7 days</option>
        @if ($hasCustomPreset)
            <option value="{{ $rangeInt }}" {{ $selRangeVal === (string) $rangeInt ? 'selected' : '' }}>{{ $humanRange($rangeInt) }}</option>
        @endif
        <option value="custom" {{ $selRangeVal === 'custom' ? 'selected' : '' }}>Choose dates</option>
    </select>

    <button type="button" id="gl-live-btn" class="btn btn-default btn-sm gl-dt-live-btn" aria-pressed="false" title="Automatically refresh logs without closing open rows">Live: off</button>

    <div class="gl-dt-dd-wrap" id="gl-export-wrap">
        <button type="button" id="gl-export-btn" class="btn btn-default btn-sm" aria-haspopup="true" aria-expanded="false">
            Export <span class="caret"></span>
        </button>
        <div id="gl-export-menu" class="gl-dt-dd-menu" style="display:none;" role="menu">
            <a id="gl-export-csv" href="#" class="gl-dt-dd-item" role="menuitem"><i class="fa fa-download" aria-hidden="true"></i> Export CSV</a>
            <a id="gl-export-json" href="#" class="gl-dt-dd-item" role="menuitem"><i class="fa fa-file-code-o" aria-hidden="true"></i> Export JSON</a>
        </div>
    </div>

    <button type="button" id="gl-copy-link-btn" class="btn btn-default btn-sm" title="Copy shareable link to this search">Share link</button>
</div>

{{-- On-demand Custom Date/Time Range Bar (uses the active timezone; requests stay in UTC) --}}
<div id="gl-abs-bar" class="well well-sm" style="display:{{ ! empty($initialFrom) ? 'flex' : 'none' }};flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px;padding:7px 10px;">
    <strong style="font-size:12px;" id="gl-abs-tz-label">Choose dates (Local time):</strong>
    <input type="datetime-local" id="gl-abs-from" class="form-control input-sm" style="width:auto;display:inline-block;" aria-label="Start date and time">
    <span class="text-muted">&rarr;</span>
    <input type="datetime-local" id="gl-abs-to" class="form-control input-sm" style="width:auto;display:inline-block;" aria-label="End date and time">
    <button type="button" id="gl-abs-apply" class="btn btn-primary btn-xs">Apply</button>
    <button type="button" id="gl-abs-reset" class="btn btn-default btn-xs">Reset to Last hour</button>
</div>

{{-- Row 2: Active Filter Chips + Clear all + Saved searches + Quick Diagnosis + Open in Graylog --}}
<div class="gl-dt-filters-row" id="gl-filters-bar">
    <span class="text-muted">Filters:</span>
    <span id="gl-active-chips" style="display:inline-flex;flex-wrap:wrap;gap:6px;align-items:center;"></span>
    <button type="button" id="gl-clear-btn" class="gl-dt-link-btn" style="display:none;">Clear all</button>
    <button type="button" id="gl-bookmark-btn" class="gl-dt-link-btn">Save this search</button>

    <div class="gl-dt-tools-right">
        <div class="gl-dt-dd-wrap" id="gl-saved-wrap">
            <button type="button" id="gl-saved-btn" class="btn btn-default btn-xs" aria-haspopup="true" aria-expanded="false">
                <i class="fa fa-bookmark-o" aria-hidden="true"></i> Saved searches <span class="caret"></span>
            </button>
            <div id="gl-saved-menu" class="gl-dt-dd-menu" style="display:none;" role="menu">
                <div class="gl-dt-dd-head">From Settings</div>
                <div id="gl-settings-filters-list">
                    @foreach (($quickFilters ?? []) as $qf)
                        <button type="button" class="gl-dt-dd-item gl-saved-qf"
                                data-qf-query="{{ $qf['query'] }}"
                                data-qf-level="{{ $qf['level'] !== null ? (string) $qf['level'] : '' }}">{{ $qf['label'] }}</button>
                    @endforeach
                </div>
                <div class="gl-dt-dd-sep"></div>
                <div class="gl-dt-dd-head">Saved in this browser</div>
                <div id="gl-bookmarks-list"><div class="gl-facet-na">No saved searches yet.</div></div>
            </div>
        </div>

        <button type="button" id="gl-ai-btn" class="btn btn-default btn-xs" title="Read-only diagnosis using redacted logs and timeline">
            <i class="fa fa-stethoscope" aria-hidden="true"></i> {{ ! empty($hasLocalLlm) ? 'AI Investigation' : 'Quick Diagnosis' }}
        </button>

        <a id="gl-deep-link" href="{{ ($publicUrl ?? '') !== '' ? $publicUrl : '#' }}" target="_blank" rel="noopener noreferrer"
           class="gl-dt-link-btn" style="{{ ($publicUrl ?? '') === '' ? 'display:none;' : '' }}">
            Open in Graylog <i class="fa fa-external-link" aria-hidden="true"></i>
        </a>
    </div>
</div>
