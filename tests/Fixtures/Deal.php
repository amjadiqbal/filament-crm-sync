<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mapped with CrmSync::map() in the panel fixture (a model that does not implement SyncsToCrm).
 *
 * @property int $id
 * @property ?int $lead_id
 * @property string $title
 * @property ?string $amount
 * @property string $stage
 */
class Deal extends Model
{
    protected $guarded = [];

    protected $attributes = ['stage' => 'appointmentscheduled'];

    protected $casts = ['closes_at' => 'datetime', 'amount' => 'decimal:2'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
