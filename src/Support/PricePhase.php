<?php

namespace Iquesters\Commerce\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Iquesters\Foundation\Support\LocalTime;

/**
 * A price a product has for a while before its own price, e.g. early bird:
 * until a moment, for the first so many sold, or both (whichever ends first).
 */
final class PricePhase
{
    public const DEFAULT_LABEL = 'Early bird';

    public function __construct(
        public readonly float $price,
        public readonly ?CarbonInterface $until = null,
        /** Only for the first so many sold (null: no limit). */
        public readonly ?int $first = null,
        public readonly string $label = self::DEFAULT_LABEL,
    ) {}

    /** From products.price_phases; null when it isn't a phase that could ever end (it would be the price). */
    public static function fromArray(mixed $row): ?self
    {
        if (! is_array($row) || ! is_numeric($row['price'] ?? null)) {
            return null;
        }
        $until = empty($row['until']) ? null : CarbonImmutable::parse((string) $row['until'], 'UTC')->utc();
        $first = (int) ($row['first'] ?? 0) > 0 ? (int) $row['first'] : null;

        return $until || $first
            ? new self(max(0.0, round((float) $row['price'], 2)), $until, $first, trim((string) ($row['label'] ?? '')) ?: self::DEFAULT_LABEL)
            : null;
    }

    /** @return array{label: string, price: float, until: ?string, first: ?int} as stored */
    public function toArray(): array
    {
        return ['label' => $this->label, 'price' => $this->price, 'until' => $this->until?->copy()->utc()->format('Y-m-d\TH:i:s\Z'), 'first' => $this->first];
    }

    /** How many more can be had at this price (null: no limit); 0 once it is over. */
    public function left(int $sold, ?CarbonInterface $at = null): ?int
    {
        if ($this->until && $this->until->lt($at ?? now())) {
            return 0;
        }

        return $this->first === null ? null : max(0, $this->first - $sold);
    }

    /** When it ends, for people: "until 20 Dec 2026, 11:59 PM", "for the first 50". */
    public function endsText(): string
    {
        return implode(', ', array_filter([
            $this->until ? 'until '.LocalTime::show($this->until, 'datetime') : null,
            $this->first ? 'for the first '.$this->first : null,
        ]));
    }
}
