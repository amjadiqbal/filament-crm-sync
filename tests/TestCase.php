<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Tests;

use AmjadIqbal\FilamentCrmSync\CrmSync;
use AmjadIqbal\FilamentCrmSync\FilamentCrmSyncServiceProvider;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\AdminPanelProvider;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Deal;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Lead;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\User;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Kirschbaum\PowerJoins\PowerJoinsServiceProvider;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider;

abstract class TestCase extends Orchestra
{
    public const TOKEN = 'pat-test-fake-token-for-unit-tests';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Sleep::fake();
        Cache::flush();
        RateLimiter::clear('filament-crm-sync:sync:1');
        app(CrmSync::class)->flush();
    }

    protected function getPackageProviders($app): array
    {
        $providers = [
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            BladeCaptureDirectiveServiceProvider::class,
            PowerJoinsServiceProvider::class,
            LivewireServiceProvider::class,
            SupportServiceProvider::class,
            ActionsServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            'Filament\\QueryBuilder\\QueryBuilderServiceProvider',
            SchemasServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentServiceProvider::class,
            FilamentCrmSyncServiceProvider::class,
            AdminPanelProvider::class,
        ];

        return array_values(array_filter($providers, 'class_exists'));
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('crm-sync.drivers.hubspot.token', self::TOKEN);
        $app['config']->set('crm-sync.drivers.hubspot.portal_id', '4711');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::dropAllTables();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('leads', function (Blueprint $table): void {
            $table->id();
            $table->string('first_name');
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('company_name')->nullable();
            $table->string('website')->nullable();
            $table->boolean('consent')->default(true);
            $table->timestamps();
        });

        Schema::create('deals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lead_id')->nullable();
            $table->string('title');
            $table->decimal('amount', 10, 2)->nullable();
            $table->string('stage')->default('appointmentscheduled');
            $table->timestamp('closes_at')->nullable();
            $table->timestamps();
        });

        (require __DIR__.'/../database/migrations/create_crm_sync_links_table.php')->up();
    }

    protected function makeUser(string $name = 'Admin'): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'password' => 'secret-password',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeLead(array $attributes = []): Lead
    {
        return Lead::query()->create([
            'first_name' => 'Jane',
            'last_name' => 'Cooper',
            'email' => 'Jane.Cooper@Example.com',
            'phone' => '+1 555 0100',
            'company_name' => 'Acme Inc',
            'website' => 'https://www.acme.test/about',
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeDeal(?Lead $lead = null, array $attributes = []): Deal
    {
        return Deal::query()->create([
            'lead_id' => $lead?->id,
            'title' => 'Q4 renewal',
            'amount' => 1200,
            ...$attributes,
        ]);
    }
}
