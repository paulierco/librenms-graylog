@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
@include('graylog_plugin::hooks.styles')

<div class="gl-wrap" id="gl-device-app"
     data-device-id="{{ (int) $device->device_id }}"
     data-device-url-base="{{ url('/device/'.(int) $device->device_id) }}"
     data-search-url="{{ route('graylog_plugin.device.search', ['device' => $device->device_id]) }}"
     data-timeline-url="{{ route('graylog_plugin.device.timeline', ['device' => $device->device_id]) }}"
     data-investigate-url="{{ route('graylog_plugin.device.investigate', ['device' => $device->device_id]) }}"
     data-export-url="{{ route('graylog_plugin.device.export', ['device' => $device->device_id]) }}"
     data-identity-url="{{ ! empty($isAdmin) ? route('graylog_plugin.identity') : '' }}"
     data-default-range="{{ $defaultRange }}"
     data-default-limit="{{ $defaultLimit }}"
     data-settings-limit="{{ $settingsDefaultLimit ?? $defaultLimit }}"
     data-initial-q="{{ $initialQuery ?? '' }}"
     data-initial-from="{{ $initialFrom ?? '' }}"
     data-initial-to="{{ $initialTo ?? '' }}"
     data-initial-level="{{ $initialLevel ?? '' }}"
     data-initial-stream="{{ $initialStream ?? '' }}"
     data-initial-view="{{ $initialView ?? 'raw' }}"
     data-initial-port="{{ (int) ($selectedPortId ?? 0) }}"
     data-ports-json='@json($devicePorts ?? [])'
     data-quick-filters-json='@json($quickFilters ?? [])'
     data-event-catalog-json='@json($eventCatalog ?? [])'
     data-public-url="{{ $publicUrl ?? '' }}"
     data-csrf="{{ csrf_token() }}">

    @if (! $configured)
        <div class="gl-empty">
            <div class="gl-empty-icon"><i class="fa fa-plug" aria-hidden="true"></i></div>
            <div>
                <div class="gl-empty-title">Graylog isn't connected yet</div>
                <div class="gl-empty-body">Logs appear here once the Graylog URL and API token are set.{{ empty($isAdmin) ? ' Ask a LibreNMS administrator to set it up.' : '' }}</div>
                @if (! empty($isAdmin))
                    <div class="gl-empty-action"><a href="{{ route('graylog_plugin.settings') }}" class="btn btn-default btn-xs"><i class="fa fa-cog" aria-hidden="true"></i> Open Settings</a></div>
                @endif
            </div>
        </div>
    @else
        @include('graylog_plugin::device.tabs.partials.toolbar')
        @include('graylog_plugin::device.tabs.partials.panels')
    @endif
</div>

@if ($configured)
    @include('graylog_plugin::partials.log-helpers')
    @include('graylog_plugin::device.tabs.partials.scripts')
@endif
</x-device.page>
@endsection
