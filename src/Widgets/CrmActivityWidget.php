<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Widgets;

use AmjadIqbal\FilamentCrmSync\CrmSyncPlugin;
use AmjadIqbal\FilamentCrmSync\Exceptions\CrmException;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use AmjadIqbal\FilamentCrmSync\Support\Ui;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Model;

/**
 * Recent CRM activity (notes, emails, calls, meetings, tasks) on the record's synced contact, else its company or
 * deal. Read-only, cached.
 */
class CrmActivityWidget extends TableWidget
{
    public ?Model $record = null;

    protected int|string|array $columnSpan = 'full';

    protected static int $limit = 10;

    protected ?string $error = null;

    public static function canView(): bool
    {
        return CrmSyncPlugin::get()->can('view');
    }

    public static function limit(int $limit): void
    {
        static::$limit = max(1, min(20, $limit));
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(fn (): string => Ui::t('widgets.activity_heading', ['crm' => Ui::crmLabel()]))
            ->records(fn (): array => $this->rows())
            ->columns([
                TextColumn::make('type')
                    ->label(Ui::t('fields.type'))
                    ->formatStateUsing(fn (string $state): string => Ui::t("activity.{$state}"))
                    ->color('gray'),
                TextColumn::make('title')
                    ->label(Ui::t('fields.activity'))
                    ->state(fn (array $record): ?string => $record['title'] ?? $record['body'])
                    ->description(fn (array $record): ?string => filled($record['title']) ? $record['body'] : null)
                    ->placeholder('—')
                    ->weight('medium')
                    ->wrap(),
                TextColumn::make('at')
                    ->label(Ui::t('fields.when'))
                    ->dateTime()
                    ->placeholder('—'),
            ])
            ->paginated(false)
            ->emptyStateIcon(Heroicon::OutlinedChatBubbleLeftRight)
            ->emptyStateHeading(fn (): string => $this->error !== null ? Ui::t('errors.heading') : Ui::t('widgets.activity_empty'))
            ->emptyStateDescription(fn (): ?string => $this->error);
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

        $link = collect(Ui::crm()->links($this->record))
            ->filter(fn (CrmSyncLink $l): bool => filled($l->remote_id))
            ->sortBy(fn (CrmSyncLink $l): int => ['contact' => 0, 'company' => 1, 'deal' => 2][$l->object] ?? 9)
            ->first();

        if ($link === null) {
            return [];
        }

        try {
            $items = Ui::crm()->driver()->activity($link->object, (string) $link->remote_id, static::$limit);
        } catch (CrmException $e) {
            $this->error = $e->getMessage();

            return [];
        }

        return collect($items)->keyBy('id')->all();
    }
}
