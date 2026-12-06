<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Tabs;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Interfaces\UI\DeviceTab;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;
use LibreNMS\Plugins\Graylog\Services\GraylogDataService;

final class GraylogTab implements DeviceTab
{
    public function visible(Device $device): bool
    {
        return GraylogServiceProvider::isEnabled()
            && (bool) config(GraylogServiceProvider::CONFIG_KEY.'.device_tab', true)
            && Gate::allows('view', $device);
    }

    public function slug(): string
    {
        return 'graylog7';
    }

    public function icon(): string
    {
        return 'fa-file-text-o';
    }

    public function name(): string
    {
        return 'Graylog';
    }

    /**
     * @return array<string, mixed>
     */
    public function data(Device $device, Request $request): array
    {
        Gate::authorize('view', $device);
        abort_unless($this->visible($device), 403);

        return app(GraylogDataService::class)->deviceTabPayload($device, $request);
    }
}
