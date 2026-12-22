<?php

namespace Iquesters\Commerce\Support;

use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;

/**
 * Today's prices of the things on one order: a product with price phases (e.g.
 * early bird for the first 50) is sold at its phase's price while that lasts:
 * until its time, and while fewer than its "first" were sold at that price
 * (counting what this order takes). The lines keep it (order_lines.price_phase).
 */
final class PhasePrices
{
    /** @var array<int, array<int, int>> product id => phase => sold at its price (with this order's so far) */
    private array $sold = [];

    /**
     * @param  ?Order  $changing  an order being changed: what it has doesn't count
     * @param  bool  $lock  hold the product while the order is made, so two people don't both get the last one
     */
    public function __construct(private ?Order $changing = null, private bool $lock = false) {}

    /**
     * How many of the next units cost how much less than the product's own price.
     *
     * @return array<int, array{quantity: int, off: float, label: ?string}>
     */
    public function take(Product $product, int $quantity): array
    {
        $out = [];
        foreach ($product->pricePhases() as $i => $phase) {
            $left = $phase->left($phase->first === null ? 0 : $this->soldAt($product, $i, $phase));
            $count = $left === null ? $quantity : min($quantity, $left);
            if ($count <= 0) {
                continue;
            }
            $out[] = ['quantity' => $count, 'off' => round((float) $product->price - $phase->price, 2), 'label' => $phase->label];
            if ($phase->first !== null) {
                $this->sold[$product->id][$i] += $count;
            }
            $quantity -= $count;
            if ($quantity === 0) {
                return $out;
            }
        }
        $out[] = ['quantity' => $quantity, 'off' => 0.0, 'label' => null];

        return $out;
    }

    private function soldAt(Product $product, int $index, PricePhase $phase): int
    {
        if (! isset($this->sold[$product->id][$index])) {
            if ($this->lock) {
                Product::query()->whereKey($product->id)->lockForUpdate()->value('id');
            }
            $this->sold[$product->id][$index] = $product->soldAt($phase, $this->changing, $this->lock);
        }

        return $this->sold[$product->id][$index];
    }
}
