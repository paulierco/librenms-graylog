<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use App\Models\Device;
use App\Models\Eventlog;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Enum\Severity;
use Throwable;

/**
 * Granular fail-closed RBAC matrix, administrative audit logger, and CSV formula-injection guard
 * for enterprise IT/OT LibreNMS deployments.
 */
final class PluginAuthorizer
{
    public static function isAdmin(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        try {
            if (method_exists($user, 'hasRole') && $user->hasRole('admin')) {
                return true;
            }
            if (method_exists($user, 'can') && $user->can('global-admin')) {
                return true;
            }
            if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
                return true;
            }
            if (class_exists(Gate::class) && Gate::forUser($user)->allows('admin')) {
                return true;
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    public static function canViewGlobal(?User $user): bool
    {
        return GraylogDataService::canViewGlobalFleet($user);
    }

    public static function canExportLogs(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (self::isAdmin($user) || self::canViewGlobal($user)) {
            return true;
        }
        if (method_exists($user, 'can') && $user->can('graylog.export')) {
            return true;
        }

        return filter_var(SettingsStore::cfg('graylog_plugin.allow_noc_export', true), FILTER_VALIDATE_BOOLEAN);
    }

    public static function canViewHealth(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (self::isAdmin($user) || self::canViewGlobal($user)) {
            return true;
        }

        return method_exists($user, 'can') && $user->can('graylog.health');
    }

    public static function canManageIdentity(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (self::isAdmin($user)) {
            return true;
        }

        return method_exists($user, 'can') && $user->can('graylog.identity');
    }

    public static function canManageWriteOps(?User $user): bool
    {
        if (! self::isAdmin($user)) {
            return false;
        }

        return SettingsStore::normalizeAccessMode((string) SettingsStore::get('access_mode', SettingsStore::MODE_READ_ONLY)) === SettingsStore::MODE_READ_WRITE;
    }

    /**
     * Record both successful and failed administrative actions into LibreNMS Eventlog.
     */
    public static function audit(?User $user, string $action, bool $success, string $detail = '', ?Device $device = null): void
    {
        if (! class_exists(Eventlog::class)) {
            return;
        }

        try {
            $actor = $user !== null ? (string) ($user->username ?? ('user#'.$user->getKey())) : 'anonymous';
            $outcome = $success ? 'SUCCESS' : 'FAILED';
            $msg = sprintf(
                'Graylog plugin audit [%s] %s by %s%s',
                $outcome,
                $action,
                $actor,
                $detail !== '' ? ': '.substr($detail, 0, 240) : ''
            );
            Eventlog::log($msg, $device, 'graylog', $success ? Severity::Notice : Severity::Warning);
        } catch (Throwable) {
            // Non-fatal in unit test contexts
        }
    }

    /**
     * Neutralize spreadsheet formula-injection payloads (`=`, `+`, `-`, `@`, `\t`, `\r`)
     * before writing untrusted log values into CSV exports.
     */
    public static function csvSafeCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str === '') {
            return '';
        }

        $first = $str[0];
        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }
}
