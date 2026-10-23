<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Tests\Fixtures;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * HubSpot API responses in the shape the CRM v3/v4 API documents (objects, batch upsert, search, associations,
 * properties, account details, errors). Every request made in a test is recorded for assertions.
 */
class HubSpot
{
    public const BASE = 'https://api.hubapi.com';

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public static function object(string $id, array $properties = []): array
    {
        return [
            'id' => $id,
            'properties' => ['hs_object_id' => $id, 'createdate' => '2026-10-20T09:00:00.000Z', 'hs_lastmodifieddate' => '2026-10-23T10:15:00.000Z', ...$properties],
            'createdAt' => '2026-10-20T09:00:00.000Z',
            'updatedAt' => '2026-10-23T10:15:00.000Z',
            'archived' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function batch(string ...$ids): array
    {
        return [
            'status' => 'COMPLETE',
            'results' => array_map(fn (string $id): array => [...static::object($id), 'new' => false], $ids),
            'startedAt' => '2026-10-23T10:15:00.000Z',
            'completedAt' => '2026-10-23T10:15:00.100Z',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function search(string ...$ids): array
    {
        return ['total' => count($ids), 'results' => array_map(fn (string $id): array => static::object($id), $ids)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function error(int $status, string $message, string $category = 'VALIDATION_ERROR'): array
    {
        return ['status' => 'error', 'message' => $message, 'correlationId' => 'b4f3f3a2-0000-4000-8000-000000000000', 'category' => $category];
    }

    /**
     * @return array<string, mixed>
     */
    public static function properties(string ...$names): array
    {
        return ['results' => array_map(fn (string $name): array => [
            'name' => $name,
            'label' => ucfirst(str_replace('_', ' ', $name)),
            'type' => 'string',
            'fieldType' => 'text',
            'calculated' => false,
            'modificationMetadata' => ['archivable' => true, 'readOnlyDefinition' => true, 'readOnlyValue' => in_array($name, ['hs_object_id', 'createdate'], true)],
        ], $names)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function association(): array
    {
        return ['status' => 'COMPLETE', 'results' => [['from' => ['id' => '1'], 'to' => ['id' => '2'], 'associationSpec' => ['associationCategory' => 'HUBSPOT_DEFINED', 'associationTypeId' => 279]]]];
    }

    /**
     * The JSON body as sent on the wire (decoded to arrays).
     *
     * @return array<string, mixed>
     */
    public static function body(Request $request): array
    {
        return (array) json_decode($request->body(), true);
    }

    /**
     * Requests sent so far, as "METHOD path".
     *
     * @return array<int, string>
     */
    public static function sent(): array
    {
        return Http::recorded()->map(fn (array $pair): string => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
    }

    /**
     * @return array<int, Request>
     */
    public static function requests(): array
    {
        return Http::recorded()->map(fn (array $pair): Request => $pair[0])->values()->all();
    }
}
