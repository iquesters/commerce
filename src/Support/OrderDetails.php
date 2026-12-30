<?php

namespace Iquesters\Commerce\Support;

use Illuminate\Support\Str;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Models\OrderLine;
use Iquesters\Foundation\Support\LocalTime;

/**
 * What an opened order shows (record component "order.details"): its items, the totals before a
 * discount and its history, ready to read. The list's rows don't load these.
 */
final class OrderDetails
{
    /** Who an item is for, as the module selling it noted it. */
    private const PERSON_NOTES = ['person', 'attendee'];

    /** Each status's icon and colour in the history and the payment. */
    private const STATES = [
        Order::STATUS_AWAITING_PAYMENT => ['hourglass-half', 'warning'],
        Order::STATUS_UNDER_REVIEW => ['clock', 'warning'],
        Order::STATUS_PAID => ['check', 'success'],
        Order::STATUS_REJECTED => ['circle-xmark', 'danger'],
        Order::STATUS_CANCELLED => ['ban', 'danger'],
    ];

    /** Each product type's icon. */
    public static function of(Order $order): array
    {
        $order->loadMissing(['lines.product', 'histories']);
        $money = fn ($value) => $order->currency.' '.number_format((float) $value, 2);
        $discounted = (float) $order->discount_total > 0;

        return [
            'items' => $order->lines->map(fn (OrderLine $line) => self::item($line, $money))->all(),
            'subtotal_label' => $discounted ? $money($order->subtotal) : null,
            'discount_label' => $discounted ? $money($order->discount_total) : null,
            'source_label' => $order->source ? Str::ucfirst(str_replace('_', ' ', $order->source)) : null,
            'code_label' => $order->discount_code,
            'note_label' => $order->notes,
            // Only while it waits: after that, what happened says it.
            'pay_by_label' => $order->status === Order::STATUS_AWAITING_PAYMENT ? (LocalTime::show($order->pay_by, 'datetime') ?: null) : null,
            'payment_started_label' => LocalTime::show($order->payment_started_at, 'datetime') ?: null,
            'payment_colour' => self::STATES[$order->status][1] ?? 'secondary',
            'history' => $order->histories->map(fn ($h) => [
                'when' => LocalTime::show($h->created_at, 'datetime') ?: null,
                'label' => Order::LABELS[$h->to_status] ?? $h->to_status,
                'icon' => self::STATES[$h->to_status][0] ?? 'circle',
                'colour' => self::STATES[$h->to_status][1] ?? 'secondary',
                'note' => $h->note,
            ])->all(),
        ];
    }

    private static function item(OrderLine $line, callable $money): array
    {
        $notes = collect((array) $line->meta)->except(['_reserved', 'bundle', 'member_details']);
        // What a buyer of a membership gave (e.g. the school they completed), in one line.
        $member = ((array) $line->meta)['member_details']['summary'] ?? null;
        if (is_string($member) && $member !== '') {
            $notes['member_details'] = $member;
        }
        $person = collect(self::PERSON_NOTES)->map(fn ($key) => $notes[$key] ?? null)->first(fn ($v) => is_string($v) && $v !== '' && ! is_numeric($v));
        $full = (float) $line->unit_price * (int) $line->quantity;

        return [
            'icon' => Product::ICONS[$line->product?->type] ?? 'box',
            'description' => $line->description,
            'count_label' => $line->quantity.' × '.$money($line->unit_price),
            'total_label' => $money($line->line_total),
            'full_label' => (float) $line->discount > 0 ? $money($full) : null,
            // Kept for one piece; the prices beside it are for all of them.
            'off_label' => (float) $line->discount > 0 ? $money((float) $line->discount * (int) $line->quantity) : null,
            'for' => $person,
            'bundle' => is_string($line->meta['bundle'] ?? null) ? $line->meta['bundle'] : null,
            'valid_label' => $line->valid_until ? trim(LocalTime::date($line->valid_from).' – '.LocalTime::date($line->valid_until), ' –') : null,
            // The selling module's other notes, without what only a program reads (ids, lists).
            'notes' => $notes->except(self::PERSON_NOTES)
                ->filter(fn ($v, $k) => is_scalar($v) && $v !== '' && ! preg_match('/(^|_)u?id$/', (string) $k) && ! self::isUid($v)
                    && $v !== ($line->meta['bundle'] ?? null))
                ->map(fn ($v, $k) => ['label' => Str::headline((string) $k), 'value' => is_bool($v) ? ($v ? 'Yes' : 'No') : (str_contains((string) $v, '@') ? $v : Str::ucfirst((string) $v))])
                ->values()->all(),
        ];
    }

    private static function isUid(mixed $value): bool
    {
        return is_string($value) && (Str::isUuid($value) || Str::isUlid($value));
    }
}
