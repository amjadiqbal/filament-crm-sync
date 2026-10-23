<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Contracts;

use AmjadIqbal\FilamentCrmSync\Exceptions\CrmException;

/**
 * One CRM. Objects are named generically ("contact", "company", "deal"); each driver maps them to its own API.
 * Every method throws CrmException (or RateLimitedException) with a message that is safe to show.
 */
interface CrmDriver
{
    public function name(): string;

    public function label(): string;

    public function isConfigured(): bool;

    /**
     * @return array<int, string>
     */
    public function objects(): array;

    /**
     * Create or update one record and return its CRM id. Idempotent: a known $remoteId is updated; otherwise the
     * $identity (CRM property and value, e.g. ['email', 'jane@example.com']) finds an existing record first.
     *
     * @param  array<string, string>  $properties
     * @param  array{0: string, 1: string}|null  $identity
     *
     * @throws CrmException
     */
    public function upsert(string $object, array $properties, ?string $remoteId = null, ?array $identity = null): string;

    /**
     * @throws CrmException
     */
    public function associate(string $fromObject, string $fromId, string $toObject, string $toId): void;

    /**
     * The record's properties, or null when it no longer exists in the CRM.
     *
     * @param  array<int, string>  $properties
     * @return array<string, mixed>|null
     *
     * @throws CrmException
     */
    public function find(string $object, string $remoteId, array $properties = []): ?array;

    /**
     * Latest activity on the record, newest first.
     *
     * @return array<int, array{id: string, type: string, title: ?string, body: ?string, at: ?string}>
     *
     * @throws CrmException
     */
    public function activity(string $object, string $remoteId, int $limit = 10): array;

    /**
     * The object's properties: name => ['label' => string, 'read_only' => bool].
     *
     * @return array<string, array{label: string, read_only: bool}>
     *
     * @throws CrmException
     */
    public function properties(string $object): array;

    public function recordUrl(string $object, string $remoteId): ?string;

    /**
     * Test the connection. Returns the account name or id shown in the panel.
     *
     * @throws CrmException
     */
    public function check(): string;

    /**
     * Drop cached reads of one record, e.g. after a sync.
     */
    public function forget(string $object, string $remoteId): void;

    /**
     * Throw RateLimitedException on 429 instead of waiting (used by queued syncs, which are released instead).
     */
    public function waitOnRateLimit(bool $wait = true): static;
}
