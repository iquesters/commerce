<?php

namespace Iquesters\Commerce\Support;

use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Models\ProductDiscount;

/**
 * A code being used on one order: takes its discount off the lines it fits,
 * one use per item (a bundle the code is for is one), for as many as it has
 * uses left. Made by Services\DiscountCodes.
 */
final class CodeDiscount
{
    /** @var array<int, array{product_id: int, amount: float}> */
    private array $uses = [];

    /** Items it is for that got nothing: no uses were left. */
    private int $missed = 0;

    /** @param ?int $left uses left (null: no limit) */
    public function __construct(public readonly ProductDiscount $discount, private ?int $left = null) {}

    public function code(): string
    {
        return (string) $this->discount->code;
    }

    /** @return array<int, array{product_id: int, amount: float}> */
    public function uses(): array
    {
        return $this->uses;
    }

    public function isUsed(): bool
    {
        return $this->uses !== [];
    }

    /** All it took off. */
    public function amount(): float
    {
        return round(array_sum(array_column($this->uses, 'amount')), 2);
    }

    /**
     * One item's lines with the code taken off. A line is split in two when
     * the uses run out part-way through it.
     *
     * @param  array<int, array{product: Product, quantity: int, unit_price: float, price: float}>  $lines  price: each, before the code
     * @return array<int, array> the same with "code_off" (each)
     */
    public function apply(Product $product, int $quantity, array $lines): array
    {
        if ($product->isBundle() && $this->discount->fits($product)) {
            return $this->applyToBundle($product, $quantity, $lines);
        }

        $out = [];
        foreach ($lines as $line) {
            $off = $this->discount->fits($line['product']) ? $this->discount->amountOff($line['price']) : 0.0;
            $count = $off > 0 ? $this->take($line['product'], $line['quantity'], $off) : 0;
            array_push($out, ...$this->split($line, $count, $off));
        }

        return $out;
    }

    /** For people: what it did, or why it did nothing. */
    public function message(string $currency = 'INR'): string
    {
        $what = $this->discount->isFree() ? 'free' : $this->discount->describe($currency);

        return match (true) {
            ! $this->isUsed() && $this->missed > 0 => 'This code has already been used up.',
            ! $this->isUsed() => "This code isn't for what you chose.",
            $this->missed > 0 => "{$this->code()}: {$what} for ".count($this->uses).' of '.(count($this->uses) + $this->missed).'; the code has no more uses.',
            default => "{$this->code()}: {$what}.",
        };
    }

    /** The whole bundle is one use; what comes off is shared out over its items. */
    private function applyToBundle(Product $bundle, int $quantity, array $lines): array
    {
        $each = array_sum(array_map(fn ($l) => $l['price'] * $l['quantity'], $lines)) / $quantity;
        $left = $this->discount->amountOff(round($each, 2));
        $count = $left > 0 ? $this->take($bundle, $quantity, $left) : 0;

        $out = [];
        foreach ($lines as $line) {
            // How many of this item one bundle has.
            $per = intdiv($line['quantity'], $quantity);
            $off = min($line['price'], floor(round($left / $per * 100, 4)) / 100);
            $left = round($left - $off * $per, 2);
            array_push($out, ...$this->split($line, $count * $per, $off));
        }

        return $out;
    }

    /** Uses for up to $quantity items; how many it has. */
    private function take(Product $product, int $quantity, float $off): int
    {
        $count = $this->left === null ? $quantity : min($quantity, $this->left);
        if ($this->left !== null) {
            $this->left -= $count;
        }
        $this->missed += $quantity - $count;
        for ($i = 0; $i < $count; $i++) {
            $this->uses[] = ['product_id' => (int) $product->id, 'amount' => round($off, 2)];
        }

        return $count;
    }

    private function split(array $line, int $count, float $off): array
    {
        return array_values(array_filter([
            $count > 0 ? ['quantity' => $count, 'code_off' => round($off, 2)] + $line : null,
            $count < $line['quantity'] ? ['quantity' => $line['quantity'] - $count, 'code_off' => 0.0] + $line : null,
        ]));
    }
}
