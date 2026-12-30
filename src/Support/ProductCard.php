<?php

namespace Iquesters\Commerce\Support;

use Illuminate\Support\Str;
use Iquesters\Commerce\Models\Product;
use Iquesters\Foundation\Support\LocalTime;

/**
 * What the Products list shows of a product, ready to read: in its row (record component
 * "product.summary") and opened ("product.details"). The form's own values stay as they are.
 */
final class ProductCard
{
    /** For the row. */
    public static function row(Product $product): array
    {
        return [
            // Its badge: a variant of user-interface's badge component.
            'status_label' => Str::headline((string) $product->status),
            'status_tone' => $product->isActive() ? 'active' : 'inactive',
            'type_label' => Str::headline((string) $product->type),
            // In the list's price: what everyone pays now, without the early bird's words.
            'price_now_label' => $product->custom_amount ? 'Any amount' : self::money($product, $product->priceNow()),
        ];
    }

    /** What only the opened product shows. */
    public static function details(Product $product): array
    {
        $donation = $product->type === 'donation';

        return [
            'sale_colour' => $product->isOnSale() ? 'success' : 'secondary',
            'early_label' => $product->phaseNow() ? $product->phaseText() : null,
            'limits_label' => $product->custom_amount ? $product->amountLimitsText() : null,
            'suggested_label' => $donation ? implode(', ', array_map(fn (float $amount) => $product->formatAmount($amount), Product::parseAmounts($product->getMetaValue(Product::META_DONATION_AMOUNTS)))) : null,
            'highlight_label' => $donation && (float) $product->getMetaValue(Product::META_DONATION_HIGHLIGHT) > 0 ? $product->formatAmount((float) $product->getMetaValue(Product::META_DONATION_HIGHLIGHT)) : null,
            'offered_label' => $donation && $product->offeredWithEveryOrder() ? 'With every paid order' : null,
            'kind_label' => $product->kind === Product::KIND_PHYSICAL ? 'A physical item' : 'Access or a service',
            'visibility_label' => $product->isPrivate() ? 'Only admins can give it' : 'Anyone, where it is offered',
            'valid_label' => self::validity($product),
            // The clock the form shows (it saves these two as typed).
            'sale_from_label' => $product->sale_from?->format(LocalTime::style('datetime')),
            'sale_until_label' => $product->sale_until?->format(LocalTime::style('datetime')),
            'items_list' => $product->isBundle() ? $product->bundleItems()->with('product:id,name,price,type')->get()->map(fn ($item) => [
                'icon' => Product::ICONS[$item->product?->type] ?? 'box',
                'name' => ($item->quantity > 1 ? $item->quantity.' × ' : '').($item->product?->name ?? '—'),
                // For all pieces of it, as its name says.
                'price_label' => self::money($product, (float) $item->price_in_bundle * (int) $item->quantity),
                // Its own price, when the bundle gives it for less.
                'full_label' => $item->product && (float) $item->product->price > (float) $item->price_in_bundle ? self::money($product, (float) $item->product->price * (int) $item->quantity) : null,
            ])->all() : [],
        ];
    }

    private static function validity(Product $product): ?string
    {
        // A bundle is sold as its products, each valid as long as it says itself.
        if ($product->kind === Product::KIND_PHYSICAL || $product->isBundle()) {
            return null;
        }
        $text = $product->validityText();

        return $text ? Str::ucfirst(Str::after($text, 'valid ')) : 'Always (no end)';
    }

    private static function money(Product $product, float|string|null $amount): string
    {
        return $product->currency.' '.number_format((float) $amount, 2);
    }
}
