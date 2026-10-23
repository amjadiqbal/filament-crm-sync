<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Contracts;

use AmjadIqbal\FilamentCrmSync\Mapping\CrmMapping;

/**
 * A model that knows how it maps to CRM objects. Alternatively register mappings with CrmSync::map().
 */
interface SyncsToCrm
{
    /**
     * @return array<int, CrmMapping>
     */
    public function crmMappings(): array;
}
