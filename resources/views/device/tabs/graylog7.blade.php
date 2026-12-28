@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
@include('graylog_plugin::device.tabs.partials.styles')

<div class="gl-wrap" id="gl-device-app"
     data-search-url="{{ route('graylog_plugin.device.search', ['device' => $device->device_id]) }}"
     data-timeline-url="{{ route('graylog_plugin.device.timeline', ['device' => $device->device_id]) }}"
     data-investigate-url="{{ route('graylog_plugin.device.investigate', ['device' => $device->device_id]) }}"
     data-export-url="{{ route('graylog_plugin.device.export', ['device' => $device->device_id]) }}"
     data-identity-url="{{ ! empty($isAdmin) ? route('graylog_plugin.identity') : '' }}"
     data-default-range="{{ $defaultRange }}"
     data-default-limit="{{ $defaultLimit }}"
     data-initial-q="{{ $initialQuery ?? '' }}"
     data-initial-from="{{ $initialFrom ?? '' }}"
     data-initial-to="{{ $initialTo ?? '' }}"
     data-initial-level="{{ $initialLevel ?? '' }}"
     data-initial-stream="{{ $initialStream ?? '' }}"
     data-initial-view="{{ $initialView ?? 'raw' }}"
     data-initial-port="{{ (int) ($selectedPortId ?? 0) }}"
     data-csrf="{{ csrf_token() }}">

    @if (! $configured)
        <div class="alert alert-warning">
            <strong>Graylog 7 plugin is not configured yet.</strong>
            Configure the Graylog 7 URL and API token under
            <a href="{{ route('graylog_plugin.settings') }}" class="alert-link">Plugins → Graylog → Settings</a>.
        </div>
    @else
        @include('graylog_plugin::device.tabs.partials.toolbar')
        @include('graylog_plugin::device.tabs.partials.panels')
    @endif
</div>

@if ($configured)
    @include('graylog_plugin::device.tabs.partials.scripts')
@endif
</x-device.page>
@endsection
