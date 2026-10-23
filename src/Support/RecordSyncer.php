<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Support;

use AmjadIqbal\FilamentCrmSync\CrmSync;
use AmjadIqbal\FilamentCrmSync\Exceptions\CrmException;
use AmjadIqbal\FilamentCrmSync\Exceptions\RateLimitedException;
use AmjadIqbal\FilamentCrmSync\Mapping\CrmMapping;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Pushes one record through its mappings: upsert each object, store the CRM id on the record's link, then create the
 * associations. A mapping whose values did not change since the last successful sync is skipped unless forced.
 */
class RecordSyncer
{
    public function __construct(protected CrmSync $crm) {}

    /**
     * @param  array<int, string>|null  $objects
     *
     * A rate limit (429) the driver did not wait out is handled by where the sync runs. In a queued job ($inQueue) it is
     * rethrown so the job is released for Retry-After. In the request, the objects not yet sent are queued as a job
     * delayed by Retry-After (or marked failed when queueing is off), so a "Queued" status always has a job behind it.
     *
     * @throws RateLimitedException only when $inQueue is true.
     */
    public function sync(Model $record, bool $force = false, ?array $objects = null, int $depth = 0, bool $inQueue = false): SyncResult
    {
        $result = new SyncResult;
        $driver = $this->crm->driver();
        $synced = [];
        $mappings = array_values(array_filter(
            $this->crm->mappingsFor($record),
            fn (CrmMapping $m): bool => $objects === null || in_array($m->getObject(), $objects, true),
        ));

        foreach ($mappings as $index => $mapping) {
            $object = $mapping->getObject();

            $link = CrmSyncLink::for($record, $object, $driver->name());

            if (! $mapping->appliesTo($record)) {
                $result->skipped[] = $object;

                if ($link->exists && $link->status === CrmSyncLink::QUEUED) {
                    $link->status = $link->remote_id ? CrmSyncLink::SYNCED : CrmSyncLink::PENDING;
                    $link->save();
                }

                continue;
            }

            $properties = $mapping->properties($record);
            $identity = $mapping->identity($record);

            if ($mapping->requiresIdentity() && $identity === null && blank($link->remote_id)) {
                $this->fail($link, $result, $object, __('filament-crm-sync::crm-sync.errors.missing_identity', ['property' => (string) $mapping->getIdentityProperty()]));

                continue;
            }

            $hash = sha1((string) json_encode([$properties, $identity]));

            if (! $force && $link->remote_id && $link->status !== CrmSyncLink::FAILED && $link->payload_hash === $hash) {
                $result->unchanged[] = $object;
                $synced[$object] = (string) $link->remote_id;

                if ($link->status !== CrmSyncLink::SYNCED) {
                    $link->status = CrmSyncLink::SYNCED;
                    $link->save();
                }

                continue;
            }

            $link->attempts++;

            try {
                $remoteId = $driver->upsert($object, $properties, $link->remote_id, $identity);
            } catch (RateLimitedException $e) {
                if ($inQueue) {
                    $link->status = CrmSyncLink::QUEUED;
                    $link->last_error = $e->getMessage();
                    $link->save();

                    throw $e;
                }

                $remaining = array_map(fn (CrmMapping $m): string => $m->getObject(), array_slice($mappings, $index));
                $this->deferAfterRateLimit($record, $remaining, $force, $e, $result);

                // The deferred job sends the rest and creates the associations.
                return $result;
            } catch (CrmException $e) {
                $this->fail($link, $result, $object, $e->getMessage());

                continue;
            }

            $link->fill([
                'remote_id' => $remoteId,
                'status' => CrmSyncLink::SYNCED,
                'last_error' => null,
                'payload_hash' => $hash,
                'synced_at' => now(),
            ])->save();

            $driver->forget($object, $remoteId);
            $result->synced[$object] = $remoteId;
            $synced[$object] = $remoteId;
        }

        $this->associate($record, $synced, $result, $depth, $inQueue);

        return $result;
    }

    /**
     * @param  array<int, string>  $objects
     */
    protected function deferAfterRateLimit(Model $record, array $objects, bool $force, RateLimitedException $e, SyncResult $result): void
    {
        $queueing = (bool) config('crm-sync.queue.enabled', true);

        foreach ($objects as $object) {
            $link = CrmSyncLink::for($record, $object, $this->crm->driver()->name());

            if ($queueing) {
                $link->status = CrmSyncLink::QUEUED;
                $link->last_error = $e->getMessage();
                $link->save();
                $result->deferred[] = $object;
            } else {
                $this->fail($link, $result, $object, $e->getMessage());
            }
        }

        if ($queueing) {
            $this->crm->dispatchJob($record, $force, $objects, $e->retryAfter);
            $result->warnings[] = __('filament-crm-sync::crm-sync.result.deferred', ['seconds' => $e->retryAfter]);
        }
    }

    /**
     * @param  array<string, string>  $synced  object => CRM id of this record's synced objects
     */
    protected function associate(Model $record, array $synced, SyncResult $result, int $depth, bool $inQueue = false): void
    {
        $driver = $this->crm->driver();

        foreach ($this->crm->mappingsFor($record) as $mapping) {
            $from = $mapping->getObject();

            if (! isset($synced[$from])) {
                continue;
            }

            foreach ($mapping->getAssociations() as ['object' => $to, 'relation' => $relation]) {
                $targets = $relation === null ? [$record] : $this->related($record, $relation);

                foreach ($targets as $target) {
                    $toId = $this->remoteIdFor($target, $to, $target === $record ? $synced : null, $depth, $inQueue);

                    if ($toId === null) {
                        $result->warnings[] = __('filament-crm-sync::crm-sync.result.association_skipped', [
                            'from' => __("filament-crm-sync::crm-sync.objects.{$from}"),
                            'to' => __("filament-crm-sync::crm-sync.objects.{$to}"),
                        ]);

                        continue;
                    }

                    try {
                        $driver->associate($from, $synced[$from], $to, $toId);
                    } catch (RateLimitedException $e) {
                        if ($inQueue) {
                            throw $e;
                        }

                        $result->warnings[] = __('filament-crm-sync::crm-sync.result.association_failed', ['message' => $e->getMessage()]);
                    } catch (CrmException $e) {
                        report($e);
                        $result->warnings[] = __('filament-crm-sync::crm-sync.result.association_failed', ['message' => $e->getMessage()]);
                    }
                }
            }
        }
    }

    /**
     * The CRM id of $target as $object: already synced in this run, stored on its link, or synced now (one level deep).
     *
     * @param  array<string, string>|null  $syncedNow
     */
    protected function remoteIdFor(Model $target, string $object, ?array $syncedNow, int $depth, bool $inQueue = false): ?string
    {
        if ($syncedNow !== null) {
            return $syncedNow[$object] ?? null;
        }

        $link = $this->crm->link($target, $object);

        if ($link?->remote_id && $link->status === CrmSyncLink::SYNCED) {
            return $link->remote_id;
        }

        if ($depth > 0 || collect($this->crm->mappingsFor($target))->doesntContain(fn (CrmMapping $m): bool => $m->getObject() === $object)) {
            return null;
        }

        return $this->sync($target, false, [$object], $depth + 1, $inQueue)->synced[$object] ?? $this->crm->link($target, $object)?->remote_id;
    }

    /**
     * @return array<int, Model>
     */
    protected function related(Model $record, string $relation): array
    {
        $value = data_get($record, $relation);

        if ($value instanceof Model) {
            return [$value];
        }

        if ($value instanceof Collection || is_iterable($value)) {
            return collect($value)->filter(fn (mixed $v): bool => $v instanceof Model)->values()->all();
        }

        return [];
    }

    protected function fail(CrmSyncLink $link, SyncResult $result, string $object, string $message): void
    {
        $link->status = CrmSyncLink::FAILED;
        $link->last_error = Secrets::mask($message);
        $link->save();

        $result->failed[$object] = $link->last_error;
    }
}
