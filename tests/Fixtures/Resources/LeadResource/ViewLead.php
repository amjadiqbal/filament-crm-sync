<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Resources\LeadResource;

use AmjadIqbal\FilamentCrmSync\Actions\OpenInCrmAction;
use AmjadIqbal\FilamentCrmSync\Actions\SyncToCrmAction;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Resources\LeadResource;
use AmjadIqbal\FilamentCrmSync\Widgets\CrmActivityWidget;
use AmjadIqbal\FilamentCrmSync\Widgets\CrmRecordWidget;
use Filament\Resources\Pages\ViewRecord;

class ViewLead extends ViewRecord
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [SyncToCrmAction::make(), OpenInCrmAction::make()];
    }

    protected function getFooterWidgets(): array
    {
        return [CrmRecordWidget::class, CrmActivityWidget::class];
    }
}
