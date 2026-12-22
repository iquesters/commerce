# Pricing

Modules that sell something point at a product and ask `Pricing` for the price.

```php
use Iquesters\Commerce\Support\Pricing;

$quote = app(Pricing::class)->quote($product, $user, $request->input('code'));

$quote->finalPrice();          // 800.0
$quote->discount?->name;       // "Alumni"
$quote->codeRefusedReason;     // null, or "This code is not valid for …"
$quote->toArray();             // for JSON / views

// When the purchase is made (e.g. a membership period is created):
app(Pricing::class)->redeem($quote, $product, $user, $period);
```

## Early bird (price phases)

A product's `price_phases` (`Support\PricePhase`: `price`, `until`, `first`, `label`; kept in `product_price_phases`, one row a step, read and written as `$product->price_phases`) make it cheaper for a while: until a time, for the first so many sold at that price, or both. `Product::priceNow()` is today's price, `phaseNow()` the phase in force, `phaseText()` "Early bird until 20 Dec, then ₹600", `priceAfter()` the price after it. `OrderService` prices each line with `Support\PhasePrices` (locking the product while it counts) and keeps the phase in `order_lines.price_phase`, so an order keeps its price and "the first 50" counts only units sold at the early price. `Support\EarlyBird` gives other modules the same form fields, rules and checks (event tickets use it).

## Which discount applies

1. **Candidates:** active discounts in their dates, for this product, every product of its type, or all of its organisation's products.
2. **Automatic** (no code): the one that takes off the most.
3. **Coupon code:** used when valid and it takes off more than the automatic one. An unknown or used-up code is refused with a reason, and the automatic discount still applies.
4. **Limits:** `max_uses` and `max_uses_per_user` count redemptions. `redeem()` checks them again under a row lock, so two buyers can't both take the last use (it throws `DomainException` then).
5. The final price never goes below 0.

Save the quote's numbers with the purchase: later changes to the product or discount don't change what was owed.

## Access

`ProductAccess`: super-admins manage every organisation's products and discounts; organisation admins theirs (`Iquesters\Organisation\Support\OrganisationAccess`). The admin routes use the `ensure.product.manager` middleware; the data endpoints also follow the organisation the user works in (header switcher).
