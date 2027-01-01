<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Hooks;

use App\Models\Device;
use App\Models\Port;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\ServerRegistry;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;
use Throwable;

/**
 * Adds a lightweight, asynchronously loaded Graylog logs panel under a port's
 * "Plugins" tab without blocking page load.
 */
final class GraylogPortTab extends \App\Plugins\Hooks\PortTabHook
{
    /** @var string */
    public $view = 'hooks.port-tab';

    public function authorize(User $user, Port $port): bool
    {
        try {
            if (! GraylogServiceProvider::isEnabled()) {
                return false;
            }
            if (! (bool) SettingsStore::cfg(GraylogServiceProvider::CONFIG_KEY.'.port_tab', true)) {
                return false;
            }
            if (! Route::has('graylog_plugin.device.port_logs')) {
                return false;
            }
            if ((bool) SettingsStore::cfg(GraylogServiceProvider::CONFIG_KEY.'.device_tab', true) && ! Route::has('device.graylog7')) {
                return false;
            }

            $device = $port->getRelationValue('device');
            if (! $device instanceof Device) {
                return false;
            }
            if (! ServerRegistry::clientForDevice($device)->isConfigured()) {
                return false;
            }

            return Gate::forUser($user)->allows('view', $device);
        } catch (Throwable $e) {
            try {
                Log::warning('GraylogPortTab::authorize failed: '.$e->getMessage());
            } catch (Throwable) {
                // Never throw from authorize()
            }

            return false;
        }
    }

    /**
     * Never call Graylog here — the panel renders immediately and fetches JSON asynchronously.
     *
     * @return array<string, mixed>
     */
    public function data(Port $port): array
    {
        $device = $port->getRelationValue('device');
        $deviceId = $device instanceof Device ? (int) $device->device_id : (int) $port->device_id;
        $portId = (int) $port->getKey();
        $deviceTabEnabled = (bool) SettingsStore::cfg(GraylogServiceProvider::CONFIG_KEY.'.device_tab', true)
            && Route::has('device.graylog7');

        return [
            'title' => 'Graylog logs, last 24 hours',
            'port' => $port,
            'device' => $device,
            'dataUrl' => route('graylog_plugin.device.port_logs', [
                'device' => $deviceId,
                'port' => $portId,
            ]),
            'logsUrl' => $deviceTabEnabled
                ? route('device.graylog7', [
                    'device' => $deviceId,
                    'port_id' => $portId,
                    'range' => 86400,
                ])
                : null,
        ];
    }
}
