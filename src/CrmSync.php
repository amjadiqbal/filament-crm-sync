<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync;

use AmjadIqbal\FilamentCrmSync\Contracts\CrmDriver;
use AmjadIqbal\FilamentCrmSync\Contracts\SyncsToCrm;
use AmjadIqbal\FilamentCrmSync\Drivers\HubSpotDriver;
use AmjadIqbal\FilamentCrmSync\Exceptions\CrmException;
use AmjadIqbal\FilamentCrmSync\Jobs\SyncRecordToCrm;
use AmjadIqbal\FilamentCrmSync\Mapping\CrmMapping;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use AmjadIqbal\FilamentCrmSync\Support\RecordSyncer;
use AmjadIqbal\FilamentCrmSync\Support\SyncResult;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;

/**
 * Drivers, mappings and the entry points for syncing. Bound as a singleton; resolve it with app(CrmSync::class).
 */
class CrmSync
{
    /**
     * @var array<string, Closure(array<string, mixed>): CrmDriver>
     */
    protected array $drivers = [];

    /**
     * @var array<string, CrmDriver>
     */
    protected array $resolved = [];

    /**
     * @var array<class-string<Model>, array<int, CrmMapping>|Closure(): array<int, CrmMapping>>
     */
    protected array $mappings = [];

    /**
     * @var array<string, true>
     */
    protected array $listening = [];

    public function __construct()
    {
        $this->extend('hubspot', fn (array $config): CrmDriver => new HubSpotDriver($config));
    }

    /**
     * Register a driver: the closure receives config('crm-sync.drivers.<name>').
     *
     * @param  Closure(array<string, mixed>): CrmDriver  $factory
     */
    public function extend(string $name, Closure $factory): static
    {
        $this->drivers[$name] = $factory;
        unset($this->resolved[$name]);

        return $this;
    }

    public function driver(?string $name = null): CrmDriver
    {
        $name ??= (string) config('crm-sync.driver', 'hubspot');

        if (! isset($this->drivers[$name])) {
            throw new CrmException(__('filament-crm-sync::crm-sync.errors.unknown_driver', ['driver' => $name]));
        }

        return $this->resolved[$name] ??= ($this->drivers[$name])((array) config("crm-sync.drivers.{$name}", []));
    }

    public function driverName(): string
    {
        return (string) config('crm-sync.driver', 'hubspot');
    }

    /**
     * Forget resolved drivers (e.g. after the config changed).
     */
    public function flush(): void
    {
        $this->resolved = [];
    }

    /**
     * Map a model you can't (or don't want to) change, typically from a service provider's boot().
     *
     * @param  class-string<Model>  $model
     * @param  array<int, CrmMapping>|Closure(): array<int, CrmMapping>  $mappings
     */
    public function map(string $model, array|Closure $mappings): static
    {
        $this->mappings[$model] = $mappings;
        $this->listenForSaves($model);

        return $this;
    }

    /**
     * @return array<int, CrmMapping>
     */
    public function mappingsFor(Model|string $model): array
    {
        $class = is_string($model) ? $model : $model::class;

        if (isset($this->mappings[$class])) {
            $mappings = $this->mappings[$class];

            return array_values($mappings instanceof Closure ? $mappings() : $mappings);
        }

        if (is_subclass_of($class, SyncsToCrm::class)) {
            $instance = is_string($model) ? new $class : $model;

            return array_values($instance->crmMappings());
        }

        return [];
    }

    public function isMapped(Model|string $model): bool
    {
        return $this->mappingsFor($model) !== [];
    }

    /**
     * Models registered with map(). Models that implement SyncsToCrm are found from the sync log instead.
     *
     * @return array<int, class-string<Model>>
     */
    public function mappedModels(): array
    {
        return array_keys($this->mappings);
    }

    /**
     * Queue syncs on save for mappings that ask for it, and drop a record's links when it is deleted.
     *
     * @param  class-string<Model>  $model
     */
    public function listenForSaves(string $model): void
    {
        if (isset($this->listening[$model])) {
            return;
        }

        $this->listening[$model] = true;

        Event::listen("eloquent.saved: {$model}", function (Model $record): void {
            $objects = collect($this->mappingsFor($record))
                ->filter(fn (CrmMapping $m): bool => $m->shouldSyncOnSave())
                ->map(fn (CrmMapping $m): string => $m->getObject())
                ->values()
                ->all();

            if ($objects !== []) {
                $this->queue($record, objects: $objects);
            }
        });

        // A deleted record's links go too (the CRM record stays). Soft deletes keep them until a force delete.
        Event::listen("eloquent.deleted: {$model}", function (Model $record): void {
            if (method_exists($record, 'isForceDeleting') && ! $record->isForceDeleting()) {
                return;
            }

            CrmSyncLink::query()
                ->where('syncable_type', $record->getMorphClass())
                ->where('syncable_id', (string) $record->getKey())
                ->delete();
        });
    }

    /**
     * Sync now, in this request.
     *
     * @param  array<int, string>|null  $objects  only these mappings (default all)
     */
    public function syncNow(Model $record, bool $force = true, ?array $objects = null): SyncResult
    {
        return app(RecordSyncer::class)->sync($record, $force, $objects);
    }

    /**
     * Queue a sync (or run it now when queueing is off in config). Marks the record's links as queued.
     *
     * @param  array<int, string>|null  $objects
     */
    public function queue(Model $record, bool $force = false, ?array $objects = null): ?SyncResult
    {
        if (! config('crm-sync.queue.enabled', true)) {
            return $this->syncNow($record, $force, $objects);
        }

        foreach ($this->mappingsFor($record) as $mapping) {
            if ($objects !== null && ! in_array($mapping->getObject(), $objects, true)) {
                continue;
            }

            $link = CrmSyncLink::for($record, $mapping->getObject(), $this->driverName());
            $link->status = CrmSyncLink::QUEUED;
            $link->save();
        }

        $this->dispatchJob($record, $force, $objects);

        return null;
    }

    /**
     * Dispatch the sync job on the configured connection and queue, optionally delayed.
     *
     * @param  array<int, string>|null  $objects
     */
    public function dispatchJob(Model $record, bool $force = false, ?array $objects = null, int $delaySeconds = 0): void
    {
        $job = new SyncRecordToCrm($record, $force, $objects);

        if (filled($connection = config('crm-sync.queue.connection'))) {
            $job->onConnection((string) $connection);
        }

        if (filled($queue = config('crm-sync.queue.name'))) {
            $job->onQueue((string) $queue);
        }

        if ($delaySeconds > 0) {
            $job->delay($delaySeconds);
        }

        dispatch($job)->afterCommit();
    }

    /**
     * @return array<int, CrmSyncLink>
     */
    public function links(Model $record): array
    {
        return CrmSyncLink::query()
            ->where('syncable_type', $record->getMorphClass())
            ->where('syncable_id', (string) $record->getKey())
            ->where('driver', $this->driverName())
            ->get()
            ->all();
    }

    public function link(Model $record, string $object): ?CrmSyncLink
    {
        return collect($this->links($record))->firstWhere('object', $object);
    }
}
