<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Tables;

use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use AmjadIqbal\FilamentCrmSync\Support\Ui;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The record's CRM sync status as coloured text, with the last sync time or the error underneath. The links of
 * the whole page are read in one query.
 */
class CrmSyncStatusColumn extends TextColumn
{
    /**
     * @var Collection<array-key, mixed>|null
     */
    protected ?Collection $pageLinks = null;

    public static function make(?string $name = 'crm_sync_status'): static
    {
        return parent::make($name ?? 'crm_sync_status');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(fn (): string => Ui::crmLabel())
            ->getStateUsing(fn (Model $record): string => Ui::overallStatus($this->linksFor($record)) ?? 'none')
            ->formatStateUsing(fn (?string $state): string => Ui::statusLabel($state))
            ->color(fn (?string $state): string => Ui::statusColor($state))
            ->weight('medium')
            ->description(function (Model $record): ?string {
                $links = $this->linksFor($record);
                $failed = $links->firstWhere('status', CrmSyncLink::FAILED);

                if ($failed) {
                    return str((string) $failed->last_error)->limit(60)->toString();
                }

                $at = $links->max('synced_at');

                return $at ? $at->diffForHumans() : null;
            })
            ->tooltip(fn (Model $record): ?string => $this->linksFor($record)->firstWhere('status', CrmSyncLink::FAILED)?->last_error);
    }

    /**
     * @return Collection<int, CrmSyncLink>
     */
    protected function linksFor(Model $record): Collection
    {
        $key = $record->getMorphClass().':'.$record->getKey();

        if ($this->pageLinks === null || ! $this->pageLinks->has($key)) {
            $page = $this->getTable()->getRecords();
            $records = collect($page instanceof Collection ? $page->all() : $page->items())->filter(fn (mixed $r): bool => $r instanceof Model);

            if ($records->doesntContain(fn (Model $r): bool => $r->is($record))) {
                $records->push($record);
            }

            $this->pageLinks = CrmSyncLink::query()
                ->where('driver', Ui::crm()->driverName())
                ->where(function ($query) use ($records): void {
                    foreach ($records->groupBy(fn (Model $r): string => $r->getMorphClass()) as $type => $group) {
                        $query->orWhere(fn ($q) => $q->where('syncable_type', $type)->whereIn('syncable_id', $group->map(fn (Model $r): string => (string) $r->getKey())->all()));
                    }
                })
                ->get()
                ->groupBy(fn (CrmSyncLink $l): string => $l->syncable_type.':'.$l->syncable_id);

            foreach ($records as $r) {
                $k = $r->getMorphClass().':'.$r->getKey();
                $this->pageLinks->put($k, $this->pageLinks->get($k, collect()));
            }
        }

        return $this->pageLinks->get($key, collect());
    }
}
