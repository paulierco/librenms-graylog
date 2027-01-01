<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog;

use App\View\Components\Device\PageTabs;
use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Graylog\Console\IngestEventsCommand;
use LibreNMS\Plugins\Graylog\Console\SyncInventoryCommand;
use LibreNMS\Plugins\Graylog\Hooks\GraylogDeviceOverview;
use LibreNMS\Plugins\Graylog\Hooks\GraylogMenu;
use LibreNMS\Plugins\Graylog\Hooks\GraylogPortTab;
use LibreNMS\Plugins\Graylog\Tabs\GraylogTab;

final class GraylogServiceProvider extends ServiceProvider
{
    public const NAME = 'graylog';
    public const CONFIG_KEY = 'graylog_plugin';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/graylog_plugin.php', self::CONFIG_KEY);
    }

    public function boot(PluginManagerInterface $plugins): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::NAME);
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::CONFIG_KEY);
        // LibreNMS resolves device.tabs.{slug} un-namespaced.
        $this->app['view']->addLocation(__DIR__.'/../resources/views');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        if (config(self::CONFIG_KEY.'.device_tab', true) && class_exists(PageTabs::class) && $plugins->pluginEnabled(self::NAME)) {
            self::registerDeviceTab();
        }

        if (class_exists(\App\Plugins\Hooks\MenuEntryHook::class) && interface_exists(MenuEntryHook::class)) {
            $plugins->publishHook(self::NAME, MenuEntryHook::class, GraylogMenu::class);
        }

        if (config(self::CONFIG_KEY.'.device_card', true)
            && $plugins->pluginEnabled(self::NAME)
            && class_exists(\App\Plugins\Hooks\DeviceOverviewHook::class)
            && interface_exists(\LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook::class)
            && class_exists(GraylogDeviceOverview::class)) {
            $plugins->publishHook(self::NAME, \LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook::class, GraylogDeviceOverview::class);
        }

        if (config(self::CONFIG_KEY.'.port_tab', true)
            && $plugins->pluginEnabled(self::NAME)
            && class_exists(\App\Plugins\Hooks\PortTabHook::class)
            && interface_exists(\LibreNMS\Interfaces\Plugins\Hooks\PortTabHook::class)
            && class_exists(GraylogPortTab::class)) {
            $plugins->publishHook(self::NAME, \LibreNMS\Interfaces\Plugins\Hooks\PortTabHook::class, GraylogPortTab::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncInventoryCommand::class,
                IngestEventsCommand::class,
            ]);
        }
    }

    /** Insert the Graylog tab immediately before Notes in LibreNMS 26.x. */
    public static function registerDeviceTab(): void
    {
        if (! property_exists(PageTabs::class, 'tabsClasses')) {
            return;
        }
        $tabs = PageTabs::$tabsClasses;
        if (isset($tabs['graylog7'])) {
            return;
        }
        $updated = [];
        $inserted = false;
        foreach ($tabs as $slug => $controller) {
            if ($slug === 'notes') {
                $updated['graylog7'] = GraylogTab::class;
                $inserted = true;
            }
            $updated[$slug] = $controller;
        }
        if (! $inserted) {
            $updated['graylog7'] = GraylogTab::class;
        }
        PageTabs::$tabsClasses = $updated;
    }

    public static function isEnabled(?PluginManagerInterface $plugins = null): bool
    {
        if ($plugins !== null) {
            return $plugins->pluginEnabled(self::NAME);
        }
        if (class_exists(\Illuminate\Container\Container::class) && interface_exists(PluginManagerInterface::class)) {
            $container = \Illuminate\Container\Container::getInstance();
            if ($container->bound(PluginManagerInterface::class)) {
                return $container->make(PluginManagerInterface::class)->pluginEnabled(self::NAME);
            }
        }

        return true;
    }
}
