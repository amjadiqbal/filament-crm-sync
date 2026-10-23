<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Jobs;

use AmjadIqbal\FilamentCrmSync\CrmSync;
use AmjadIqbal\FilamentCrmSync\Exceptions\RateLimitedException;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use AmjadIqbal\FilamentCrmSync\Support\RecordSyncer;
use AmjadIqbal\FilamentCrmSync\Support\Secrets;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Syncs one record. The model is re-read when the job runs, so it sends the latest values. On 429 the job is
 * released for HubSpot's Retry-After instead of failing; it gives up after 6 hours or 3 unexpected exceptions
 * (a HubSpot error such as an invalid value marks the object failed at once, without failing the job).
 */
class SyncRecordToCrm implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 3;

    public int $uniqueFor = 600;

    /**
     * @param  array<int, string>|null  $objects
     */
    public function __construct(public Model $record, public bool $force = false, public ?array $objects = null) {}

    public function uniqueId(): string
    {
        return $this->record->getMorphClass().':'.$this->record->getKey().':'.implode(',', $this->objects ?? ['*']);
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new RateLimited('crm-sync')];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(CrmSync $crm, RecordSyncer $syncer): void
    {
        $crm->driver()->waitOnRateLimit(false);

        try {
            $syncer->sync($this->record, $this->force, $this->objects, inQueue: true);
        } catch (RateLimitedException $e) {
            $this->release($e->retryAfter);
        } finally {
            $crm->driver()->waitOnRateLimit(true);
        }
    }

    public function failed(?Throwable $e): void
    {
        $message = Secrets::mask($e?->getMessage() ?: __('filament-crm-sync::crm-sync.errors.job_failed'));

        CrmSyncLink::query()
            ->where('syncable_type', $this->record->getMorphClass())
            ->where('syncable_id', (string) $this->record->getKey())
            ->where('status', CrmSyncLink::QUEUED)
            ->update(['status' => CrmSyncLink::FAILED, 'last_error' => $message]);
    }
}
