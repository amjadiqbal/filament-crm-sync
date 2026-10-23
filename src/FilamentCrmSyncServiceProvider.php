<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync;

use AmjadIqbal\FilamentCrmSync\Widgets\CrmActivityWidget;
use AmjadIqbal\FilamentCrmSync\Widgets\CrmRecordWidget;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class FilamentCrmSyncServiceProvider extends PackageServiceProvider
{
    public static string $name = 'filament-crm-sync';

    public function configurePackage(Package $package): void
    {
        $package
            ->name(static::$name)
            ->hasConfigFile('crm-sync')
            ->hasTranslations()
            ->hasMigration('create_crm_sync_links_table')
            ->runsMigrations();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(CrmSync::class);
    }

    public function packageBooted(): void
    {
        // Queued syncs started per second, shared by all workers (the job's RateLimited middleware).
        RateLimiter::for('crm-sync', fn (): Limit => Limit::perSecond(max(1, (int) config('crm-sync.queue.jobs_per_second', 4))));

        // Registered by name, so the widgets' Livewire updates resolve wherever they are placed.
        Livewire::component('amjadiqbal.filament-crm-sync.crm-record-widget', CrmRecordWidget::class);
        Livewire::component('amjadiqbal.filament-crm-sync.crm-activity-widget', CrmActivityWidget::class);
    }
}
