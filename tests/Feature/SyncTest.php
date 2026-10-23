<?php

declare(strict_types=1);

use AmjadIqbal\FilamentCrmSync\CrmSync;
use AmjadIqbal\FilamentCrmSync\Drivers\HubSpotDriver;
use AmjadIqbal\FilamentCrmSync\Jobs\SyncRecordToCrm;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use AmjadIqbal\FilamentCrmSync\Support\RecordSyncer;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\HubSpot;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Lead;
use AmjadIqbal\FilamentCrmSync\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function crm(): CrmSync
{
    return app(CrmSync::class);
}

function fakeHubSpot(): void
{
    Http::fake([
        'api.hubapi.com/crm/v3/objects/contacts/batch/upsert' => Http::response(HubSpot::batch('501')),
        'api.hubapi.com/crm/v3/objects/companies/search' => Http::response(HubSpot::search()),
        'api.hubapi.com/crm/v3/objects/companies' => Http::response(HubSpot::object('901'), 201),
        'api.hubapi.com/crm/v3/objects/deals' => Http::response(HubSpot::object('31'), 201),
        'api.hubapi.com/crm/v3/objects/*' => Http::response(HubSpot::object('1')),
        'api.hubapi.com/crm/v4/*' => Http::response(HubSpot::association()),
    ]);
}

it('syncs a lead as a contact and a company, stores the ids, and associates them', function (): void {
    fakeHubSpot();
    $lead = $this->makeLead();

    $result = crm()->syncNow($lead);

    expect($result->ok())->toBeTrue()
        ->and($result->synced)->toBe(['contact' => '501', 'company' => '901'])
        ->and(crm()->link($lead, 'contact'))->remote_id->toBe('501')->status->toBe('synced')
        ->and(crm()->link($lead, 'company'))->remote_id->toBe('901')
        ->and(HubSpot::sent())->toBe([
            'POST /crm/v3/objects/contacts/batch/upsert',
            'POST /crm/v3/objects/companies/search',
            'POST /crm/v3/objects/companies',
            'PUT /crm/v4/objects/contacts/501/associations/default/companies/901',
        ]);

    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), 'batch/upsert')
        && HubSpot::body($r)['inputs'][0]['id'] === 'jane.cooper@example.com'
        && HubSpot::body($r)['inputs'][0]['properties'] === ['firstname' => 'Jane', 'lastname' => 'Cooper', 'phone' => '+1 555 0100', 'company' => 'Acme Inc']);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/companies') && HubSpot::body($r)['properties'] === ['name' => 'Acme Inc', 'domain' => 'acme.test']);
});

it('skips unchanged records unless forced, and updates by id when they change', function (): void {
    fakeHubSpot();
    $lead = $this->makeLead();
    crm()->syncNow($lead);
    $before = count(HubSpot::sent());

    $again = crm()->syncNow($lead, force: false);
    expect($again->unchanged)->toBe(['contact', 'company'])
        ->and(HubSpot::sent())->toHaveCount($before + 1); // only the association is re-asserted

    $lead->update(['phone' => '+1 555 0199']);
    crm()->syncNow($lead, force: false);

    expect(array_slice(HubSpot::sent(), $before + 1))->toContain('PATCH /crm/v3/objects/contacts/501');
});

it('skips a mapping whose condition is false', function (): void {
    fakeHubSpot();
    $lead = $this->makeLead(['consent' => false, 'company_name' => null]);

    $result = crm()->syncNow($lead);

    expect($result->skipped)->toBe(['contact', 'company'])->and(HubSpot::sent())->toBe([]);
});

it('fails a mapping with no identity value, without calling the CRM', function (): void {
    fakeHubSpot();
    $lead = $this->makeLead(['email' => null, 'company_name' => null]);

    $result = crm()->syncNow($lead);

    expect($result->failed)->toHaveKey('contact')
        ->and(crm()->link($lead, 'contact'))->status->toBe('failed')->last_error->toContain('"email"')
        ->and(HubSpot::sent())->toBe([]);
});

it('stores a masked error when HubSpot rejects the values', function (): void {
    Http::fake(['api.hubapi.com/*' => Http::response(HubSpot::error(400, 'Property values were not valid: phone. Request had Bearer '.TestCase::TOKEN), 400)]);
    $lead = $this->makeLead(['company_name' => null]);

    crm()->syncNow($lead);
    $link = crm()->link($lead, 'contact');

    expect($link->status)->toBe('failed')
        ->and($link->last_error)->toContain('Property values were not valid')->not->toContain(TestCase::TOKEN);
});

it('syncs a deal mapped with CrmSync::map() and its lead first, then associates them', function (): void {
    fakeHubSpot();
    $lead = $this->makeLead(['company_name' => null]);
    $deal = $this->makeDeal($lead, ['closes_at' => '2026-12-01 15:30:00']);

    $result = crm()->syncNow($deal);

    expect($result->synced)->toBe(['deal' => '31'])
        ->and(crm()->link($lead, 'contact'))->remote_id->toBe('501')
        ->and(HubSpot::sent())->toContain('PUT /crm/v4/objects/deals/31/associations/default/contacts/501');

    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/deals')
        && HubSpot::body($r)['properties'] === ['dealname' => 'Q4 renewal', 'amount' => '1200.00', 'dealstage' => 'appointmentscheduled', 'pipeline' => 'default', 'closedate' => '2026-12-01T15:30:00.000Z']);
});

it('queues a sync and marks the links queued', function (): void {
    Queue::fake();
    $lead = $this->makeLead();

    expect(crm()->queue($lead))->toBeNull()
        ->and(collect(crm()->links($lead))->pluck('status')->all())->toBe(['queued', 'queued']);

    Queue::assertPushed(SyncRecordToCrm::class, fn (SyncRecordToCrm $job): bool => $job->record->is($lead));
});

it('runs a queued sync on the sync queue', function (): void {
    fakeHubSpot();
    $lead = $this->makeLead();

    crm()->queue($lead);

    expect(crm()->link($lead, 'contact'))->status->toBe('synced')->remote_id->toBe('501');
});

it('syncs in the request when queueing is off', function (): void {
    fakeHubSpot();
    config()->set('crm-sync.queue.enabled', false);

    expect(crm()->queue($this->makeLead()))->not->toBeNull()->ok()->toBeTrue();
});

it('releases the job for Retry-After when HubSpot rate-limits it', function (): void {
    Http::fake(['api.hubapi.com/*' => Http::response(HubSpot::error(429, 'limit', 'RATE_LIMITS'), 429, ['Retry-After' => '7'])]);
    $lead = $this->makeLead(['company_name' => null]);

    $job = (new SyncRecordToCrm($lead))->withFakeQueueInteractions();
    $job->handle(crm(), app(RecordSyncer::class));

    $job->assertReleased(7);
    expect(crm()->link($lead, 'contact'))->status->toBe('queued')
        ->and(crm()->driver())->toBeInstanceOf(HubSpotDriver::class);
});

it('marks queued links failed when the job gives up', function (): void {
    Queue::fake();
    $lead = $this->makeLead();
    crm()->queue($lead);

    (new SyncRecordToCrm($lead))->failed(new RuntimeException('Gave up with '.TestCase::TOKEN));

    expect(collect(crm()->links($lead))->pluck('status')->unique()->all())->toBe(['failed'])
        ->and(crm()->link($lead, 'contact')->last_error)->not->toContain(TestCase::TOKEN);
});

it('queues a sync on save for mappings that ask for it', function (): void {
    Queue::fake();
    Lead::$syncOnSave = true;

    try {
        $lead = $this->makeLead();
    } finally {
        Lead::$syncOnSave = false;
    }

    Queue::assertPushed(SyncRecordToCrm::class, fn (SyncRecordToCrm $job): bool => $job->record->is($lead) && $job->objects === ['contact']);
});

it('does not sync on save by default', function (): void {
    Queue::fake();
    $this->makeLead();

    Queue::assertNothingPushed();
    expect(CrmSyncLink::query()->count())->toBe(0);
});

it('keys links by string so UUID keys work too', function (): void {
    fakeHubSpot();
    $lead = $this->makeLead(['company_name' => null]);
    crm()->syncNow($lead);

    expect(CrmSyncLink::query()->first()->syncable_id)->toBe((string) $lead->id)
        ->and($lead->crmSyncLinks()->count())->toBe(1);
});

it('queues a delayed job when an in-request sync hits a long rate limit, so Queued is true', function (): void {
    Queue::fake();
    Http::fake(['api.hubapi.com/*' => Http::response(HubSpot::error(429, 'limit', 'RATE_LIMITS'), 429, ['Retry-After' => '30'])]);
    $lead = $this->makeLead();

    $result = crm()->syncNow($lead);

    expect($result->ok())->toBeTrue()
        ->and($result->deferred)->toBe(['contact', 'company'])
        ->and(collect(crm()->links($lead))->pluck('status')->unique()->all())->toBe(['queued']);

    Queue::assertPushed(SyncRecordToCrm::class, fn (SyncRecordToCrm $job): bool => $job->record->is($lead)
        && $job->objects === ['contact', 'company'] && $job->force && $job->delay === 30);
});

it('marks objects failed after a long rate limit when queueing is off', function (): void {
    Queue::fake();
    config()->set('crm-sync.queue.enabled', false);
    Http::fake(['api.hubapi.com/*' => Http::response(HubSpot::error(429, 'limit', 'RATE_LIMITS'), 429, ['Retry-After' => '30'])]);
    $lead = $this->makeLead(['company_name' => null]);

    $result = crm()->syncNow($lead);

    expect($result->failed)->toHaveKey('contact')
        ->and(crm()->link($lead, 'contact')->status)->toBe('failed');
    Queue::assertNothingPushed();
});

it('removes a record\'s links when it is deleted', function (): void {
    fakeHubSpot();
    $lead = $this->makeLead();
    crm()->syncNow($lead);
    expect(CrmSyncLink::query()->count())->toBe(2);

    $lead->delete();

    expect(CrmSyncLink::query()->count())->toBe(0);
});
