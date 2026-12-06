<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Hooks;

use App\Models\User;
use LibreNMS\Plugins\Graylog\GraylogServiceProvider;

final class GraylogMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-graylog';

    public function authorize(User $user): bool
    {
        return GraylogServiceProvider::isEnabled() && auth()->user() !== null;
    }

    public function data(): array
    {
        return [];
    }
}
