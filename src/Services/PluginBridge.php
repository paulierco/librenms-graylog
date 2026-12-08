<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use App\View\Components\Device\PageTabs;
use Throwable;

/**
 * Cross-plugin ecosystem bridge discovering sibling LibreNMS plugins (Oxidized,
 * Akvorado, Nautobot, Semaphore, WebSSH, MTR, AI) with zero hard dependencies.
 */
final class PluginBridge
{
    /**
     * Return contextual cross-plugin investigation links for a LibreNMS device.
     *
     * @param array<string, mixed> $context Optional keys: ip, from, to
     * @return array<int, array{id: string, label: string, icon: string, url: string, description: string}>
     */
    public static function deviceLinks(Device $device, array $context = []): array
    {
        $devId = (int) $device->device_id;
        $registeredTabs = [];

        if (class_exists(PageTabs::class) && property_exists(PageTabs::class, 'tabsClasses')) {
            try {
                $registeredTabs = array_keys(PageTabs::$tabsClasses);
            } catch (Throwable) {
                $registeredTabs = [];
            }
        }

        $hasTab = static fn (string $slug): bool => in_array($slug, $registeredTabs, true);
        $makeUrl = static function (string $path) use ($context): string {
            $base = function_exists('url') ? url($path) : $path;
            $params = array_filter([
                'from' => $context['from'] ?? null,
                'to' => $context['to'] ?? null,
                'ip' => $context['ip'] ?? null,
            ], static fn (mixed $v): bool => is_string($v) && trim($v) !== '');

            return $params !== [] ? $base.'?'.http_build_query($params) : $base;
        };

        $links = [];

        // Built-in LibreNMS Oxidized Config Diff tab
        if ($hasTab('showconfig')) {
            $links[] = [
                'id' => 'oxidized',
                'label' => 'Oxidized Config',
                'icon' => 'fa-code',
                'url' => $makeUrl("device/{$devId}/showconfig"),
                'description' => 'Compare recent configuration diffs in Oxidized',
            ];
        }

        // Sibling community plugins (discovered dynamically from registered device tabs)
        $siblings = [
            'akvorado' => ['label' => 'Akvorado Flows', 'icon' => 'fa-exchange', 'desc' => 'Investigate traffic flows around log events'],
            'semaphore' => ['label' => 'Semaphore', 'icon' => 'fa-cogs', 'desc' => 'Correlate automation runs & diagnostics'],
            'webssh' => ['label' => 'WebSSH', 'icon' => 'fa-terminal', 'desc' => 'Open an SSH session to this device'],
            'nautobot' => ['label' => 'Nautobot', 'icon' => 'fa-sitemap', 'desc' => 'Inspect device SoT metadata, role & location'],
            'mtr' => ['label' => 'MTR', 'icon' => 'fa-road', 'desc' => 'Run path & connectivity diagnostics'],
            'ai' => ['label' => 'AI Analysis', 'icon' => 'fa-magic', 'desc' => 'Analyze incident evidence with LibreNMS AI'],
        ];

        foreach ($siblings as $slug => $meta) {
            if ($hasTab($slug)) {
                $links[] = [
                    'id' => $slug,
                    'label' => $meta['label'],
                    'icon' => $meta['icon'],
                    'url' => $makeUrl("device/{$devId}/{$slug}"),
                    'description' => $meta['desc'],
                ];
            }
        }

        return $links;
    }
}
