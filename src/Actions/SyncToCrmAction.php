<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Actions;

use AmjadIqbal\FilamentCrmSync\CrmSyncPlugin;
use AmjadIqbal\FilamentCrmSync\Exceptions\CrmException;
use AmjadIqbal\FilamentCrmSync\Support\Ui;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * Push one record to the CRM. Runs in the request by default, so the result shows at once; ->queue() queues it.
 * Works as a table row action and as a page header action.
 */
class SyncToCrmAction extends Action
{
    protected bool $shouldQueue = false;

    public static function getDefaultName(): ?string
    {
        return 'syncToCrm';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(fn (): string => Ui::t('actions.sync', ['crm' => Ui::crmLabel()]))
            ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
            ->color('gray')
            ->visible(fn (?Model $record): bool => $record !== null && Ui::crm()->isMapped($record) && CrmSyncPlugin::get()->can('sync', $record))
            ->action(function (Model $record): void {
                abort_unless(CrmSyncPlugin::get()->can('sync', $record), 403);

                $plugin = CrmSyncPlugin::get();
                $wait = Ui::throttle($plugin->getSyncsPerMinute(), CrmSyncPlugin::user()?->getAuthIdentifier());

                if ($wait > 0) {
                    Notification::make()->title(Ui::t('notifications.throttled', ['seconds' => $wait]))->danger()->send();

                    return;
                }

                if ($this->shouldQueue) {
                    Ui::crm()->queue($record, force: true);

                    Notification::make()->title(Ui::t('notifications.queued_one', ['crm' => Ui::crmLabel()]))->success()->send();

                    return;
                }

                try {
                    $result = Ui::crm()->syncNow($record);
                } catch (CrmException $e) {
                    report($e);
                    Notification::make()->title(Ui::t('notifications.failed', ['crm' => Ui::crmLabel()]))->body($e->getMessage())->danger()->send();

                    return;
                }

                $title = match (true) {
                    ! $result->ok() => Ui::t('notifications.failed', ['crm' => Ui::crmLabel()]),
                    $result->deferred !== [] => Ui::t('notifications.deferred', ['crm' => Ui::crmLabel()]),
                    default => Ui::t('notifications.synced', ['crm' => Ui::crmLabel()]),
                };

                Notification::make()
                    ->title($title)
                    ->body($result->summary())
                    ->{$result->ok() ? 'success' : 'danger'}()
                    ->send();
            });
    }

    /**
     * Queue the sync instead of running it in the request.
     */
    public function queue(bool $condition = true): static
    {
        $this->shouldQueue = $condition;

        return $this;
    }
}
