<?php

declare(strict_types=1);

use AmjadIqbal\FilamentCrmSync\Mapping\CrmMapping;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Lead;
use Illuminate\Support\Carbon;

enum Stage: string
{
    case Won = 'closedwon';
}

it('normalizes values the way the CRM API takes them', function (mixed $value, ?string $expected): void {
    expect(CrmMapping::normalize($value))->toBe($expected);
})->with([
    'string' => ['  Jane ', 'Jane'],
    'empty' => ['', null],
    'null' => [null, null],
    'int' => [42, '42'],
    'float' => [12.5, '12.5'],
    'true' => [true, 'true'],
    'false' => [false, 'false'],
    'enum' => [Stage::Won, 'closedwon'],
    'date' => [Carbon::parse('2026-10-23 14:00:00', 'Asia/Karachi'), '2026-10-23T09:00:00.000Z'],
    'list' => [['a', 'b'], 'a;b'],
]);

it('reads attributes, dot paths and closures, and drops empty values unless asked', function (): void {
    $lead = new Lead(['first_name' => 'Jane', 'last_name' => null, 'email' => 'JANE@EXAMPLE.COM']);
    $mapping = CrmMapping::contact()->identifyBy('email')->fields([
        'firstname' => 'first_name',
        'lastname' => 'last_name',
        'jobtitle' => fn (Lead $l): string => 'Buyer',
    ]);

    expect($mapping->properties($lead))->toBe(['firstname' => 'Jane', 'jobtitle' => 'Buyer'])
        ->and($mapping->keepNulls()->properties($lead))->toBe(['firstname' => 'Jane', 'lastname' => '', 'jobtitle' => 'Buyer'])
        ->and($mapping->identity($lead))->toBe(['email', 'jane@example.com'])
        ->and($mapping->propertyNames())->toBe(['email', 'firstname', 'lastname', 'jobtitle']);
});
