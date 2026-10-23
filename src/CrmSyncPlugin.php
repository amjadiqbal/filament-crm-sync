<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync;

use AmjadIqbal\FilamentCrmSync\Pages\CrmSyncLog;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Throwable;

class CrmSyncPlugin implements Plugin
{
    public const ID = 'crm-sync';

    /**
     * Abilities the plugin checks: "view" (sync log page, CRM record and activity widgets) and "sync" (sync actions).
     */
    public const ABILITIES = ['view', 'sync'];

    /**
     * App-wide gates used when defined: GATE_VIEW for "view", GATE_SYNC for "sync".
     */
    public const GATE_VIEW = 'viewCrmSync';

    public const GATE_SYNC = 'syncToCrm';

    protected bool $hasLogPage = true;

    protected ?string $navigationGroup = null;

    protected ?int $navigationSort = null;

    protected ?Closure $authorizeUsing = null;

    protected int $syncsPerMinute = 20;

    /**
     * @var array<string, array<int, string>>
     */
    protected array $recordProperties = [
        'contact' => ['email', 'firstname', 'lastname', 'phone', 'company', 'lifecyclestage', 'hs_lead_status'],
        'company' => ['name', 'domain', 'industry', 'city', 'country'],
        'deal' => ['dealname', 'amount', 'dealstage', 'pipeline', 'closedate'],
    ];

    public static function make(): static
    {
        return app(static::class);
    }

    /**
     * The plugin registered on the current panel, or a default instance outside a panel.
     */
    public static function get(): static
    {
        try {
            $panel = Filament::getCurrentOrDefaultPanel();

            if ($panel?->hasPlugin(static::ID)) {
                /** @var static */
                return $panel->getPlugin(static::ID);
            }
        } catch (Throwable) {
            // No panels registered.
        }

        return app(static::class);
    }

    public function getId(): string
    {
        return static::ID;
    }

    public function register(Panel $panel): void
    {
        if ($this->hasLogPage) {
            $panel->pages([CrmSyncLog::class]);
        }
    }

    public function boot(Panel $panel): void {}

    /**
     * Show the "CRM sync" page (connection test, mapping check, sync log with retry).
     */
    public function logPage(bool $condition = true): static
    {
        $this->hasLogPage = $condition;

        return $this;
    }

    public function hasLogPage(): bool
    {
        return $this->hasLogPage;
    }

    public function navigationGroup(?string $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function getNavigationGroup(): ?string
    {
        return $this->navigationGroup;
    }

    public function navigationSort(?int $sort): static
    {
        $this->navigationSort = $sort;

        return $this;
    }

    public function getNavigationSort(): ?int
    {
        return $this->navigationSort;
    }

    /**
     * Decide who may view or sync. The closure receives `$ability` ("view" or "sync"), `$record` (the model being
     * synced, or null) and `$user`, and returns a bool. It replaces the gate and policy checks.
     */
    public function authorizeUsing(?Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    /**
     * How many manual "Sync" actions one user may run per minute (bulk actions count once).
     */
    public function syncsPerMinute(int $limit): static
    {
        $this->syncsPerMinute = max(1, $limit);

        return $this;
    }

    public function getSyncsPerMinute(): int
    {
        return $this->syncsPerMinute;
    }

    /**
     * CRM properties the record widget shows for an object, besides the mapped ones.
     *
     * @param  array<int, string>  $properties
     */
    public function recordProperties(string $object, array $properties): static
    {
        $this->recordProperties[$object] = $properties;

        return $this;
    }

    /**
     * @return array<int, string>
     */
    public function getRecordProperties(string $object): array
    {
        return $this->recordProperties[$object] ?? [];
    }

    public static function user(): ?Authenticatable
    {
        try {
            return Filament::auth()->user();
        } catch (Throwable) {
            return auth()->user();
        }
    }

    /**
     * authorizeUsing() > the app-wide gate (when defined) > for "sync" on a record, its policy's update ability (when
     * a policy exists) > allowed (panel access is already checked by Filament).
     */
    public function can(string $ability, ?Model $record = null): bool
    {
        $user = static::user();

        if ($this->authorizeUsing !== null) {
            return (bool) ($this->authorizeUsing)($ability, $record, $user);
        }

        if ($user === null) {
            return false;
        }

        $gate = $ability === 'sync' ? static::GATE_SYNC : static::GATE_VIEW;

        if (Gate::has($gate)) {
            return Gate::forUser($user)->allows($gate, $record ? [$record] : []);
        }

        if ($ability === 'sync' && $record !== null && Gate::getPolicyFor($record) !== null) {
            return Gate::forUser($user)->allows('update', $record);
        }

        return true;
    }
}
