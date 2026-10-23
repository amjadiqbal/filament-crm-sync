<?php

declare(strict_types=1);

use AmjadIqbal\FilamentCrmSync\Contracts\CrmDriver;
use AmjadIqbal\FilamentCrmSync\CrmSync;
use AmjadIqbal\FilamentCrmSync\Exceptions\CrmException;
use AmjadIqbal\FilamentCrmSync\Exceptions\RateLimitedException;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\HubSpot;
use AmjadIqbal\FilamentCrmSync\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

function hubspot(): CrmDriver
{
    return app(CrmSync::class)->driver();
}

it('upserts a contact by email in one batch call with the bearer token', function (): void {
    Http::fake(['api.hubapi.com/crm/v3/objects/contacts/batch/upsert' => Http::response(HubSpot::batch('501'))]);

    $id = hubspot()->upsert('contact', ['firstname' => 'Jane'], null, ['email', 'jane@example.com']);

    expect($id)->toBe('501');
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
        && $r->header('Authorization') === ['Bearer '.TestCase::TOKEN]
        && HubSpot::body($r)['inputs'][0] === ['id' => 'jane@example.com', 'idProperty' => 'email', 'properties' => ['firstname' => 'Jane']]);
});

it('updates a known record by id, and finds it again when it was deleted in HubSpot', function (): void {
    Http::fake([
        'api.hubapi.com/crm/v3/objects/contacts/501' => Http::response(HubSpot::object('501')),
        'api.hubapi.com/crm/v3/objects/contacts/999' => Http::response(HubSpot::error(404, 'resource not found', 'OBJECT_NOT_FOUND'), 404),
        'api.hubapi.com/crm/v3/objects/contacts/batch/upsert' => Http::response(HubSpot::batch('777')),
    ]);

    expect(hubspot()->upsert('contact', ['firstname' => 'Jane'], '501', ['email', 'jane@example.com']))->toBe('501')
        ->and(hubspot()->upsert('contact', ['firstname' => 'Jane'], '999', ['email', 'jane@example.com']))->toBe('777')
        ->and(HubSpot::sent())->toBe([
            'PATCH /crm/v3/objects/contacts/501',
            'PATCH /crm/v3/objects/contacts/999',
            'POST /crm/v3/objects/contacts/batch/upsert',
        ]);
});

it('matches companies by searching the identity property, then updates or creates', function (): void {
    Http::fakeSequence('api.hubapi.com/crm/v3/objects/companies/search')
        ->push(HubSpot::search('901'))
        ->push(HubSpot::search());
    Http::fake([
        'api.hubapi.com/crm/v3/objects/companies/901' => Http::response(HubSpot::object('901')),
        'api.hubapi.com/crm/v3/objects/companies' => Http::response(HubSpot::object('902'), 201),
    ]);

    expect(hubspot()->upsert('company', ['name' => 'Acme'], null, ['domain', 'acme.test']))->toBe('901')
        ->and(hubspot()->upsert('company', ['name' => 'Globex'], null, ['domain', 'globex.test']))->toBe('902');

    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/companies/search')
        && HubSpot::body($r)['filterGroups'][0]['filters'][0] === ['propertyName' => 'domain', 'operator' => 'EQ', 'value' => 'acme.test']);
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/crm/v3/objects/companies')
        && HubSpot::body($r)['properties'] === ['name' => 'Globex', 'domain' => 'globex.test']);
});

it('waits for Retry-After on 429 and retries in the request', function (): void {
    Http::fakeSequence('api.hubapi.com/crm/v3/objects/deals')
        ->push(HubSpot::error(429, 'You have reached your ten_secondly_rolling limit.', 'RATE_LIMITS'), 429, ['Retry-After' => '3'])
        ->push(HubSpot::object('31', ['dealname' => 'Q4']), 201);

    expect(hubspot()->upsert('deal', ['dealname' => 'Q4']))->toBe('31');

    Sleep::assertSleptTimes(1);
    Sleep::assertSequence([Sleep::for(3)->seconds()]);
});

it('throws RateLimitedException with the wait when waiting is off (queued syncs)', function (): void {
    Http::fake(['api.hubapi.com/*' => Http::response(HubSpot::error(429, 'limit', 'RATE_LIMITS'), 429)]);

    try {
        hubspot()->waitOnRateLimit(false)->upsert('deal', ['dealname' => 'Q4']);
        $this->fail('Expected a RateLimitedException');
    } catch (RateLimitedException $e) {
        expect($e->retryAfter)->toBe(10)->and($e->status)->toBe(429);
    } finally {
        hubspot()->waitOnRateLimit(true);
    }

    Sleep::assertNeverSlept();
});

it('backs off for an hour on the daily limit', function (): void {
    Http::fake(['api.hubapi.com/*' => Http::response(['status' => 'error', 'message' => 'daily limit', 'policyName' => 'DAILY'], 429)]);

    expect(fn () => hubspot()->upsert('deal', ['dealname' => 'Q4']))
        ->toThrow(fn (RateLimitedException $e) => expect($e->retryAfter)->toBe(3600));
});

it('retries server errors twice, then reports them', function (): void {
    Http::fake(['api.hubapi.com/*' => Http::response(HubSpot::error(502, 'Bad gateway', 'INTERNAL'), 502)]);

    expect(fn () => hubspot()->upsert('deal', ['dealname' => 'Q4']))->toThrow(CrmException::class, 'Bad gateway');
    expect(HubSpot::sent())->toHaveCount(3);
});

it('turns 401 and 403 into readable messages and never shows the token', function (): void {
    Http::fake([
        'api.hubapi.com/crm/v3/objects/contacts' => Http::response(HubSpot::error(401, 'Authentication credentials not found. Token '.TestCase::TOKEN.' is invalid', 'INVALID_AUTHENTICATION'), 401),
        'api.hubapi.com/crm/v3/objects/deals' => Http::response(HubSpot::error(403, 'This app hasn\'t been granted all required scopes: crm.objects.deals.write. Bearer '.TestCase::TOKEN, 'MISSING_SCOPES'), 403),
    ]);

    expect(fn () => hubspot()->upsert('contact', ['firstname' => 'x']))
        ->toThrow(fn (CrmException $e) => expect($e->getMessage())->toContain('401')->not->toContain(TestCase::TOKEN));

    try {
        hubspot()->upsert('deal', ['dealname' => 'x']);
    } catch (CrmException $e) {
        expect($e->getMessage())->toContain('crm.objects.deals.write')->not->toContain(TestCase::TOKEN)->not->toContain('pat-test');
    }
});

it('makes no request without a token', function (): void {
    config()->set('crm-sync.drivers.hubspot.token', null);
    app(CrmSync::class)->flush();

    expect(hubspot()->isConfigured())->toBeFalse()
        ->and(fn () => hubspot()->upsert('contact', []))->toThrow(CrmException::class, 'CRM_SYNC_HUBSPOT_TOKEN');

    Http::assertNothingSent();
});

it('associates records with the v4 default association', function (): void {
    Http::fake(['api.hubapi.com/crm/v4/*' => Http::response(HubSpot::association())]);

    hubspot()->associate('deal', '31', 'contact', '501');

    expect(HubSpot::sent())->toBe(['PUT /crm/v4/objects/deals/31/associations/default/contacts/501']);
});

it('reads a record, caches it, and forgets it after a sync', function (): void {
    Http::fake(['api.hubapi.com/crm/v3/objects/contacts/501*' => Http::response(HubSpot::object('501', ['email' => 'jane@example.com']))]);

    expect(hubspot()->find('contact', '501', ['email'])['email'])->toBe('jane@example.com');
    hubspot()->find('contact', '501', ['email']);
    expect(HubSpot::sent())->toHaveCount(1);

    hubspot()->forget('contact', '501');
    hubspot()->find('contact', '501', ['email']);
    expect(HubSpot::sent())->toHaveCount(2);
});

it('returns null for a record deleted in HubSpot', function (): void {
    Http::fake(['api.hubapi.com/*' => Http::response(HubSpot::error(404, 'not found', 'OBJECT_NOT_FOUND'), 404)]);

    expect(hubspot()->find('contact', '404'))->toBeNull();
});

it('reads recent activity newest first, as plain text, skipping types the app has no scope for', function (): void {
    Http::fake([
        'api.hubapi.com/crm/v3/objects/contacts/501*' => Http::response([
            ...HubSpot::object('501'),
            'associations' => [
                'notes' => ['results' => [['id' => '11', 'type' => 'contact_to_note']]],
                'emails' => ['results' => [['id' => '21', 'type' => 'contact_to_email']]],
                'calls' => ['results' => [['id' => '31', 'type' => 'contact_to_call']]],
            ],
        ]),
        'api.hubapi.com/crm/v3/objects/notes/batch/read' => Http::response(['status' => 'COMPLETE', 'results' => [
            ['id' => '11', 'properties' => ['hs_timestamp' => '2026-10-21T08:00:00.000Z', 'hs_note_body' => '<p>Asked for a <b>demo</b></p>']],
        ]]),
        'api.hubapi.com/crm/v3/objects/emails/batch/read' => Http::response(['status' => 'COMPLETE', 'results' => [
            ['id' => '21', 'properties' => ['hs_timestamp' => '2026-10-22T08:00:00.000Z', 'hs_email_subject' => 'Pricing', 'hs_email_text' => 'Here are our plans']],
        ]]),
        'api.hubapi.com/crm/v3/objects/calls/batch/read' => Http::response(HubSpot::error(403, 'missing scope', 'MISSING_SCOPES'), 403),
    ]);

    $items = hubspot()->activity('contact', '501');

    expect($items)->toHaveCount(2)
        ->and($items[0])->toMatchArray(['type' => 'email', 'title' => 'Pricing', 'body' => 'Here are our plans'])
        ->and($items[1])->toMatchArray(['type' => 'note', 'title' => null, 'body' => 'Asked for a demo']);
});

it('lists properties with their read-only flag', function (): void {
    Http::fake(['api.hubapi.com/crm/v3/properties/contacts' => Http::response(HubSpot::properties('email', 'firstname', 'hs_object_id'))]);

    expect(hubspot()->properties('contact'))->toMatchArray([
        'email' => ['label' => 'Email', 'read_only' => false],
        'hs_object_id' => ['label' => 'Hs object id', 'read_only' => true],
    ]);
});

it('builds record links from the configured portal, or the account details', function (): void {
    expect(hubspot()->recordUrl('company', '901'))->toBe('https://app.hubspot.com/contacts/4711/record/0-2/901');

    config()->set('crm-sync.drivers.hubspot.portal_id', null);
    app(CrmSync::class)->flush();
    Http::fake(['api.hubapi.com/account-info/v3/details' => Http::response(['portalId' => 62515, 'uiDomain' => 'app-eu1.hubspot.com', 'accountType' => 'DEVELOPER_TEST'])]);

    expect(hubspot()->recordUrl('contact', '501'))->toBe('https://app-eu1.hubspot.com/contacts/62515/record/0-1/501');
    hubspot()->recordUrl('deal', '31');
    expect(HubSpot::sent())->toHaveCount(1);
});

it('tests the connection', function (): void {
    Http::fake(['api.hubapi.com/crm/v3/objects/contacts*' => Http::response(['results' => []])]);

    expect(hubspot()->check())->toBe('Account 4711');
});
