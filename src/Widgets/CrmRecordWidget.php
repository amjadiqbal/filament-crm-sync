<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Widgets;

use AmjadIqbal\FilamentCrmSync\Actions\OpenInCrmAction;
use AmjadIqbal\FilamentCrmSync\Actions\SyncToCrmAction;
use AmjadIqbal\FilamentCrmSync\CrmSyncPlugin;
use AmjadIqbal\FilamentCrmSync\Exceptions\CrmException;
use AmjadIqbal\FilamentCrmSync\Mapping\CrmMapping;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use AmjadIqbal\FilamentCrmSync\Support\Ui;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Model;

/**
 * The record as it is in the CRM now: the mapped properties (and a few standard ones) per synced object, read live
 * from the API (cached). Add it to a resource's View or Edit page with getFooterWidgets() / getHeaderWidgets().
 */
class CrmRecordWidget extends TableWidget
{
    public ?Model $record = null;

    protected int|string|array $columnSpan = 'full';

    protected ?string $error = null;

    public static function canView(): bool
    {
        return CrmSyncPlugin::get()->can('view');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(fn (): string => Ui::t('widgets.record_heading', ['crm' => Ui::crmLabel()]))
            ->records(fn (): array => $this->rows())
            ->columns([
                TextColumn::make('object')
                    ->label(Ui::t('fields.object'))
                    ->formatStateUsing(fn (string $state): string => Ui::objectLabel($state))
                    ->color('gray'),
                TextColumn::make('label')
                    ->label(Ui::t('fields.property'))
                    ->description(fn (array $record): string => $record['name'])
                    ->weight('medium'),
                TextColumn::make('value')
                    ->label(Ui::t('fields.value'))
                    ->placeholder('—')
                    ->wrap()
                    ->limit(120),
            ])
            ->headerActions([
                SyncToCrmAction::make()->record($this->record),
                OpenInCrmAction::make()->record($this->record),
            ])
            ->paginated(false)
            ->emptyStateIcon(Heroicon::OutlinedUserCircle)
            ->emptyStateHeading(fn (): string => $this->error !== null ? Ui::t('errors.heading') : Ui::t('widgets.record_empty', ['crm' => Ui::crmLabel()]))
            ->emptyStateDescription(fn (): string => $this->error ?? Ui::t('widgets.record_empty_description'));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function rows(): array
    {
        $this->error = null;

        if ($this->record === null) {
            return [];
        }

        $crm = Ui::crm();
        $rows = [];

        foreach ($crm->mappingsFor($this->record) as $mapping) {
            $object = $mapping->getObject();
            $link = $crm->link($this->record, $object);

            if ($link === null || blank($link->remote_id)) {
                continue;
            }

            $names = array_values(array_unique([...$mapping->propertyNames(), ...CrmSyncPlugin::get()->getRecordProperties($object)]));

            try {
                $driver = $crm->driver();
                $values = $driver->find($object, (string) $link->remote_id, $names);

                try {
                    $labels = $driver->properties($object);
                } catch (CrmException) {
                    $labels = [];
                }
            } catch (CrmException $e) {
                $this->error = $e->getMessage();

                continue;
            }

            if ($values === null) {
                $this->error = Ui::t('errors.gone', ['object' => Ui::objectLabel($object), 'crm' => Ui::crmLabel()]);

                continue;
            }

            foreach ($names as $name) {
                if (! array_key_exists($name, $values) && ! in_array($name, $mapping->propertyNames(), true)) {
                    continue;
                }

                $rows["{$object}.{$name}"] = [
                    'object' => $object,
                    'name' => $name,
                    'label' => $labels[$name]['label'] ?? $name,
                    'value' => CrmMapping::normalize($values[$name] ?? null),
                ];
            }
        }

        return $rows;
    }

    /**
     * @return array<int, CrmSyncLink>
     */
    public function links(): array
    {
        return $this->record ? Ui::crm()->links($this->record) : [];
    }
}
