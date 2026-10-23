<?php

declare(strict_types=1);

use AmjadIqbal\FilamentCrmSync\CrmSync;
use AmjadIqbal\FilamentCrmSync\CrmSyncPlugin;
use AmjadIqbal\FilamentCrmSync\Jobs\SyncRecordToCrm;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use AmjadIqbal\FilamentCrmSync\Pages\CrmSyncLog;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\HubSpot;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Resources\LeadResource\ListLeads;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Resources\LeadResource\ViewLead;
use AmjadIqbal\FilamentCrmSync\Tests\TestCase;
use AmjadIqbal\FilamentCrmSync\Widgets\CrmActivityWidget;
use AmjadIqbal\FilamentCrmSync\Widgets\CrmRecordWidget;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    $this->actingAs($this->makeUser());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function fakeUiHubSpot(): void
{
    Http::fake([
        'api.hubapi.com/crm/v3/objects/contacts/batch/upsert' => Http::response(HubSpot::batch('501')),
        'api.hubapi.com/crm/v3/objects/companies/search' => Http::response(HubSpot::search('901')),
        'api.hubapi.com/crm/v3/objects/companies/901*' => Http::response(HubSpot::object('901', ['name' => 'Acme Inc', 'domain' => 'acme.test'])),
        'api.hubapi.com/crm/v3/objects/contacts/501*' => Http::response([
            ...HubSpot::object('501', ['email' => 'jane.cooper@example.com', 'firstname' => 'Jane', 'lastname' => 'Cooper', 'lifecyclestage' => 'lead']),
            'associations' => ['notes' => ['results' => [['id' => '11', 'type' => 'contact_to_note']]]],
        ]),
        'api.hubapi.com/crm/v3/objects/notes/batch/read' => Http::response(['status' => 'COMPLETE', 'results' => [
            ['id' => '11', 'properties' => ['hs_timestamp' => '2026-10-21T08:00:00.000Z', 'hs_note_body' => 'Asked for a demo']],
        ]]),
        'api.hubapi.com/crm/v3/properties/contacts' => Http::response(HubSpot::properties('email', 'firstname', 'lastname', 'phone', 'company', 'lifecyclestage')),
        'api.hubapi.com/crm/v3/properties/companies' => Http::response(HubSpot::properties('name')),
        'api.hubapi.com/crm/v3/properties/deals' => Http::response(HubSpot::properties('dealname', 'amount', 'dealstage', 'pipeline', 'closedate')),
        'api.hubapi.com/crm/v3/objects/contacts*' => Http::response(['results' => []]),
        'api.hubapi.com/crm/v4/*' => Http::response(HubSpot::association()),
    ]);
}

it('shows the sync status column, then syncs a row and updates it', function (): void {
    fakeUiHubSpot();
    $lead = $this->makeLead();

    livewire(ListLeads::class)
        ->assertOk()
        ->assertSee('Not synced')
        ->callTableAction('syncToCrm', $lead)
        ->assertNotified('Synced to HubSpot')
        ->assertSee('Synced');

    expect(app(CrmSync::class)->link($lead, 'contact')->remote_id)->toBe('501');
});

it('shows a failed sync with its error', function (): void {
    $lead = $this->makeLead();
    CrmSyncLink::for($lead, 'contact')->fill(['status' => 'failed', 'last_error' => 'The CRM returned an error: Property values were not valid'])->save();

    livewire(ListLeads::class)->assertSee('Failed')->assertSee('Property values were not valid');
});

it('queues the selected records with the bulk action', function (): void {
    Queue::fake();
    $a = $this->makeLead();
    $b = $this->makeLead(['email' => 'globex@example.com']);

    livewire(ListLeads::class)
        ->callTableBulkAction('syncToCrmBulk', [$a, $b])
        ->assertNotified('2 records queued for HubSpot');

    Queue::assertPushed(SyncRecordToCrm::class, 2);
});

it('shows the HubSpot record and its activity on the view page, with an open link', function (): void {
    fakeUiHubSpot();
    $lead = $this->makeLead();
    app(CrmSync::class)->syncNow($lead);

    livewire(ViewLead::class, ['record' => $lead->getKey()])
        ->assertOk()
        ->assertActionVisible('syncToCrm')
        ->assertActionHasUrl('openInCrm', 'https://app.hubspot.com/contacts/4711/record/0-1/501');

    livewire(CrmRecordWidget::class, ['record' => $lead])
        ->assertOk()
        ->assertSee('In HubSpot')
        ->assertSee('jane.cooper@example.com')
        ->assertSee('lifecyclestage')
        ->assertSee('Acme Inc');

    livewire(CrmActivityWidget::class, ['record' => $lead])
        ->assertOk()
        ->assertSee('Recent HubSpot activity')
        ->assertSee('Asked for a demo');
});

it('shows an empty state before the first sync, and the error when HubSpot fails', function (): void {
    $lead = $this->makeLead();

    livewire(CrmRecordWidget::class, ['record' => $lead])->assertSee('Not in HubSpot yet');

    CrmSyncLink::for($lead, 'contact')->fill(['status' => 'synced', 'remote_id' => '501'])->save();
    Http::fake(['api.hubapi.com/*' => Http::response(HubSpot::error(401, 'expired '.TestCase::TOKEN), 401)]);

    livewire(CrmRecordWidget::class, ['record' => $lead])
        ->assertSee('Could not load the CRM data')
        ->assertSee('rejected the token')
        ->assertDontSee('pat-test');
});

it('lists every sync on the log page, filters and retries', function (): void {
    Queue::fake();
    $lead = $this->makeLead();
    CrmSyncLink::for($lead, 'contact')->fill(['status' => 'failed', 'last_error' => 'boom'])->save();
    CrmSyncLink::for($lead, 'company')->fill(['status' => 'synced', 'remote_id' => '901', 'synced_at' => now()])->save();

    $failed = CrmSyncLink::query()->where('object', 'contact')->first();
    $synced = CrmSyncLink::query()->where('object', 'company')->first();

    livewire(CrmSyncLog::class)
        ->assertOk()
        ->assertSee('HubSpot token set')
        ->assertCanSeeTableRecords([$failed, $synced])
        ->filterTable('status', 'failed')
        ->assertCanSeeTableRecords([$failed])
        ->assertCanNotSeeTableRecords([$synced])
        ->callTableAction('retry', $failed)
        ->assertNotified('1 records queued for HubSpot');

    Queue::assertPushed(SyncRecordToCrm::class, fn (SyncRecordToCrm $job): bool => $job->objects === ['contact'] && $job->force);
});

it('tests the connection from the log page', function (): void {
    fakeUiHubSpot();

    livewire(CrmSyncLog::class)->callAction('testConnection')->assertNotified('Connected to HubSpot');
});

it('reports a failed connection test without the token', function (): void {
    Http::fake(['api.hubapi.com/*' => Http::response(HubSpot::error(401, 'bad token '.TestCase::TOKEN), 401)]);

    livewire(CrmSyncLog::class)->callAction('testConnection')->assertNotified('Could not connect to HubSpot');
});

it('reports mapped properties HubSpot does not have', function (): void {
    fakeUiHubSpot();
    $lead = $this->makeLead();
    CrmSyncLink::for($lead, 'contact')->fill(['status' => 'synced', 'remote_id' => '501'])->save();

    // Lead maps company.domain, which the faked company properties lack.
    livewire(CrmSyncLog::class)->callAction('checkMappings')->assertNotified('1 mapping problems');
});

it('hides actions and the page from users who may not sync or view', function (): void {
    $lead = $this->makeLead();
    CrmSyncPlugin::get()->authorizeUsing(fn (string $ability): bool => false);

    try {
        livewire(ListLeads::class)->assertTableActionHidden('syncToCrm', $lead);
        expect(CrmSyncLog::canAccess())->toBeFalse();
    } finally {
        CrmSyncPlugin::get()->authorizeUsing(null);
    }
});

it('uses the app gates when they are defined', function (): void {
    $lead = $this->makeLead();
    Gate::define('syncToCrm', fn ($user, $record = null): bool => false);
    Gate::define('viewCrmSync', fn ($user): bool => true);

    livewire(ListLeads::class)->assertTableActionHidden('syncToCrm', $lead);
    expect(CrmSyncLog::canAccess())->toBeTrue();
});

it('throttles manual syncs per user', function (): void {
    $this->freezeTime();
    fakeUiHubSpot();
    $lead = $this->makeLead();
    CrmSyncPlugin::get()->syncsPerMinute(1);

    try {
        livewire(ListLeads::class)
            ->callTableAction('syncToCrm', $lead)
            ->callTableAction('syncToCrm', $lead)
            ->assertNotified('Too many syncs. Try again in 60 seconds.');
    } finally {
        CrmSyncPlugin::get()->syncsPerMinute(20);
    }
});

it('tells the user when an in-request sync was queued after a rate limit', function (): void {
    Queue::fake();
    Http::fake(['api.hubapi.com/*' => Http::response(HubSpot::error(429, 'limit', 'RATE_LIMITS'), 429, ['Retry-After' => '30'])]);
    $lead = $this->makeLead();

    livewire(ListLeads::class)
        ->callTableAction('syncToCrm', $lead)
        ->assertNotified('HubSpot rate limit reached: queued to retry');

    Queue::assertPushed(SyncRecordToCrm::class, 1);
});

it('hides the bulk action from users who may not sync', function (): void {
    CrmSyncPlugin::get()->authorizeUsing(fn (string $ability): bool => $ability !== 'sync');

    try {
        livewire(ListLeads::class)->assertTableBulkActionHidden('syncToCrmBulk');
    } finally {
        CrmSyncPlugin::get()->authorizeUsing(null);
    }
});
