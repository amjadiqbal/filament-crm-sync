<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Pages;

use AmjadIqbal\FilamentCrmSync\Actions\OpenInCrmAction;
use AmjadIqbal\FilamentCrmSync\CrmSyncPlugin;
use AmjadIqbal\FilamentCrmSync\Exceptions\CrmException;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use AmjadIqbal\FilamentCrmSync\Support\Ui;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Throwable;
use UnitEnum;

/**
 * Connection test, mapping check, and every record's sync status with retry.
 */
class CrmSyncLog extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPathRoundedSquare;

    protected static ?string $slug = 'crm-sync';

    public static function getNavigationLabel(): string
    {
        return Ui::t('page.navigation');
    }

    public function getTitle(): string
    {
        return Ui::t('page.title', ['crm' => Ui::crmLabel()]);
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return CrmSyncPlugin::get()->getNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        return CrmSyncPlugin::get()->getNavigationSort();
    }

    public static function canAccess(): bool
    {
        return CrmSyncPlugin::get()->hasLogPage() && CrmSyncPlugin::get()->can('view');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('testConnection')
                ->label(Ui::t('page.test_connection'))
                ->icon(Heroicon::OutlinedSignal)
                ->color('gray')
                ->action(function (): void {
                    try {
                        $account = Ui::crm()->driver()->check();
                    } catch (CrmException $e) {
                        Notification::make()->title(Ui::t('connection.failed', ['crm' => Ui::crmLabel()]))->body($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title(Ui::t('connection.ok', ['crm' => Ui::crmLabel()]))->body($account)->success()->send();
                }),
            Action::make('checkMappings')
                ->label(Ui::t('page.check_mappings'))
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('gray')
                ->action(function (): void {
                    $problems = $this->mappingProblems();

                    if ($problems === null) {
                        return;
                    }

                    Notification::make()
                        ->title($problems === [] ? Ui::t('mappings.ok') : Ui::t('mappings.problems', ['count' => count($problems)]))
                        ->body($problems === [] ? Ui::t('mappings.ok_body', ['count' => count($this->mappedModels())]) : implode("\n", $problems))
                        ->{$problems === [] ? 'success' : 'danger'}()
                        ->persistent()
                        ->send();
                }),
        ];
    }

    /**
     * Every mapped property that the CRM does not have or will not let us write. Null when the CRM could not be read.
     *
     * @return array<int, string>|null
     */
    public function mappingProblems(): ?array
    {
        $crm = Ui::crm();
        $problems = [];

        foreach ($this->mappedModels() as $model) {
            foreach ($crm->mappingsFor($model) as $mapping) {
                $object = $mapping->getObject();

                try {
                    $known = $crm->driver()->properties($object);
                } catch (CrmException $e) {
                    Notification::make()->title(Ui::t('mappings.failed', ['crm' => Ui::crmLabel()]))->body($e->getMessage())->danger()->send();

                    return null;
                }

                foreach ($mapping->propertyNames() as $name) {
                    if (! isset($known[$name])) {
                        $problems[] = Ui::t('mappings.unknown', ['model' => class_basename($model), 'object' => Ui::objectLabel($object), 'property' => $name]);
                    } elseif ($known[$name]['read_only']) {
                        $problems[] = Ui::t('mappings.read_only', ['model' => class_basename($model), 'object' => Ui::objectLabel($object), 'property' => $name]);
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * Models mapped with CrmSync::map(), plus models that implement SyncsToCrm and appear in the sync log.
     *
     * @return array<int, class-string<Model>>
     */
    public function mappedModels(): array
    {
        $fromLog = CrmSyncLink::query()->distinct()->pluck('syncable_type')
            ->map(fn (string $type): string => Relation::getMorphedModel($type) ?? $type)
            ->filter(fn (string $class): bool => class_exists($class) && is_subclass_of($class, Model::class));

        /** @var array<int, class-string<Model>> */
        return collect(Ui::crm()->mappedModels())
            ->merge($fromLog)
            ->unique()
            ->filter(fn (string $class): bool => Ui::crm()->isMapped($class))
            ->values()
            ->all();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(fn (): string => $this->summary())->color('gray'),
            EmbeddedTable::make(),
        ]);
    }

    protected function summary(): string
    {
        try {
            $configured = Ui::crm()->driver()->isConfigured();
        } catch (Throwable) {
            $configured = false;
        }

        $counts = CrmSyncLink::query()
            ->where('driver', Ui::crm()->driverName())
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return implode(' · ', [
            $configured ? Ui::t('connection.configured', ['crm' => Ui::crmLabel()]) : Ui::t('connection.not_configured', ['crm' => Ui::crmLabel()]),
            ...collect(CrmSyncLink::STATUSES)->map(fn (string $s): string => Ui::statusLabel($s).': '.(int) ($counts[$s] ?? 0))->all(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => CrmSyncLink::query()->where('driver', Ui::crm()->driverName()))
            ->columns([
                TextColumn::make('syncable_id')
                    ->label(Ui::t('fields.record'))
                    ->formatStateUsing(fn (CrmSyncLink $record): string => Ui::recordTitle($this->safeSyncable($record), $record))
                    ->description(fn (CrmSyncLink $record): string => class_basename((string) (Relation::getMorphedModel($record->syncable_type) ?? $record->syncable_type)).' #'.$record->syncable_id)
                    ->weight('medium')
                    ->searchable(),
                TextColumn::make('object')
                    ->label(Ui::t('fields.object'))
                    ->formatStateUsing(fn (string $state): string => Ui::objectLabel($state)),
                TextColumn::make('status')
                    ->label(Ui::t('fields.status'))
                    ->formatStateUsing(fn (?string $state): string => Ui::statusLabel($state))
                    ->color(fn (?string $state): string => Ui::statusColor($state))
                    ->description(fn (CrmSyncLink $record): ?string => $record->last_error ? str($record->last_error)->limit(90)->toString() : null)
                    ->weight('medium'),
                TextColumn::make('remote_id')
                    ->label(Ui::t('fields.remote_id', ['crm' => Ui::crmLabel()]))
                    ->url(fn (CrmSyncLink $record): ?string => Ui::recordUrl($record), shouldOpenInNewTab: true)
                    ->placeholder('—')
                    ->copyable()
                    ->searchable(),
                TextColumn::make('synced_at')
                    ->label(Ui::t('fields.synced_at'))
                    ->since()
                    ->dateTimeTooltip()
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('attempts')
                    ->label(Ui::t('fields.attempts'))
                    ->numeric()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(Ui::t('fields.updated_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(Ui::t('fields.status'))
                    ->options(collect(CrmSyncLink::STATUSES)->mapWithKeys(fn (string $s): array => [$s => Ui::statusLabel($s)])->all()),
                SelectFilter::make('object')
                    ->label(Ui::t('fields.object'))
                    ->options(fn (): array => collect(Ui::crm()->driver()->objects())->mapWithKeys(fn (string $o): array => [$o => Ui::objectLabel($o)])->all()),
            ])
            ->recordActions([
                Action::make('retry')
                    ->label(Ui::t('actions.retry'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->visible(fn (CrmSyncLink $record): bool => $this->safeSyncable($record) !== null && CrmSyncPlugin::get()->can('sync', $this->safeSyncable($record)))
                    ->action(fn (CrmSyncLink $record) => $this->retry(collect([$record]))),
                OpenInCrmAction::make(),
            ])
            ->toolbarActions([
                BulkAction::make('retrySelected')
                    ->label(Ui::t('actions.retry'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => $this->retry($records)),
            ])
            // Failures first, then queued, then the most recently updated.
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw("case status when 'failed' then 0 when 'queued' then 1 else 2 end")
                ->orderByDesc('updated_at'))
            ->emptyStateIcon(Heroicon::OutlinedArrowPathRoundedSquare)
            ->emptyStateHeading(Ui::t('page.empty'))
            ->emptyStateDescription(Ui::t('page.empty_description'));
    }

    /**
     * @param  Collection<int, CrmSyncLink>  $links
     */
    protected function retry(Collection $links): void
    {
        $plugin = CrmSyncPlugin::get();
        $wait = Ui::throttle($plugin->getSyncsPerMinute(), CrmSyncPlugin::user()?->getAuthIdentifier());

        if ($wait > 0) {
            Notification::make()->title(Ui::t('notifications.throttled', ['seconds' => $wait]))->danger()->send();

            return;
        }

        $count = 0;
        $failed = 0;

        foreach ($links as $link) {
            $record = $this->safeSyncable($link);

            if ($record === null || ! $plugin->can('sync', $record)) {
                continue;
            }

            $result = Ui::crm()->queue($record, force: true, objects: [$link->object]);
            $count++;
            $failed += ($result !== null && ! $result->ok()) ? 1 : 0;
        }

        Notification::make()
            ->title(config('crm-sync.queue.enabled', true)
                ? Ui::t('notifications.queued_many', ['count' => $count, 'crm' => Ui::crmLabel()])
                : Ui::t('notifications.synced_many', ['count' => $count - $failed, 'crm' => Ui::crmLabel()]))
            ->body($failed > 0 ? Ui::t('notifications.bulk_failed', ['count' => $failed]) : null)
            ->{$failed > 0 ? 'danger' : 'success'}()
            ->send();
    }

    protected function safeSyncable(CrmSyncLink $link): ?Model
    {
        try {
            return $link->syncable;
        } catch (Throwable) { // @phpstan-ignore catch.neverThrown (a morph type whose class no longer exists)
            return null;
        }
    }
}
