{{-- Shared plugin navigation bar (D1). Included on Overview, Log Explorer, Identity, Graylog server, and Settings. --}}
@php
    $glNavActive = $active ?? '';
    $glNavUser = auth()->user();
    $glNavCanIdentity = \LibreNMS\Plugins\Graylog\Services\PluginAuthorizer::canManageIdentity($glNavUser);
    $glNavCanHealth = \LibreNMS\Plugins\Graylog\Services\PluginAuthorizer::canViewHealth($glNavUser);
    $glNavIsAdmin = \LibreNMS\Plugins\Graylog\Services\PluginAuthorizer::isAdmin($glNavUser);
    $glNavPublicUrl = \LibreNMS\Plugins\Graylog\Services\HistogramBuilder::publicBaseUrl();
@endphp
<nav class="gl-nav" aria-label="Graylog plugin navigation">
    <span class="gl-nav-brand"><i class="fa fa-file-text-o" aria-hidden="true"></i> Graylog</span>
    <div class="gl-nav-links">
        <a href="{{ route('graylog_plugin.overview') }}"
           class="gl-nav-link{{ $glNavActive === 'overview' ? ' is-active' : '' }}"
           {!! $glNavActive === 'overview' ? 'aria-current="page"' : '' !!}>Overview</a>
        <a href="{{ route('graylog_plugin.explorer') }}"
           class="gl-nav-link{{ $glNavActive === 'explorer' ? ' is-active' : '' }}"
           {!! $glNavActive === 'explorer' ? 'aria-current="page"' : '' !!}>Log Explorer</a>
        @if ($glNavCanIdentity)
            <a href="{{ route('graylog_plugin.identity') }}"
               class="gl-nav-link{{ $glNavActive === 'identity' ? ' is-active' : '' }}"
               {!! $glNavActive === 'identity' ? 'aria-current="page"' : '' !!}>Identity</a>
        @endif
        @if ($glNavCanHealth)
            <a href="{{ route('graylog_plugin.health') }}"
               class="gl-nav-link{{ $glNavActive === 'health' ? ' is-active' : '' }}"
               {!! $glNavActive === 'health' ? 'aria-current="page"' : '' !!}>Graylog server</a>
        @endif
        @if ($glNavIsAdmin)
            <a href="{{ route('graylog_plugin.settings') }}"
               class="gl-nav-link{{ $glNavActive === 'settings' ? ' is-active' : '' }}"
               {!! $glNavActive === 'settings' ? 'aria-current="page"' : '' !!}>Settings</a>
        @endif
    </div>
    @if ($glNavPublicUrl !== '')
        <a href="{{ $glNavPublicUrl }}" target="_blank" rel="noopener noreferrer" class="gl-nav-ext">
            Open Graylog <i class="fa fa-external-link" aria-hidden="true"></i>
        </a>
    @endif
</nav>
