<?php

namespace Iquesters\Commerce\Support;

use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Models\ProductBundleItem;
use Iquesters\Commerce\Models\ProductDiscount;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * What the activity log says about products and discounts (foundation ActivityLog): the old
 * and the new value of a price, its steps, the validity, the stock…
 *
 * Recorded where an admin saves them (ProductAdminController), not by the models: the event
 * module saves every ticket of an event with each save of the event (its title and dates are
 * in them), which would be an entry for each ticket, and it records its codes itself.
 */
final class CommerceActivity
{
    use Loggable;

    private const PRODUCT = [
        'organisation_id', 'name', 'type', 'kind', 'visibility', 'price', 'currency', 'status', 'validity', 'valid_from', 'valid_until', 'valid_for', 'valid_unit',
        'sale_from', 'sale_until', 'track_stock', 'stock_quantity', 'custom_amount', 'min_amount', 'max_amount', 'sku',
    ];

    private const DISCOUNT = ['organisation_id', 'product_id', 'product_type', 'kind', 'value', 'valid_from', 'valid_until', 'max_uses', 'max_uses_per_user', 'status'];

    /** Only that they changed: a code is as good as money, and a free pass is often named after its person. */
    private const DISCOUNT_NAMES_ONLY = ['name', 'code'];

    /** Only that they changed: longer texts. */
    private const PRODUCT_NAMES_ONLY = ['description', 'donation_message'];

    /** @return array<string, mixed> the record as the activity log compares it; take it before a save */
    public static function of(Product|ProductDiscount $record): array
    {
        $values = [];
        foreach ($record instanceof Product ? self::PRODUCT : [...self::DISCOUNT, ...self::DISCOUNT_NAMES_ONLY] as $field) {
            $value = $record->getAttribute($field);
            $values[$field] = $value instanceof \DateTimeInterface ? $value->format($record->hasCast($field, 'date') ? 'Y-m-d' : 'Y-m-d H:i:s') : $value;
        }
        if ($record instanceof ProductDiscount) {
            return $values;
        }
        $metas = $record->metaValues();

        return $values + [
            'price_steps' => implode('; ', array_map(self::step(...), (array) $record->price_phases)) ?: null,
            'bundle_items' => $record->bundleItems()->get()
                ->map(fn (ProductBundleItem $item) => "{$item->quantity} × product {$item->product_id} at {$item->price_in_bundle}")->implode('; ') ?: null,
            'offer_with_every_order' => ($metas[Product::META_OFFER_WITH_EVERY_ORDER] ?? '') === '1',
            'donation_amounts' => ($metas[Product::META_DONATION_AMOUNTS] ?? '') ?: null,
            'donation_highlight' => ($metas[Product::META_DONATION_HIGHLIGHT] ?? '') ?: null,
            'donation_message' => ($metas[Product::META_DONATION_MESSAGE] ?? '') ?: null,
            'description' => $record->description ?: null,
        ];
    }

    /** Made: what it is and costs. */
    public static function created(Product|ProductDiscount $record): void
    {
        $now = self::of($record);
        if ($record instanceof Product) {
            ActivityLog::record('commerce.product_created', $record, array_intersect_key($now, array_flip(['name', 'type', 'price', 'currency', 'price_steps', 'status'])));

            return;
        }
        ActivityLog::record('commerce.discount_created', $record, array_intersect_key($now, array_flip(['kind', 'value', 'product_id', 'product_type', 'status'])) + ['with_a_code' => $record->isCode()]);
    }

    /**
     * Changed: one entry with the old and new values, or none when nothing did.
     *
     * @param  array<string, mixed>  $before  of() before the save
     * @return array<int, string> the names of what changed
     */
    public static function changed(array $before, Product|ProductDiscount $record): array
    {
        $changes = [];
        foreach (self::of($record) as $field => $new) {
            if ($new !== $before[$field]) {
                $changes[$field] = [$before[$field], $new];
            }
        }
        $product = $record instanceof Product;
        $action = $product ? 'commerce.product_changed' : 'commerce.discount_changed';
        $shown = array_diff_key($changes, array_flip($product ? self::PRODUCT_NAMES_ONLY : self::DISCOUNT_NAMES_ONLY));
        $also = array_keys(array_diff_key($changes, $shown));
        $details = $also ? ['also_changed' => $also] : [];
        if ($shown) {
            ActivityLog::recordChange($action, $record, $shown, $details);
        } elseif ($also) {
            ActivityLog::record($action, $record, $details);
        }

        return array_keys($changes);
    }

    /** Deleted, by whatever code (the models tell it): the pages only switch them off. */
    public static function deleted(Product|ProductDiscount $record): void
    {
        $what = $record instanceof Product ? 'product' : 'discount';
        ActivityLog::record("commerce.{$what}_deleted", $record);
        static::logInfo(ucfirst($what).' deleted', [$what => $record->uid, 'organisation_id' => $record->organisation_id, 'by' => auth()->id()]);
    }

    /** "Early bird 800.00 until 2026-12-20T18:29:00Z, first 50" */
    private static function step(array $step): string
    {
        return "{$step['label']} ".number_format((float) $step['price'], 2, '.', '')
            .($step['until'] ? " until {$step['until']}" : '').($step['first'] ? ", first {$step['first']}" : '');
    }
}
