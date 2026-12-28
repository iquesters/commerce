# Orders

Commerce sells; the **payment** module takes the money; other modules react when an order is paid.

## Making an order

```php
$order = app(\Iquesters\Commerce\Services\OrderService::class)->create(
    $organisation,
    ['name' => 'Rahul Sen', 'email' => 'rahul@ttv.test', 'phone' => '9800000001', 'user_id' => $user->id],
    [
        ['product' => $bundle, 'meta' => ['attendee' => 'Rahul Sen', 'meal' => 'veg']],   // Product, uid or id
        ['product' => $pass->uid, 'quantity' => 1, 'meta' => ['attendee' => 'Guest']],
        ['product' => $donation, 'amount' => 500],                                       // buyer-chosen amount
    ],
    ['prefix' => 'TTV-MEET', 'source' => 'event_registration', 'ref_type' => 'event_registration', 'ref_id' => 42, 'admin' => false, 'by' => $user->id],
);
// $order->reference: TTV-MEET-0001
```

`OrderException` (with `$errors` keyed `items.{i}`) when an item isn't sold here, isn't on sale, is private (only `admin => true` may add it), is sold out, or its amount is outside the limits.

- A **bundle** becomes one line per item: `unit_price` (the item's own price), `discount` (own price − price in the bundle), `price` (paid), with `meta.bundle` = the bundle's name.
- A total of 0 is **paid at once**.
- A line's `meta` (what the selling module notes) is read and written as an array, but kept without JSON (team rule): `price_phase` and the code (`discount_code`) are columns of `order_lines`, the stock the order holds is `order_reservations` (`$order->reserved()`), the rest is `order_line_metas` (keys with dots for nested values). Values come back as text. To find lines by a note, query the metas: `whereHas('metas', fn ($m) => $m->where('meta_key', 'user_id')->where('meta_value', (string) $id))`.

## Discount codes

Pass the code the buyer typed as the option `code`, to `create()` and `change()`:

```php
$order = $orders->create($organisation, $buyer, $items, ['code' => 'SPEAKER2027']);
$order->discount_code;     // "SPEAKER2027"
$order->discount_total;    // what came off
$order->isComplimentary(); // a code made it free
```

- The code is a discount with a code (Products → Discounts & coupons). Automatic discounts don't come off orders.
- Each unit the code comes off is one use. With fewer uses left than units, only the first ones get it.
- A code that can't be used, or comes off nothing, refuses the order: `OrderException` with `errors.code`.
- `change()` without `code` keeps the order's own code (dropped when it doesn't work any more); with `code` set, that one is used; an empty one takes it off.
- Cancelling an order gives its uses back.

`quote($organisation, $items, ['code' => …, 'user_id' => …, 'order' => $order])` prices items without making an order: `lines` (with `code_off`), totals, and `code` (`code`, `ok`, `message`). `Services\DiscountCodes::existFor($products)` says whether a form should ask for a code.

A discount for one thing of your module (one event's tickets) has `ref_type` / `ref_id`, matched with the product's own.

## Moving it

| Call | From → to |
|---|---|
| `markUnderReview($order, $note, $by)` | awaiting payment / rejected → under review (proof sent) |
| `markPaid($order, $note, $by)` | awaiting / under review / rejected → **paid**: lines get `valid_from` / `valid_until` from their product; fires `OrderPaid` |
| `reject($order, $reason, $by)` | under review → rejected (proof can be sent again) |
| `cancel($order, $reason, $by)` | any open status → cancelled; the stock it held is given back |

Every move is in `order_status_histories` and fires `OrderStatusChanged($order, $from, $to, $note)`.

An admin who cancels an order on the Orders page also fires the hook `commerce.order.cancelled` (foundation `Support\Hook`), with the order and `by` (`admin`). Its message to the buyer is in `Support\CommerceNotifications`. An order with a `ref_id` belongs to your module's record: it gets no message from commerce, so tell the person yourself.

## Reacting to a paid order

```php
Event::listen(\Iquesters\Commerce\Events\OrderPaid::class, function ($event) {
    foreach ($event->order->lines as $line) {
        if ($line->product_type === 'membership') { /* activate until $line->valid_until */ }
    }
});
```
