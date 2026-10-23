<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Concerns;

use AmjadIqbal\FilamentCrmSync\CrmSync;
use AmjadIqbal\FilamentCrmSync\Models\CrmSyncLink;
use Illuminate\Database\Eloquent\Builder;

/**
 * For models that implement SyncsToCrm: the sync-on-save hook for mappings that ask for it, and the record's links.
 */
trait InteractsWithCrm
{
    public static function bootInteractsWithCrm(): void
    {
        app(CrmSync::class)->listenForSaves(static::class);
    }

    /**
     * This record's sync links. A query, not a relation: the link table stores keys as strings (so UUID and ULID keys
     * work), and comparing them through a relation fails on PostgreSQL for integer keys.
     *
     * @return Builder<CrmSyncLink>
     */
    public function crmSyncLinks(): Builder
    {
        return CrmSyncLink::query()
            ->where('syncable_type', $this->getMorphClass())
            ->where('syncable_id', (string) $this->getKey());
    }
}
