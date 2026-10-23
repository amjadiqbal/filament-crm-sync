<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Tests\Fixtures;

use AmjadIqbal\FilamentCrmSync\CrmSync;
use AmjadIqbal\FilamentCrmSync\CrmSyncPlugin;
use AmjadIqbal\FilamentCrmSync\Mapping\CrmMapping;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Resources\LeadResource;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->resources([LeadResource::class])
            ->plugin(CrmSyncPlugin::make())
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
            ]);
    }

    public function boot(): void
    {
        app(CrmSync::class)->map(Deal::class, fn (): array => [
            CrmMapping::deal()
                ->fields([
                    'dealname' => 'title',
                    'amount' => 'amount',
                    'dealstage' => 'stage',
                    'pipeline' => fn (): string => 'default',
                    'closedate' => 'closes_at',
                ])
                ->associate('contact', 'lead'),
        ]);
    }
}
