<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Hooks;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\ServerRegistry;
use LibreNMS\Plugins\Graylog\Services\SettingsStore;

/**
 * Adds a lightweight, asynchronously loaded "Graylog, last 24 hours" card
 * to the LibreNMS Device Overview page without blocking page load.
 */
final class GraylogDeviceOverview extends \App\Plugins\Hooks\DeviceOverviewHook
{
    public string $view = 'hooks.device-overview';

    public function authorize(User $user, Device $device): bool
    {
        if (! GraylogServiceProvider::isEnabled()) {
            return false;
        }
        if (! (bool) SettingsStore::cfg(GraylogServiceProvider::CONFIG_KEY.'.device_card', true)) {
            return false;
        }
        if (! ServerRegistry::clientForDevice($device)->isConfigured()) {
            return false;
        }

        return Gate::forUser($user)->allows('view', $device);
    }

    /**
     * Never call Graylog here — the card renders immediately and fetches JSON asynchronously.
     *
     * @return array<string, mixed>
     */
    public function data(Device $device): array
    {
        return [
            'title' => 'Graylog, last 24 hours',
            'device' => $device,
            'dataUrl' => route('graylog_plugin.device.overview_card', ['device' => $device->device_id]),
            'logsUrl' => route('device.graylog7', ['device' => $device->device_id, 'range' => 86400]),
        ];
    }
}
