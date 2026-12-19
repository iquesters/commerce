<?php

namespace Iquesters\Commerce\Support;

use Carbon\CarbonImmutable;
use Iquesters\Foundation\Support\LocalTime;

/**
 * The early-bird fields of a form that prices something (a product, an event's
 * ticket): a cheaper price until a time, for the first so many sold, or both;
 * then the price goes back by itself. Becomes a PricePhase.
 */
final class EarlyBird
{
    /** @return array<int, array> form schema fields */
    public static function fields(): array
    {
        $on = ['field' => 'early_bird', 'equals' => true];

        return [
            ['id' => 'early_bird', 'label' => 'Early-bird price (cheaper for a while)', 'type' => 'checkbox'],
            ['id' => 'early_price', 'showWhen' => $on, 'label' => 'Early-bird price', 'type' => 'number', 'required' => true, 'min' => 0, 'step' => '0.01'],
            ['id' => 'early_until', 'showWhen' => $on, 'label' => 'Early bird ends', 'type' => 'datetime-local'],
            ['id' => 'early_first', 'showWhen' => $on, 'label' => 'Only for the first', 'type' => 'number', 'min' => 1, 'placeholder' => 'No limit'],
        ];
    }

    /** @return array<string, array> validation rules; $prefix e.g. "tickets.*." */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'early_bird' => ['nullable', 'boolean'],
            $prefix.'early_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            $prefix.'early_until' => ['nullable', 'date'],
            $prefix.'early_first' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ];
    }

    /** What is wrong with the fields filled in, by field; [] when nothing is. */
    public static function problems(array $input, float $price): array
    {
        if (! self::isOn($input)) {
            return [];
        }

        return array_filter([
            'early_price' => match (true) {
                ! is_numeric($input['early_price'] ?? null) => 'Enter the early-bird price.',
                (float) $input['early_price'] >= $price => 'The early-bird price must be less than the price.',
                default => null,
            },
            'early_until' => empty($input['early_until']) && empty($input['early_first'])
                ? 'Say when the early bird ends, or for how many it is.'
                : null,
        ]);
    }

    /** From the fields (times typed in the viewer's own zone); null when not ticked. */
    public static function fromInput(array $input): ?PricePhase
    {
        if (! self::isOn($input)) {
            return null;
        }
        $until = LocalTime::fromInput($input['early_until'] ?? null);

        return PricePhase::fromArray([
            'price' => $input['early_price'] ?? null,
            'until' => $until?->format('Y-m-d\TH:i:s\Z'),
            'first' => $input['early_first'] ?? null,
        ]);
    }

    /** The fields' values. */
    public static function toInput(?PricePhase $phase): array
    {
        return [
            'early_bird' => $phase !== null,
            'early_price' => $phase?->price,
            'early_until' => LocalTime::toInput($phase?->until ? CarbonImmutable::instance($phase->until) : null),
            'early_first' => $phase?->first,
        ];
    }

    private static function isOn(array $input): bool
    {
        return filter_var($input['early_bird'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
