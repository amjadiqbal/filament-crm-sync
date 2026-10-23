<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Support;

use AmjadIqbal\FilamentCrmSync\CrmSync;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Labels and helpers shared by the actions, column, page and widgets.
 */
class Ui
{
    public static function t(string $key, array $replace = []): string
    {
        return (string) __("filament-crm-sync::crm-sync.{$key}", $replace);
    }

    public static function crm(): CrmSync
    {
        return app(CrmSync::class);
    }

    public static function crmLabel(): string
    {
        try {
            return static::crm()->driver()->label();
        } catch (\Throwable) {
            return 'CRM';
        }
    }

    public static function objectLabel(string $object): string
    {
        $key = "filament-crm-sync::crm-sync.objects.{$object}";
        $label = __($key);

        return $label === $key ? ucfirst($object) : (string) $label;
    }

    public static function statusLabel(?string $status): string
    {
        return static::t('status.'.($status ?: 'none'));
    }

    /**
     * Status as coloured text (never a badge): success, info, danger, gray.
     */
    public static function statusColor(?string $status): string
    {
        return match ($status) {
            CrmSyncLink::SYNCED => 'success',
            CrmSyncLink::QUEUED => 'info',
            CrmSyncLink::FAILED => 'danger',
            default => 'gray',
        };
    }

    /**
     * The status shown for a record with several links: failed wins, then queued, then synced.
     *
     * @param  iterable<CrmSyncLink>  $links
     */
    public static function overallStatus(iterable $links): ?string
    {
        $statuses = collect($links)->pluck('status');

        foreach ([CrmSyncLink::FAILED, CrmSyncLink::QUEUED, CrmSyncLink::SYNCED, CrmSyncLink::PENDING] as $status) {
            if ($statuses->contains($status)) {
                return $status;
            }
        }

        return null;
    }

    public static function recordUrl(CrmSyncLink $link): ?string
    {
        if (blank($link->remote_id)) {
            return null;
        }

        try {
            return static::crm()->driver($link->driver)->recordUrl($link->object, (string) $link->remote_id);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A short human title for a local record: its name, title, email or subject, else "Model #key".
     */
    public static function recordTitle(?Model $record, ?CrmSyncLink $link = null): string
    {
        $type = $record ? class_basename($record) : class_basename((string) (Relation::getMorphedModel((string) $link?->syncable_type) ?? $link?->syncable_type));
        $key = $record?->getKey() ?? $link?->syncable_id;

        foreach (['name', 'title', 'full_name', 'email', 'subject'] as $attribute) {
            $value = $record?->getAttribute($attribute);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return "{$type} #{$key}";
    }

    /**
     * Count a manual sync against the user's per-minute limit. Returns the seconds to wait, or 0 when allowed.
     */
    public static function throttle(int $perMinute, mixed $userId): int
    {
        $key = 'filament-crm-sync:sync:'.($userId ?? 'guest');

        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            return max(1, RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, 60);

        return 0;
    }
}
