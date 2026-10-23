<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Actions;

use AmjadIqbal\FilamentCrmSync\CrmSyncPlugin;
use AmjadIqbal\FilamentCrmSync\Support\Ui;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Queue a sync for every selected record (or run them in the request when queueing is off in config).
 */
class SyncToCrmBulkAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'syncToCrmBulk';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(fn (): string => Ui::t('actions.sync', ['crm' => Ui::crmLabel()]))
            ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
            ->color('gray')
            ->visible(fn (): bool => CrmSyncPlugin::get()->can('sync'))
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedArrowPathRoundedSquare)
            ->modalIconColor('gray')
            ->modalHeading(fn (): string => Ui::t('actions.bulk_heading', ['crm' => Ui::crmLabel()]))
            ->modalDescription(Ui::t('actions.bulk_description'))
            ->modalSubmitActionLabel(fn (): string => Ui::t('actions.sync', ['crm' => Ui::crmLabel()]))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): void {
                $plugin = CrmSyncPlugin::get();
                $wait = Ui::throttle($plugin->getSyncsPerMinute(), CrmSyncPlugin::user()?->getAuthIdentifier());

                if ($wait > 0) {
                    Notification::make()->title(Ui::t('notifications.throttled', ['seconds' => $wait]))->danger()->send();

                    return;
                }

                $queued = 0;
                $skipped = 0;
                $failed = 0;

                /** @var Model $record */
                foreach ($records as $record) {
                    if (! Ui::crm()->isMapped($record) || ! $plugin->can('sync', $record)) {
                        $skipped++;

                        continue;
                    }

                    $result = Ui::crm()->queue($record, force: true);
                    $queued++;

                    if ($result !== null && ! $result->ok()) {
                        $failed++;
                    }
                }

                $body = $skipped > 0 ? Ui::t('notifications.skipped', ['count' => $skipped]) : null;

                if ($failed > 0) {
                    $body = trim(($body ?? '').' '.Ui::t('notifications.bulk_failed', ['count' => $failed]));
                }

                Notification::make()
                    ->title(config('crm-sync.queue.enabled', true)
                        ? Ui::t('notifications.queued_many', ['count' => $queued, 'crm' => Ui::crmLabel()])
                        : Ui::t('notifications.synced_many', ['count' => $queued - $failed, 'crm' => Ui::crmLabel()]))
                    ->body($body)
                    ->{$failed > 0 ? 'danger' : 'success'}()
                    ->send();
            });
    }
}
