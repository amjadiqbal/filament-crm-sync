<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Drivers;

use AmjadIqbal\FilamentCrmSync\Contracts\CrmDriver;
use AmjadIqbal\FilamentCrmSync\Exceptions\CrmException;
use AmjadIqbal\FilamentCrmSync\Exceptions\RateLimitedException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * HubSpot CRM v3/v4 over a private-app token. Plain HTTP (Laravel's client), so it adds no SDK dependency.
 */
class HubSpotDriver implements CrmDriver
{
    /**
     * Generic object name => [API path name, object type id used in record URLs].
     */
    public const OBJECTS = [
        'contact' => ['contacts', '0-1'],
        'company' => ['companies', '0-2'],
        'deal' => ['deals', '0-3'],
    ];

    /**
     * Activity types read for a record, with the properties that carry their title and body.
     */
    public const ACTIVITY = [
        'notes' => [null, 'hs_note_body'],
        'emails' => ['hs_email_subject', 'hs_email_text'],
        'calls' => ['hs_call_title', 'hs_call_body'],
        'meetings' => ['hs_meeting_title', 'hs_meeting_body'],
        'tasks' => ['hs_task_subject', 'hs_task_body'],
    ];

    protected bool $waitOnRateLimit = true;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(protected array $config = []) {}

    public function name(): string
    {
        return 'hubspot';
    }

    public function label(): string
    {
        return 'HubSpot';
    }

    public function isConfigured(): bool
    {
        return filled($this->config['token'] ?? null);
    }

    public function objects(): array
    {
        return array_keys(static::OBJECTS);
    }

    public function waitOnRateLimit(bool $wait = true): static
    {
        $this->waitOnRateLimit = $wait;

        return $this;
    }

    public function upsert(string $object, array $properties, ?string $remoteId = null, ?array $identity = null): string
    {
        $type = $this->type($object);

        if (filled($remoteId)) {
            try {
                $this->request('PATCH', "/crm/v3/objects/{$type}/{$remoteId}", ['properties' => (object) $properties]);

                return (string) $remoteId;
            } catch (CrmException $e) {
                // Deleted or merged away in HubSpot: find or create it again below.
                if ($e->status !== 404) {
                    throw $e;
                }
            }
        }

        if ($identity !== null) {
            [$property, $value] = $identity;

            // Contacts have a unique email, so HubSpot upserts by it in one call, without the search index's delay.
            if ($object === 'contact' && $property === 'email') {
                $response = $this->request('POST', '/crm/v3/objects/contacts/batch/upsert', [
                    'inputs' => [['id' => $value, 'idProperty' => 'email', 'properties' => (object) $properties]],
                ]);

                $id = $response['results'][0]['id'] ?? null;

                if (blank($id)) {
                    throw new CrmException(__('filament-crm-sync::crm-sync.errors.api', ['message' => (string) ($response['errors'][0]['message'] ?? 'no record returned')]));
                }

                return (string) $id;
            }

            $found = $this->search($type, $property, $value);

            if ($found !== null) {
                $this->request('PATCH', "/crm/v3/objects/{$type}/{$found}", ['properties' => (object) $properties]);

                return $found;
            }

            $properties[$property] ??= $value;
        }

        $response = $this->request('POST', "/crm/v3/objects/{$type}", ['properties' => (object) $properties]);

        return (string) $response['id'];
    }

    public function associate(string $fromObject, string $fromId, string $toObject, string $toId): void
    {
        $this->request('PUT', "/crm/v4/objects/{$this->type($fromObject)}/{$fromId}/associations/default/{$this->type($toObject)}/{$toId}");
    }

    public function find(string $object, string $remoteId, array $properties = []): ?array
    {
        $type = $this->type($object);
        $properties = array_values(array_unique([...$properties, 'hs_lastmodifieddate', 'createdate']));

        return $this->cached($this->recordKey($type, $remoteId).':find:'.md5(implode(',', $properties)), function () use ($type, $remoteId, $properties): ?array {
            try {
                $response = $this->request('GET', "/crm/v3/objects/{$type}/{$remoteId}", query: ['properties' => implode(',', $properties)]);
            } catch (CrmException $e) {
                if ($e->status === 404) {
                    return null;
                }

                throw $e;
            }

            return (array) ($response['properties'] ?? []);
        });
    }

    public function activity(string $object, string $remoteId, int $limit = 10): array
    {
        $type = $this->type($object);

        return $this->cached($this->recordKey($type, $remoteId).":activity:{$limit}", function () use ($type, $remoteId, $limit): array {
            $record = $this->request('GET', "/crm/v3/objects/{$type}/{$remoteId}", query: [
                'associations' => implode(',', array_keys(static::ACTIVITY)),
                'properties' => 'hs_object_id',
            ]);

            $items = [];

            foreach (static::ACTIVITY as $activity => [$titleProperty, $bodyProperty]) {
                $ids = collect($record['associations'][$activity]['results'] ?? [])
                    ->pluck('id')
                    ->map(fn (mixed $id): string => (string) $id)
                    ->unique()
                    ->sortDesc(SORT_NUMERIC)
                    ->take(50)
                    ->values()
                    ->all();

                if ($ids === []) {
                    continue;
                }

                try {
                    $response = $this->request('POST', "/crm/v3/objects/{$activity}/batch/read", [
                        'inputs' => array_map(fn (string $id): array => ['id' => $id], $ids),
                        'properties' => array_values(array_filter(['hs_timestamp', $titleProperty, $bodyProperty])),
                    ]);
                } catch (CrmException $e) {
                    // A private app without this activity's scope still shows the others.
                    if ($e->status === 403) {
                        continue;
                    }

                    throw $e;
                }

                foreach ($response['results'] ?? [] as $row) {
                    $p = (array) ($row['properties'] ?? []);

                    $items[] = [
                        'id' => $activity.':'.$row['id'],
                        'type' => Str::singular($activity),
                        'title' => $titleProperty ? $this->plain($p[$titleProperty] ?? null, 120) : null,
                        'body' => $this->plain($p[$bodyProperty] ?? null, 240),
                        'at' => $p['hs_timestamp'] ?? $row['createdAt'] ?? null,
                    ];
                }
            }

            usort($items, fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));

            return array_slice($items, 0, $limit);
        });
    }

    public function properties(string $object): array
    {
        $type = $this->type($object);

        return $this->cached("properties:{$type}", function () use ($type): array {
            $response = $this->request('GET', "/crm/v3/properties/{$type}");

            return collect($response['results'] ?? [])
                ->mapWithKeys(fn (array $p): array => [(string) $p['name'] => [
                    'label' => (string) ($p['label'] ?? $p['name']),
                    'read_only' => (bool) ($p['modificationMetadata']['readOnlyValue'] ?? false) || (bool) ($p['calculated'] ?? false),
                ]])
                ->sortKeys()
                ->all();
        });
    }

    public function recordUrl(string $object, string $remoteId): ?string
    {
        $account = $this->account();

        if ($account === null || ! isset(static::OBJECTS[$object])) {
            return null;
        }

        return 'https://'.$account['ui_domain'].'/contacts/'.$account['portal_id'].'/record/'.static::OBJECTS[$object][1].'/'.rawurlencode($remoteId);
    }

    public function check(): string
    {
        Cache::forget($this->cacheKey('account'));

        $this->request('GET', '/crm/v3/objects/contacts', query: ['limit' => 1]);

        $account = $this->account();

        return $account !== null
            ? __('filament-crm-sync::crm-sync.connection.portal', ['id' => $account['portal_id']])
            : $this->label();
    }

    /**
     * The portal id and UI domain for record links: from config, else the account-info API (cached for a day).
     *
     * @return array{portal_id: string, ui_domain: string}|null
     */
    protected function account(): ?array
    {
        if (filled($this->config['portal_id'] ?? null)) {
            return ['portal_id' => (string) $this->config['portal_id'], 'ui_domain' => (string) ($this->config['ui_domain'] ?? 'app.hubspot.com')];
        }

        if (! $this->isConfigured()) {
            return null;
        }

        $key = $this->cacheKey('account');
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $details = $this->request('GET', '/account-info/v3/details');
        } catch (CrmException) {
            return null;
        }

        if (blank($details['portalId'] ?? null)) {
            return null;
        }

        $account = ['portal_id' => (string) $details['portalId'], 'ui_domain' => (string) ($details['uiDomain'] ?? 'app.hubspot.com')];
        Cache::put($key, $account, 86400);

        return $account;
    }

    protected function search(string $type, string $property, string $value): ?string
    {
        $response = $this->request('POST', "/crm/v3/objects/{$type}/search", [
            'filterGroups' => [['filters' => [['propertyName' => $property, 'operator' => 'EQ', 'value' => $value]]]],
            'properties' => ['hs_object_id'],
            'sorts' => [['propertyName' => 'createdate', 'direction' => 'ASCENDING']],
            'limit' => 1,
        ]);

        $id = $response['results'][0]['id'] ?? null;

        return filled($id) ? (string) $id : null;
    }

    /**
     * One API call. 429 waits (Retry-After, else 10 s for HubSpot's 10-second window) and retries up to twice, or
     * throws RateLimitedException when waiting is off. Network errors and 5xx retry twice with a short pause.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    protected function request(string $method, string $path, array $body = [], array $query = []): array
    {
        if (! $this->isConfigured()) {
            throw new CrmException(__('filament-crm-sync::crm-sync.errors.not_configured'));
        }

        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                $request = Http::baseUrl(rtrim((string) ($this->config['base_url'] ?? 'https://api.hubapi.com'), '/'))
                    ->withToken((string) $this->config['token'])
                    ->acceptJson()
                    ->timeout((int) ($this->config['timeout'] ?? 15));

                $url = $query === [] ? $path : $path.'?'.http_build_query($query);

                /** @var Response $response */
                $response = match ($method) {
                    'GET' => $request->get($url),
                    'DELETE' => $request->delete($url),
                    default => $request->send($method, $url, $body === [] ? [] : ['json' => $body]),
                };
            } catch (ConnectionException $e) {
                if ($attempt <= 2) {
                    Sleep::for($attempt)->seconds();

                    continue;
                }

                throw new CrmException(__('filament-crm-sync::crm-sync.errors.connection'), null, $e);
            }

            if ($response->successful()) {
                return (array) ($response->json() ?? []);
            }

            if ($response->status() === 429) {
                $wait = $this->retryAfter($response);
                $max = (int) ($this->config['max_wait_seconds'] ?? 10);

                if ($this->waitOnRateLimit && $attempt <= 2 && $wait <= $max) {
                    Sleep::for($wait)->seconds();

                    continue;
                }

                throw new RateLimitedException(__('filament-crm-sync::crm-sync.errors.rate_limited', ['seconds' => $wait]), $wait);
            }

            if ($response->serverError() && $attempt <= 2) {
                Sleep::for($attempt)->seconds();

                continue;
            }

            throw $this->error($response);
        }
    }

    protected function retryAfter(Response $response): int
    {
        $header = $response->header('Retry-After');

        if (is_numeric($header)) {
            return max(1, (int) $header);
        }

        // The daily limit does not reset in seconds: back off for an hour.
        if (str_contains((string) ($response->json('policyName') ?? ''), 'DAILY')) {
            return 3600;
        }

        return 10;
    }

    protected function error(Response $response): CrmException
    {
        $status = $response->status();
        $message = trim((string) ($response->json('message') ?? ''));

        $text = match (true) {
            $status === 401 => __('filament-crm-sync::crm-sync.errors.unauthorized'),
            $status === 403 => __('filament-crm-sync::crm-sync.errors.forbidden', ['message' => $message]),
            $status === 404 => __('filament-crm-sync::crm-sync.errors.not_found'),
            $status === 409 => __('filament-crm-sync::crm-sync.errors.conflict', ['message' => $message]),
            default => __('filament-crm-sync::crm-sync.errors.api', ['message' => $message !== '' ? $message : "HTTP {$status}"]),
        };

        return new CrmException(trim($text), $status);
    }

    protected function type(string $object): string
    {
        if (! isset(static::OBJECTS[$object])) {
            throw new CrmException(__('filament-crm-sync::crm-sync.errors.unknown_object', ['object' => $object]));
        }

        return static::OBJECTS[$object][0];
    }

    protected function plain(mixed $html, int $limit): ?string
    {
        if (blank($html)) {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], ' ', (string) $html)))));

        return $text === '' ? null : Str::limit($text, $limit);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    protected function cached(string $key, Closure $read): mixed
    {
        $seconds = (int) config('crm-sync.cache_seconds', 300);

        return $seconds > 0 ? Cache::remember($this->cacheKey($key), $seconds, $read) : $read();
    }

    /**
     * Per account: a short hash of the token keeps two portals' caches apart without storing the token.
     */
    public function cacheKey(string $key): string
    {
        return 'filament-crm-sync:hubspot:'.substr(hash('sha256', (string) ($this->config['token'] ?? '')), 0, 12).':'.$key;
    }

    /**
     * Drop the cached reads of one record (after a sync), by bumping its cache version.
     */
    public function forget(string $object, string $remoteId): void
    {
        $type = static::OBJECTS[$object][0] ?? $object;
        $key = $this->cacheKey("version:{$type}:{$remoteId}");

        Cache::forever($key, (int) Cache::get($key, 0) + 1);
    }

    protected function recordKey(string $type, string $remoteId): string
    {
        return "record:{$type}:{$remoteId}:v".(int) Cache::get($this->cacheKey("version:{$type}:{$remoteId}"), 0);
    }
}
