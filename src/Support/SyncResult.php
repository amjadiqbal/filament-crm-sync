<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Support;

/**
 * What one sync of one record did, per CRM object.
 */
class SyncResult
{
    /**
     * @var array<string, string>
     */
    public array $synced = [];

    /**
     * @var array<int, string>
     */
    public array $unchanged = [];

    /**
     * @var array<int, string>
     */
    public array $skipped = [];

    /**
     * Objects queued for later after a rate limit (in-request syncs only).
     *
     * @var array<int, string>
     */
    public array $deferred = [];

    /**
     * @var array<string, string>
     */
    public array $failed = [];

    /**
     * @var array<int, string>
     */
    public array $warnings = [];

    public function ok(): bool
    {
        return $this->failed === [];
    }

    public function summary(): string
    {
        $parts = [];

        foreach ($this->synced as $object => $id) {
            $parts[] = __('filament-crm-sync::crm-sync.result.synced', ['object' => __("filament-crm-sync::crm-sync.objects.{$object}"), 'id' => $id]);
        }

        foreach ($this->unchanged as $object) {
            $parts[] = __('filament-crm-sync::crm-sync.result.unchanged', ['object' => __("filament-crm-sync::crm-sync.objects.{$object}")]);
        }

        foreach ($this->skipped as $object) {
            $parts[] = __('filament-crm-sync::crm-sync.result.skipped', ['object' => __("filament-crm-sync::crm-sync.objects.{$object}")]);
        }

        foreach ($this->deferred as $object) {
            $parts[] = __('filament-crm-sync::crm-sync.result.queued', ['object' => __("filament-crm-sync::crm-sync.objects.{$object}")]);
        }

        foreach ($this->failed as $object => $message) {
            $parts[] = __("filament-crm-sync::crm-sync.objects.{$object}").': '.$message;
        }

        return implode(' ', [...$parts, ...$this->warnings]);
    }
}
