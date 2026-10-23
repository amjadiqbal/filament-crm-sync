<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Mapping;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Stringable;
use UnitEnum;

/**
 * How one model maps to one CRM object: which CRM property identifies it, which properties get which values, and
 * which records it is associated with.
 *
 *     CrmMapping::contact()
 *         ->identifyBy('email')
 *         ->fields(['firstname' => 'first_name', 'lastname' => 'last_name', 'company' => fn (Lead $lead) => $lead->company?->name])
 *         ->associate('company')
 */
class CrmMapping
{
    /**
     * @var array<string, string|Closure>
     */
    protected array $fields = [];

    protected ?string $identityProperty = null;

    protected string|Closure|null $identityValue = null;

    /**
     * @var array<int, array{object: string, relation: ?string}>
     */
    protected array $associations = [];

    protected ?Closure $condition = null;

    protected bool $syncOnSave = false;

    protected bool $keepNulls = false;

    final public function __construct(protected string $object) {}

    public static function object(string $object): static
    {
        return new static($object);
    }

    public static function contact(): static
    {
        return new static('contact');
    }

    public static function company(): static
    {
        return new static('company');
    }

    public static function deal(): static
    {
        return new static('deal');
    }

    /**
     * The CRM property that finds an existing record (e.g. 'email' for contacts, 'domain' for companies), and the model
     * attribute, dot path or closure that gives its value. Without it, a record is matched only by its stored CRM id.
     */
    public function identifyBy(string $property, string|Closure|null $value = null): static
    {
        $this->identityProperty = $property;
        $this->identityValue = $value ?? $property;

        return $this;
    }

    /**
     * CRM property => model attribute, dot path ('company.name') or closure receiving the model.
     *
     * @param  array<string, string|Closure>  $fields
     */
    public function fields(array $fields): static
    {
        $this->fields = [...$this->fields, ...$fields];

        return $this;
    }

    /**
     * After this record syncs, associate it with a record of $object: the model in $relation (a relation or attribute
     * holding a model or a collection), or, with no relation, this same model's own mapping for $object.
     */
    public function associate(string $object, ?string $relation = null): static
    {
        $this->associations[] = ['object' => $object, 'relation' => $relation];

        return $this;
    }

    /**
     * Only sync records for which the closure returns true (e.g. leads that gave marketing consent).
     */
    public function when(?Closure $condition): static
    {
        $this->condition = $condition;

        return $this;
    }

    /**
     * Queue a sync every time the model is saved. Off by default: syncs start from the panel.
     */
    public function syncOnSave(bool $condition = true): static
    {
        $this->syncOnSave = $condition;

        return $this;
    }

    /**
     * Send empty values (clearing the CRM property) instead of leaving the CRM's value alone.
     */
    public function keepNulls(bool $condition = true): static
    {
        $this->keepNulls = $condition;

        return $this;
    }

    public function getObject(): string
    {
        return $this->object;
    }

    /**
     * @return array<string, string|Closure>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function getIdentityProperty(): ?string
    {
        return $this->identityProperty;
    }

    /**
     * @return array<int, array{object: string, relation: ?string}>
     */
    public function getAssociations(): array
    {
        return $this->associations;
    }

    public function shouldSyncOnSave(): bool
    {
        return $this->syncOnSave;
    }

    /**
     * The CRM properties this mapping writes, the identity property included.
     *
     * @return array<int, string>
     */
    public function propertyNames(): array
    {
        return array_values(array_unique(array_filter([$this->identityProperty, ...array_keys($this->fields)])));
    }

    public function appliesTo(Model $record): bool
    {
        return $this->condition === null || (bool) ($this->condition)($record);
    }

    /**
     * @return array<string, string>
     */
    public function properties(Model $record): array
    {
        $properties = [];

        foreach ($this->fields as $property => $source) {
            $value = static::normalize($this->resolve($record, $source));

            if ($value === null && ! $this->keepNulls) {
                continue;
            }

            $properties[$property] = $value ?? '';
        }

        return $properties;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public function identity(Model $record): ?array
    {
        if ($this->identityProperty === null || $this->identityValue === null) {
            return null;
        }

        $value = static::normalize($this->resolve($record, $this->identityValue));

        return $value === null ? null : [$this->identityProperty, $this->identityProperty === 'email' ? mb_strtolower($value) : $value];
    }

    public function requiresIdentity(): bool
    {
        return $this->identityProperty !== null;
    }

    protected function resolve(Model $record, string|Closure $source): mixed
    {
        return $source instanceof Closure ? $source($record) : data_get($record, $source);
    }

    /**
     * A value as the CRM API takes it: dates as ISO 8601 UTC, booleans as "true"/"false", enums by value, lists as
     * semicolon-separated (HubSpot's multi-select format). Empty strings and null are null.
     */
    public static function normalize(mixed $value): ?string
    {
        $value = match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof DateTimeInterface => Carbon::instance($value)->utc()->format('Y-m-d\TH:i:s.v\Z'),
            is_bool($value) => $value ? 'true' : 'false',
            is_iterable($value) => implode(';', array_map(fn (mixed $v): string => (string) static::normalize($v), is_array($value) ? $value : iterator_to_array($value))),
            $value instanceof Stringable, is_scalar($value) => (string) $value,
            default => null,
        };

        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
