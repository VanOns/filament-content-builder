<?php

namespace VanOns\FilamentContentBuilder\Blocks\Contracts;

use Filament\Forms\Components\Builder\Block as BuilderBlock;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use ReflectionNamedType;
use ReflectionProperty;
use RuntimeException;
use VanOns\FilamentContentBuilder\Traits\CanBeFixed;
use VanOns\FilamentContentBuilder\Traits\CanBeNested;
use VanOns\FilamentContentBuilder\Traits\HasBlockToolbar;
use VanOns\FilamentContentBuilder\Traits\HasDynamicLabel;
use VanOns\FilamentContentBuilder\Traits\HasPreview;
use VanOns\FilamentContentBuilder\Traits\HasSettings;
use VanOns\FilamentContentBuilder\Traits\HasVisibility;

abstract class Block
{
    use CanBeFixed;
    use HasBlockToolbar;
    use HasDynamicLabel;
    use HasPreview;
    use CanBeNested;
    use HasSettings;
    use HasVisibility;

    public int $blockIndex = 0;
    public static ?string $labelField = null;

    /**
     * When null, the `defer_loading` config value is used.
     */
    public static ?bool $deferLoading = null;

    /**
     * @return array<\Filament\Schemas\Components\Component>
     */
    public static function schema(): array
    {
        throw new RuntimeException('Block schema not implemented');
    }

    /**
     * When null, Filament's default behavior is kept.
     */
    public static function isDeferLoaded(): ?bool
    {
        return static::$deferLoading ?? config('filament-content-builder.defer_loading');
    }

    public static function getSchema(): array|Schema
    {
        $deferLoading = static::isDeferLoaded();

        if ($deferLoading === null) {
            return static::schema();
        }

        $components = static::schema();
        $schema = Schema::make()->components($components);

        if (!method_exists($schema, 'deferLoading')) {
            // Only throw when the block set it explicitly; the config default is skipped silently.
            if (static::$deferLoading === null) {
                return static::schema();
            }

            throw new RuntimeException(sprintf(
                'Unable to set $deferLoading on block [%s]: the installed Filament version does not support Schema::deferLoading().',
                static::class
            ));
        }

        $schema->deferLoading($deferLoading);

        if ($deferLoading) {
            static::addMissingKeys($components);
        }

        return $schema;
    }

    /**
     * Without a key, Filament reuses the centered loading placeholder as the wrapper of the first component.
     * The builder item is part of the full key, so the index is enough to keep it unique.
     *
     * @param array<mixed> $components
     */
    protected static function addMissingKeys(array $components): void
    {
        foreach (array_values($components) as $index => $component) {
            if (!$component instanceof Component || $component->hasStatePath()) {
                continue;
            }

            $key = (new ReflectionProperty($component, 'key'))->getValue($component);

            if (is_string($key)) {
                continue;
            }

            // Tabs and sections have a key closure that returns null when they have no label.
            $component->key(
                fn (Component $component): string => $component->evaluate($key) ?? "deferred-block-component-{$index}",
                isInheritable: $key !== null && $component->isKeyInheritable(),
            );
        }
    }

    public function __construct(public array $data)
    {
        foreach ($this->data as $key => $value) {
            if (property_exists($this, $key) && static::acceptsPropertyValue($key, $value)) {
                $this->{$key} = $value;
            }
        }
    }

    // Stored data can be null or predate the current schema, so keep the default instead.
    protected static function acceptsPropertyValue(string $property, mixed $value): bool
    {
        static $types = [];

        $key = static::class . '::' . $property;

        if (!array_key_exists($key, $types)) {
            $types[$key] = (new ReflectionProperty(static::class, $property))->getType();
        }

        $type = $types[$key];

        if (!$type instanceof ReflectionNamedType) {
            return true;
        }

        if ($value === null) {
            return $type->allowsNull();
        }

        return match ($type->getName()) {
            'string' => is_string($value) || is_numeric($value),
            'int' => is_int($value) || (is_string($value) && ctype_digit($value)),
            'float' => is_float($value) || is_int($value) || is_numeric($value),
            'bool' => is_bool($value) || in_array($value, [0, 1, '0', '1'], true),
            'array' => is_array($value),
            default => true,
        };
    }

    public function render(): string
    {
        return view(static::view(), ['block' => $this])->render();
    }

    public function toArray(): array
    {
        return [
            'type' => static::type(),
            'data' => $this->data,
        ];
    }

    public function parseArray(): array
    {
        return [
            'type' => static::type(),
            'data' => $this->parseData(),
        ];
    }

    public function parseData(): array
    {
        return $this->data;
    }

    public static function make(array $data): static
    {
        return app(static::class, ['data' => $data]);
    }

    public static function type(): string
    {
        return class_basename(static::class);
    }

    public static function title(): string
    {
        return Str::of(static::type())
            ->afterLast('\\')
            ->snake()
            ->replace('_', ' ')
            ->title();
    }

    public static function icon(): ?string
    {
        return null;
    }

    public static function view(): string
    {
        return static::isPackageBlock()
            ? 'filament-content-builder::blocks.' . Str::kebab(static::type())
            : 'blocks.' . Str::kebab(static::type());
    }

    protected static function isPackageBlock(): bool
    {
        return str_contains(static::class, 'VanOns\FilamentContentBuilder\Blocks');
    }

    public static function builderBlock(): BuilderBlock
    {
        return BuilderBlock::make(static::type())
            ->label(function (mixed $state, ?string $key = null) {
                $label = static::getLabel($state) ?? static::title();

                // The block picker is the only place the label is resolved without an item.
                return $state === null && $key === null
                    ? static::pickerLabel($label)
                    : static::itemLabel($label, is_array($state) ? $state : []);
            })
            ->icon(fn () => static::icon())
            ->schema(fn (): array|Schema => static::getSchema())
            ->visible(fn (BuilderBlock $component): bool => static::isVisibleIn($component));
    }

    /**
     * Convert the block to plain text, this can be useful for things like SEO analysis.
     * @return string|null
     */
    public function toText(): ?string
    {
        return null;
    }
}
