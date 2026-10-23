<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Where one local record lives in the CRM, and how its last sync went.
 *
 * @property int $id
 * @property string $syncable_type
 * @property string $syncable_id
 * @property string $driver
 * @property string $object
 * @property ?string $remote_id
 * @property string $status
 * @property ?string $last_error
 * @property ?string $payload_hash
 * @property int $attempts
 * @property ?Carbon $synced_at
 * @property ?Carbon $updated_at
 * @property-read ?Model $syncable
 */
class CrmSyncLink extends Model
{
    public const PENDING = 'pending';

    public const QUEUED = 'queued';

    public const SYNCED = 'synced';

    public const FAILED = 'failed';

    public const STATUSES = [self::SYNCED, self::QUEUED, self::FAILED, self::PENDING];

    protected $guarded = [];

    protected $casts = [
        'synced_at' => 'datetime',
        'attempts' => 'integer',
    ];

    public function getTable(): string
    {
        return (string) config('crm-sync.table', 'crm_sync_links');
    }

    public function syncable(): MorphTo
    {
        return $this->morphTo();
    }

    public static function for(Model $record, string $object, ?string $driver = null): self
    {
        return static::query()->firstOrNew([
            'syncable_type' => $record->getMorphClass(),
            'syncable_id' => (string) $record->getKey(),
            'driver' => $driver ?? (string) config('crm-sync.driver', 'hubspot'),
            'object' => $object,
        ], ['status' => self::PENDING]);
    }
}
