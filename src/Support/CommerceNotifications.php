<?php

namespace Iquesters\Commerce\Support;

use Illuminate\Support\Facades\DB;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\Messages;

/**
 * The messages of the commerce module (foundation Support\Messages), sent on their hook by
 * iquesters/notifications; without it nothing is sent. The wording is the notifications
 * module's template (editable per organisation); this is the default.
 */
final class CommerceNotifications
{
    public static function register(): void
    {
        Messages::declare('commerce.order.cancelled', [
            'on' => 'commerce.order.cancelled',
            // An order made for another module's record (ref_type, ref_id), e.g. a registration: that module tells the person.
            'when' => fn (Order $order, array $data) => $data['by'] === 'admin' && ! $order->ref_id,
            'to' => fn (Order $order) => [
                'email' => $order->buyer_email ?: self::account($order)?->email,
                'phone' => $order->buyer_phone,
                'name' => $order->buyer_name ?: self::account($order)?->name,
                'user_id' => $order->user_id,
            ],
            'values' => fn (Order $order, array $data, array $person) => [
                'name' => (string) $person['name'],
                'organisation' => (string) $order->organisation?->name,
                'reference' => $order->reference,
                'amount' => ($order->currency === 'INR' ? '₹' : $order->currency.' ').number_format((float) $order->total, 2),
            ],
            'label' => 'Order cancelled (by an admin)',
            'description' => 'An admin cancelled someone\'s order. For the order of a registration, the registration\'s message is sent instead.',
            'module' => 'commerce',
            'variables' => ['name' => 'Buyer name', 'organisation' => 'Organisation', 'reference' => 'Order number', 'amount' => 'Amount'],
            'sample' => ['name' => 'Rahul Sen', 'organisation' => 'Riverside Alumni Association', 'reference' => 'ORD-0001', 'amount' => '₹1,900.00'],
            'email' => [
                'subject' => 'Order {{reference}} is cancelled',
                'body' => "Dear {{name}},\n\nYour order **{{reference}}** ({{amount}}) is cancelled. If you have a question, please contact {{organisation}}.\n\n{{organisation}}",
            ],
            'short' => ['text' => 'Your order {{reference}} ({{amount}}) is cancelled. If you have a question, please contact {{organisation}}.'],
            'recommended' => ['email'],
        ]);
    }

    private static function account(Order $order): ?object
    {
        return $order->user_id ? DB::table('users')->where('id', $order->user_id)->first(['name', 'email']) : null;
    }
}
