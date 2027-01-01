<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\CacheManager;
use LibreNMS\Plugins\Graylog\Services\GraylogClient;
use LibreNMS\Plugins\Graylog\Services\PluginAuthorizer;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;

final class GraylogSettingsController extends Controller
{
    public function show(Request $request): View
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(PluginAuthorizer::isAdmin($request->user()), 403, 'Admin privileges required.');

        $settings = SettingsStore::all(true);
        $savedStreamIds = array_values(array_filter(array_map('trim', explode(',', (string) ($settings['default_streams'] ?? ''))), static fn (string $s): bool => $s !== ''));
        $streamsLoaded = false;
        $streamsError = null;
        $streamChoices = [];

        $client = new GraylogClient();
        if ($client->isConfigured()) {
            $streamRes = $client->listStreams(3);
            if ($streamRes['error'] === null) {
                $streamsLoaded = true;
                $seenIds = [];
                foreach ($streamRes['streams'] as $st) {
                    $sid = trim((string) ($st['id'] ?? ''));
                    if ($sid === '') {
                        continue;
                    }
                    $seenIds[$sid] = true;
                    $streamChoices[] = [
                        'id' => $sid,
                        'title' => (string) ($st['title'] ?? $sid),
                        'missing' => false,
                        'checked' => in_array($sid, $savedStreamIds, true),
                    ];
                }
                // Preserve saved stream IDs that Graylog does not currently return.
                foreach ($savedStreamIds as $sid) {
                    if (! isset($seenIds[$sid])) {
                        $streamChoices[] = [
                            'id' => $sid,
                            'title' => $sid,
                            'missing' => true,
                            'checked' => true,
                        ];
                    }
                }
            } else {
                $streamsError = (string) $streamRes['error'];
            }
        }

        return view(GraylogServiceProvider::CONFIG_KEY.'::settings.index', [
            'settings' => $settings,
            'hasToken' => ($settings['token'] ?? '') !== '',
            'hasDbToken' => (bool) ($settings['has_db_token'] ?? false),
            'streamsLoaded' => $streamsLoaded,
            'streamsError' => $streamsError,
            'streamChoices' => $streamChoices,
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(PluginAuthorizer::isAdmin($request->user()), 403, 'Admin privileges required.');

        $validated = $request->validate([
            'url' => ['nullable', 'url', 'max:512'],
            'public_url' => ['nullable', 'url', 'max:512'],
            'token' => ['nullable', 'string', 'max:512'],
            'access_mode' => ['required', 'in:read_only,read_write'],
            'timeout' => ['required', 'integer', 'min:2', 'max:30'],
            'cache_ttl' => ['required', 'integer', 'min:0', 'max:3600'],
            'default_range' => ['required', 'integer', 'min:300', 'max:2592000'],
            'default_limit' => ['required', 'integer', 'min:10', 'max:250'],
            'source_field' => ['required', 'string', 'regex:/^[A-Za-z0-9_.-]{1,64}$/'],
            'default_streams' => ['nullable', 'string', 'max:1000'],
            'default_streams_mode' => ['nullable', 'in:list,text'],
            'default_streams_ids' => ['nullable', 'array'],
            'default_streams_ids.*' => ['string', 'max:128'],
            'custom_filters' => ['nullable', 'array', 'max:30'],
            'custom_filters.*.label' => ['nullable', 'string', 'max:60'],
            'custom_filters.*.query' => ['nullable', 'string', 'max:500'],
            'custom_filters.*.level' => ['nullable', 'integer', 'min:0', 'max:7'],
            'custom_filters.*.os' => ['nullable', 'string', 'max:120'],
        ]);

        $urlVal = trim((string) ($validated['url'] ?? ''));
        $normalizedNewUrl = '';
        if ($urlVal !== '') {
            $urlCheck = GraylogClient::validateApiUrl($urlVal);
            if (! $urlCheck['ok']) {
                PluginAuthorizer::audit($request->user(), 'settings.save', false, (string) $urlCheck['error']);

                return back()->withInput()->withErrors(['url' => (string) $urlCheck['error']]);
            }
            $normalizedNewUrl = $urlCheck['url'];
        }

        // Compare effective URL (DB value, or .env fallback when DB value is empty) before and after save.
        $existing = SettingsStore::all(true);
        $envUrl = GraylogClient::normalizeBaseUrl((string) SettingsStore::cfg('graylog_plugin.url', ''));
        $envToken = trim((string) SettingsStore::cfg('graylog_plugin.token', ''));
        $prevEffectiveUrl = GraylogClient::normalizeBaseUrl((string) ($existing['url'] ?? ''));
        $nextEffectiveUrl = $normalizedNewUrl !== '' ? $normalizedNewUrl : $envUrl;

        $hasDbTokenBefore = ! empty($existing['has_db_token']);
        $hasEnvToken = $envToken !== '';
        $hasAnyTokenBefore = $hasDbTokenBefore || $hasEnvToken;
        $submittedToken = trim((string) ($validated['token'] ?? ''));
        $clearToken = $request->boolean('clear_token');
        // A non-empty submitted token takes priority over clear_token and over clearing the DB token on empty URL.
        $effectiveClearToken = $submittedToken === '' && ($clearToken || $normalizedNewUrl === '');

        // Base origin protection on the token that will actually be in effect after the save:
        // submitted token > kept DB token > .env token > none.
        $effectiveTokenSourceAfter = match (true) {
            $submittedToken !== '' => 'submitted',
            $hasDbTokenBefore && ! $effectiveClearToken => 'db',
            $hasEnvToken => 'env',
            default => 'none',
        };

        $originChanged = $nextEffectiveUrl !== '' && (
            ($prevEffectiveUrl === '' && $hasAnyTokenBefore)
            || ($prevEffectiveUrl !== '' && self::urlOrigin($nextEffectiveUrl) !== self::urlOrigin($prevEffectiveUrl))
        );
        $tokenRemainsAfterSave = $effectiveTokenSourceAfter === 'db' || $effectiveTokenSourceAfter === 'env';
        $returningToEnvConfig = $normalizedNewUrl === ''
            && $envUrl !== ''
            && $effectiveTokenSourceAfter === 'env';

        if ($originChanged && $submittedToken === '' && $tokenRemainsAfterSave && ! $returningToEnvConfig) {
            PluginAuthorizer::audit($request->user(), 'settings.save', false, 'Rejected URL origin change without new token');

            $errorMsg = $hasEnvToken
                ? 'The Graylog API token is set in .env (GRAYLOG_PLUGIN_TOKEN) and cannot be cleared from the UI. Supply a new token or update .env when changing the server URL origin.'
                : 'A new Graylog API token is required (or check Clear stored token) when changing the server URL origin.';

            return back()->withInput()->withErrors(['token' => $errorMsg]);
        }

        // Prevent clearing a DB token from handing over the .env token to a non-.env server (or when no .env URL is set).
        $envTokenTakeoverDisallowed = $hasDbTokenBefore
            && $effectiveTokenSourceAfter === 'env'
            && $nextEffectiveUrl !== ''
            && ($envUrl === '' || self::urlOrigin($nextEffectiveUrl) !== self::urlOrigin($envUrl));

        if ($envTokenTakeoverDisallowed) {
            PluginAuthorizer::audit($request->user(), 'settings.save', false, 'Rejected .env token takeover for non-.env server origin');

            return back()->withInput()->withErrors([
                'token' => 'The .env token (GRAYLOG_PLUGIN_TOKEN) can only take over for the .env server. Supply a new token or use the .env server URL.',
            ]);
        }

        $defaultStreamsValue = (string) ($validated['default_streams'] ?? '');
        if ((string) ($validated['default_streams_mode'] ?? 'text') === 'list') {
            $ids = array_values(array_unique(array_filter(
                array_map('trim', (array) ($validated['default_streams_ids'] ?? [])),
                static fn (string $s): bool => $s !== ''
            )));
            $defaultStreamsValue = implode(',', $ids);
        }

        $saved = SettingsStore::save([
            'url' => (string) ($validated['url'] ?? ''),
            'public_url' => (string) ($validated['public_url'] ?? ''),
            'token' => $submittedToken,
            'clear_token' => $effectiveClearToken,
            'access_mode' => (string) $validated['access_mode'],
            'verify_ssl' => $request->boolean('verify_ssl'),
            'match_any_address' => $request->boolean('match_any_address'),
            'timeout' => (int) $validated['timeout'],
            'cache_ttl' => (int) $validated['cache_ttl'],
            'default_range' => (int) $validated['default_range'],
            'default_limit' => (int) $validated['default_limit'],
            'source_field' => (string) $validated['source_field'],
            'default_streams' => $defaultStreamsValue,
            'show_builtin_filters' => $request->boolean('show_builtin_filters'),
            'custom_filters' => (array) ($validated['custom_filters'] ?? []),
        ]);

        CacheManager::invalidateAll();

        if (! $saved) {
            PluginAuthorizer::audit($request->user(), 'settings.save', false, 'SettingsStore::save returned false');

            return back()->withInput()->withErrors(['general' => 'Failed to save plugin settings. Ensure the graylog plugin is registered in LibreNMS.']);
        }

        PluginAuthorizer::audit($request->user(), 'settings.save', true, 'mode='.$validated['access_mode']);

        return redirect()
            ->route('graylog_plugin.settings')
            ->with('status', 'Graylog 7 plugin settings saved (mode: '.$validated['access_mode'].').');
    }

    public function testConnection(Request $request): JsonResponse
    {
        abort_unless(GraylogServiceProvider::isEnabled(), 404);
        abort_unless(PluginAuthorizer::isAdmin($request->user()), 403, 'Admin privileges required.');

        $saved = SettingsStore::all(true);
        $url = trim((string) $request->input('url', $saved['url'] ?? ''));
        $urlCheck = GraylogClient::validateApiUrl($url);
        if (! $urlCheck['ok']) {
            return response()->json(['ok' => false, 'error' => (string) $urlCheck['error']], 422);
        }

        $submittedToken = trim((string) $request->input('token', ''));
        $token = $submittedToken;
        if ($token === '') {
            // Never send a stored API token when the saved URL is empty or when testing a different server origin.
            $savedUrl = GraylogClient::normalizeBaseUrl((string) ($saved['url'] ?? ''));
            if ($savedUrl === '' || self::urlOrigin($urlCheck['url']) !== self::urlOrigin($savedUrl)) {
                return response()->json([
                    'ok' => false,
                    'error' => 'Re-enter the Graylog API token when testing a new or different server URL.',
                ], 422);
            }
            $token = (string) ($saved['token'] ?? '');
        }

        $client = new GraylogClient([
            'url' => $urlCheck['url'],
            'token' => $token,
            'access_mode' => (string) $request->input('access_mode', $saved['access_mode'] ?? SettingsStore::MODE_READ_ONLY),
            'verify_ssl' => $request->has('verify_ssl') ? $request->boolean('verify_ssl') : (bool) ($saved['verify_ssl'] ?? true),
            'timeout' => (int) $request->input('timeout', $saved['timeout'] ?? 10),
        ]);

        $result = $client->testConnection();

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    private static function urlOrigin(string $url): string
    {
        $p = parse_url($url);
        if (! is_array($p) || empty($p['host'])) {
            return '';
        }
        $scheme = strtolower((string) ($p['scheme'] ?? 'http'));
        $host = strtolower((string) $p['host']);
        $port = isset($p['port']) ? (int) $p['port'] : ($scheme === 'https' ? 443 : 80);

        return "{$scheme}://{$host}:{$port}";
    }
}
