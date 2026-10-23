<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Actions;

use AmjadIqbal\FilamentCrmSync\CrmSyncPlugin;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use AmjadIqbal\FilamentCrmSync\Support\Ui;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * Open the record in the CRM (new tab). Shown once the record has synced. ->object('company') picks which mapping.
 */
class OpenInCrmAction extends Action
{
    protected ?string $object = null;

    public static function getDefaultName(): ?string
    {
        return 'openInCrm';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(fn (): string => Ui::t('actions.open', ['crm' => Ui::crmLabel()]))
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->color('gray')
            ->url(fn (?Model $record): ?string => $this->linkUrl($record), shouldOpenInNewTab: true)
            ->visible(fn (?Model $record): bool => $this->linkUrl($record) !== null && CrmSyncPlugin::get()->can('view', $record));
    }

    public function object(?string $object): static
    {
        $this->object = $object;

        return $this;
    }

    protected function linkUrl(?Model $record): ?string
    {
        if ($record === null) {
            return null;
        }

        if ($record instanceof CrmSyncLink) {
            return Ui::recordUrl($record);
        }

        $link = collect(Ui::crm()->links($record))
            ->filter(fn (CrmSyncLink $l): bool => filled($l->remote_id) && ($this->object === null || $l->object === $this->object))
            ->sortBy(fn (CrmSyncLink $l): int => array_search($l->object, ['contact', 'company', 'deal'], true) === false ? 9 : (int) array_search($l->object, ['contact', 'company', 'deal'], true))
            ->first();

        return $link ? Ui::recordUrl($link) : null;
    }
}
