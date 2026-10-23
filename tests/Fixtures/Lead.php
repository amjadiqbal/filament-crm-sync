<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Tests\Fixtures;

use AmjadIqbal\FilamentCrmSync\Concerns\InteractsWithCrm;
use AmjadIqbal\FilamentCrmSync\Contracts\SyncsToCrm;
use AmjadIqbal\FilamentCrmSync\Mapping\CrmMapping;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $first_name
 * @property ?string $last_name
 * @property ?string $email
 * @property ?string $company_name
 * @property ?string $website
 * @property bool $consent
 */
class Lead extends Model implements SyncsToCrm
{
    use InteractsWithCrm;

    public static bool $syncOnSave = false;

    protected $guarded = [];

    protected $attributes = ['consent' => true];

    protected $casts = ['consent' => 'boolean'];

    public function crmMappings(): array
    {
        return [
            CrmMapping::contact()
                ->identifyBy('email')
                ->fields([
                    'firstname' => 'first_name',
                    'lastname' => 'last_name',
                    'phone' => 'phone',
                    'company' => 'company_name',
                ])
                ->associate('company')
                ->when(fn (Lead $lead): bool => $lead->consent)
                ->syncOnSave(static::$syncOnSave),
            CrmMapping::company()
                ->identifyBy('domain', fn (Lead $lead): ?string => $lead->website ? preg_replace('/^www\./', '', (string) parse_url($lead->website, PHP_URL_HOST)) : null)
                ->fields(['name' => 'company_name'])
                ->when(fn (Lead $lead): bool => filled($lead->company_name)),
        ];
    }
}
