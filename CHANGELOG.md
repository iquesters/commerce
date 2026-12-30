# Changelog

All notable changes to `iquesters/commerce` are documented here.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Fixed (30 Dec): after the review
- **An opened order's item with more than one piece** shows its discount for all of them, like the prices beside it; it showed one piece's. The same in an opened bundle: the prices of "2 × Pass" are for two.
- **What a buyer of a membership gave** (`member_details.summary`, e.g. the school they completed) shows on the item again.
- An opened bundle no longer says how long it is valid: each product in it has its own time.

### Changed (30 Dec): products are easier to read
- **The Products list** shows each product with a coloured status badge, its type, its price now, whether it is on sale and what is left (record component `product.summary`).
- **An opened product** (`product.details`, the view mode of the form `product-details`) shows every detail: price, stock and sale as coloured tiles, the price for now, what is in a bundle with each price, about, a donation's amounts and why to give, who can buy it, how long it is valid, the sale dates and the SKU. *Edit* opens the form as before.
- `/products/data` has `status_label`, `status_tone`, `type_label` and `price_now_label`; one product also what `Support\ProductCard::details()` gives. The form has a `dataEndpoint`. The list reads its products' metas and prices in one query each.

### Changed (30 Dec): orders are easier to read
- **The Orders list** shows each order as a card: the reference with a coloured status badge, the buyer, the total, how many items and when (record component `order.summary`).
- **An opened order** (`order.details`) shows in sections, each with its icon: the buyer with phone and email to tap, each item with its price, who it is for and its discount, the payment in its status' colour, where it came from, its discount code, note and dates, and what happened when. What the selling module noted on an item is under *More about this item*, without ids.
- `/orders/data/{uid}` has `items`, `history`, `subtotal_label` and `discount_label`; rows have `status_tone` and `lines_label`.
- Needs user-interface 2.16. The seeder gives them to a list made earlier; what an admin set stays.

### Added (28 Dec): the buyer hears that an order is cancelled
- **An admin cancels an order: its buyer gets a message** (`commerce.order.cancelled`), by email until the organisation changes it in *Notification settings*. Not for an order of another module's record, such as a registration (`ref_id`): that module tells the person.
- It fires foundation's hook `commerce.order.cancelled`. Needs foundation 2.9; with `iquesters/notifications`, 1.5.

### Changed (24 Dec): the organisation is chosen only at the top
- **The Sales report has no Organisation filter any more**: with one organisation chosen at the top it shows that one, with *All organisations* every one, and the Organisation column says which.

### Fixed (22 Dec): after the review
- **An order changed or unlocked without `by`** names the person signed in, or the system (0), as who changed it.
- Notes on a line are read back as text (`true` is `"1"`).

### Fixed (22 Dec): updating the database
- **The conversion of early bird prices and order lines can run again after it stopped halfway** (`php artisan migrate`): nothing is lost and nothing is there twice.

### Added (22 Dec): a new version doesn't break a payment
- **The time to pay an order stands still** while a new version goes live, and goes on afterwards.

### Added (22 Dec): History tab
- **Records open with a History tab** for super-admins and the organisation's admins. After the update, run the module's seeder once: it adds the tab to the tables.

### Changed (22 Dec): 0 = the system (team rule)
- **`created_by` / `updated_by` are a user's id, `0` for the system (a seeder, a job, a visitor not signed in), and empty only when our code forgot to say who**, so a mistake can be found (foundation `Support\Author`). Migration `2026_12_22_000009_commerce_authors_zero_is_system`: the columns are nullable with no default and no foreign key to users, and the rows that were empty, which meant the system, become 0. An order cancelled because its time ran out is the system's change.

### Added (22 Dec): who changed a price (activity log)
- **Products, discounts and cancelled orders are in the activity log** (foundation `ActivityLog`, `Support\CommerceActivity`), with the organisation, and one info line in the log: a product added or changed (old and new price, price steps, status, name, validity, stock, bundle items…), a discount added or changed (its name and code only as *changed*: a code is as good as money), an order cancelled by an admin. A save is one entry; one that changes nothing makes none.
- Recorded where an admin saves them, not by the models: saving an event saves all its tickets, and the event module records its own ticket prices and codes.
- **Every cancelled order has a line in the log** (`OrderService`), also one whose time to pay ran out.

### Added (22 Dec)
- **Its tables are registered as entities** (CommerceSeeder): whose record it is, which fields are personal (masked in the activity log, in a person's export), what each belongs to. The generic entity API may only read them, and only platform admins; nothing changes for the module's own pages. Run `commerce:seed`.

### Changed (22 Dec): no JSON in products and order lines (team rule)
- **A product's price steps are a table** (migration `2026_12_22_000001_product_price_phases_table`): `products.price_phases` → `product_price_phases` (label, price, until in UTC, first). `$product->price_phases` reads and writes them as before; they come with the product (one query for a list).
- **An order line's notes are columns, a table and metas** (migration `…000002_order_line_meta_to_tables`): `order_lines.meta` → `price_phase` and `discount_code` (columns), the stock an order holds → `order_reservations` (was `_reserved` on its first line; `Order::reserved()` reads it), and what the selling module notes (the person, meal, ticket, donor…) → `order_line_metas`. `$line->meta` reads and writes them as before (values come back as text). Code that searched `meta->…` in SQL now searches the metas (community's membership lines, the early-bird count).
- Every row is converted; `down()` puts the JSON back. Checked on a copy of a database: forward and back gives the same values.
- **One value per product and key in `product_metas`** (migration `…000003_product_metas_unique_key`): the unique index the other meta tables have (a key saved twice would keep its newest row; none were found).

### Fixed (review, 21 Dec)
- **`OrderService::expire()`: cancel an order whose time to pay ran out, only if it still did.** It is looked at again once it is locked; when payment details came in the meantime, or it was paid, got a new time or has no limit any more, it stays (`false`). For modules that sell with a time to pay (`pay_by`).
- **Buying at an early-bird price while such an order is cancelled can't deadlock** (`OrderService`): making an order locked the product and then the other orders at that price, cancelling or changing one did it the other way round, and MySQL stopped one of them. All three lock the products first (by id), then the order, and try again up to 3 times if the database still stops them (inside a caller's own transaction, that one has to).
- **Confirming a payment can't deadlock with someone ordering at an early-bird price** (`OrderService::markPaid()`, `lockToPay()`): for products valid for a time (e.g. a membership) one locked the order and then its lines, the other the lines and then the order, and MySQL stopped the confirmation. Both take the product first now. A module that locks the order itself before `markPaid()` uses `lockToPay()`.
- **Needs foundation 2.6** (`composer.json`): `Support\Uid` (with `acceptLegacyFor()`), `Support\AccountLifecycle` and `Reporting\` (`Report`, `ReportScope`, `DashboardNumbers`) all come with 2.6.0 (iquesters/foundation#48); 2.5.0 has none of them, and `^2.6` doesn't accept it. Release foundation 2.6.0 before this module.
- **Needs user-interface 2.11** (`composer.json`): this module writes the new 36-character uids into its form schemas, and an older one's columns hold 26.

### Fixed (review of #10, 19 Dec)
- **Early-bird places and a code's uses are counted on the latest orders**: two people ordering the last one at the same moment could both get it.
- **A code with a limit per person asks to sign in**: a guest's uses can't be counted, so the limit didn't apply to them.

### Fixed (19 Dec)
- **Old links (ULIDs) are converted only while this module's uid migration has run**: not before `migrate`, and not after a rollback, when a redirect to the new uid found nothing (foundation `Uid::acceptLegacyFor()` with the migration's name).

### Added (19 Dec): reports
- **Numbers on the Commerce dashboard** (`Reports\CommerceNumbers`): *Sales* (paid this month, in the viewer's time zone), *Sales so far*, *To be checked* and *Waiting to be paid*, for the organisations the person administers.
- **The Sales report** (`Reports\SalesReport`, shown by `iquesters/report`): one row per thing ordered (tickets, memberships, donations…) with the order, buyer, status and amount; filters Type, Status and Item; quick filters Paid and Waiting to be paid; totals Paid, All orders, Items and Orders; charts Orders over time, By type and Best sellers; a row opens the order.

### Fixed (18 Dec)
- **Friendlier reason when the time to pay ran out:** *Time's up! This was held for you, but the payment didn't come through in time, so it's been released. Try again while there's room, or if you already paid, send the organisers your reference ORD-0001.*
- **`Order::ranOutOfTime()`** (18 Dec, UI test): an order cancelled at or after its `pay_by`; `notPayableReason()` then says *The time to pay ran out, so this order is cancelled. Please contact the organisers.* (before, only *This order is cancelled.*).

### Added
- **An order's time to pay** (`orders.pay_by`, `OrderService::payBy()`), set by the module that sells (e.g. the event's time to book): after it the order isn't payable (`isPayable()` false, `timeUp()`), and `notPayableReason()` says why, for the payer. Null: no time limit, as before. Run `php artisan migrate`.
- **Price phases (early bird)**: a product can be cheaper for a while: until a date and time, for the first so many sold at that price, or both, whichever ends first; then its regular price comes back by itself. `products.price_phases` (migration `2026_12_11_000002`, adds only), `Support\PricePhase`, `Support\PhasePrices`, `Support\EarlyBird` (the form fields, rules and checks other modules reuse, e.g. event tickets). `Product::priceNow()`, `phaseNow()`, `phaseText()` ("Early bird until 20 Dec, then ₹600"), `soldAt()`. Orders price each line at today's price and keep it (`order_lines.meta.price_phase`); "the first 50" counts only units sold at the early price, and an order being changed keeps its own. The product form has the early-bird fields.
- **Discount codes on orders** (a free pass is a code for 100% off): `OrderService::create()` and `change()` take a `code`; `OrderService::quote()` prices items with a code without making an order. Each ticket or item the code comes off is one use, so a code with three uses left covers three of a family's four tickets. A code that doesn't work refuses the order, with the reason under `errors.code`. Cancelling or changing an order gives its uses back. New `Services\DiscountCodes`, `Support\CodeDiscount`; new column `orders.discount_code`; `Order::isComplimentary()`.
- **A discount can be for one thing** of another module (`product_discounts.ref_type` / `ref_id`, as products already had), e.g. one event's tickets. Run `php artisan migrate`.
- Deleting or merging accounts (foundation `AccountLifecycle`, `Support\AccountData`): an order whose payment is being checked holds the deletion up; a deleted account's orders stay with the buyer as "Deleted user" (no email, mobile or notes), one still waiting for payment is cancelled (its stock comes back); merging moves orders and discount uses.

### Changed
- **Product, discount, order and order line uids are UUIDv7.** New rows get a UUIDv7 (`Uid::make()`, needs foundation with `Support\Uid`). The migration `2026_12_09_000002_…_uids_to_uuid7` converts the rows there are: each old ULID becomes its UUIDv7 by a fixed rule (the same 128 bits with the version and variant set, so the time order is kept) and is kept in a new `legacy_uid` column; `uid` becomes 36 characters wide. Nothing is deleted and it can run again. Old links and API calls with ULIDs keep working: the routes take both (`Uid::PATTERN`) and foundation's `ConvertLegacyUids` sends a page to its new address (301) or converts the call in place.
- **A donation always has a suggested amount**: when its organiser hasn't picked one of its suggested amounts to highlight (or the one picked is no longer offered), the middle one is suggested (₹500 · ₹1,000 · ₹2,000 → ₹1,000; of two, the lower). `Product::highlightedAmount()`. The donation's settings page still shows only what the organiser chose.

### Fixed
- **Every column header sorts**, by what the column shows (a status by its status, an amount by the amount, a date by the date), not only a few; **Shift-click sorts by several columns** (`?sort=status_label,-created_at`). Columns worked out per row (Products: On sale, Stock) no longer show a sort arrow that did nothing. Orders: Buyer and Organisation; Discounts: How, Discount, Applies to, Used.

## [2.2.0] – 2026-12-01

### Changed
- **Dates and times shown the way each viewer wants** (their time zone, date format and clock; foundation `LocalTime`): Orders' created and paid times, products' and discounts' created times, an order's history. Needs foundation 2.3. Stored times stay UTC; dates on their own (no time of day) are shown in the person's date format.

## [2.1.0] – 2026-11-30

## [2.1.0] – 2026-11-30

### Added (asking for a donation)
- **Suggested amounts on a donation product** (product form, type Donation): *Suggested amounts* (e.g. *500, 1000, 2000*, up to 6), *Highlight this amount* (one of them, marked *Suggested*) and *Why give* (a line shown with them). Kept as product metas `donation_amounts`, `donation_highlight`, `donation_message`. Each amount must be within the product's minimum and maximum (with a ₹1,000 minimum, ₹100 is refused); if the limits change later, amounts outside them are no longer offered. `Product::suggestedAmounts()`, `highlightedAmount()`, `donationMessage()`, `formatAmount()`, `parseAmounts()` (reads *1,000* and *1,00,000* as one amount).

### Added (change before paying, then fixed)
- **`OrderService::change($order, $items)`**: an order waiting for payment gets new lines at today's prices — the stock it held is given back and the new lines' taken in one step (sold out: nothing changes); same order, number and pay link; history *Changed: 1,200.00 → 1,800.00*. Line building is shared with `create()`.
- **`startPayment()`** ("Continue to payment") and **`unlockPayment()`** (admins; only while waiting for payment, i.e. no payment details sent). New column `orders.payment_started_at` (migration `2026_11_30_000002_add_payment_started_at_to_orders`); orders already waiting for payment count as started (some may have been paid by UPI already). `Order::isChangeable()`, `paymentStarted()`.

## [2.0.0] – 2026-11-27

### Added (showing an order)
- **`Order::groupedLines()`**: the lines for people to read, the same item at the same price once with its count (*2 × Membership 2027*), its total and its price before discount. The order record still lists a line per person.

### Added (amounts the buyer chooses)
- **`Product::amountLimits()` / `amountLimitsText()`**: what a buyer may pay for a choose-the-amount product (e.g. a donation): its minimum (₹1 when none is set) and its maximum, and the same in words (*₹100 to ₹5,000*, *₹1 or more*), for other modules' forms.

### Added (donations everywhere)
- **"Offer with every paid order"** on a donation product (product meta `offer_with_every_order`): modules offer an optional donation at every paid checkout of the organisation (event registrations, paying a membership). `Product::donationForEveryOrder($organisationId)`.

### Changed (the product form)
- **Fields show only when they apply**: *Minimum / Maximum amount* only when *the buyer chooses the amount* (then no *Price* is asked; the price is the minimum); *Products in the bundle* only for type Bundle; *Validity* only for things that aren't physical (a saree has none; the server also clears it), with *Valid from / until* or *Valid for / unit* by the choice; *On sale from / until* only after *Sell only between dates* (unticked clears them); *How many can be sold* only after *Limit the number sold*.
- **"Is it a physical item?"** (the kind) is required, with plain choices; *Who can buy it* and *Status* say what they mean. Sections: Product, Price, Products in the bundle, Validity, When it is sold, Inventory (SKU and stock). No more "Empty: no minimum" hints: the boxes say *No minimum* / *No maximum*.

### Added (order numbers)
- **Setting `order_reference_prefix`** (default `ORD`): orders are numbered `{prefix}-0001`, `-0002`… per organisation. A caller may still pass its own prefix.

### Added (orders)
- **Product options:** kind (virtual / physical), visibility (public / **private**: only admins add it, e.g. crew), **validity** (none, between dates, or a time from the purchase), an **on-sale window**, **stock** (optional on any product: how many can be sold, held by orders, given back on cancel), a **buyer-chosen amount** with minimum / maximum (donations), and the record that made it (`ref_type` / `ref_id`, e.g. an event).
- **Bundles** (type `bundle`): products sold together at a combined price; each item keeps its own price and has a **price in the bundle** (the difference is the bundle's discount); the prices in the bundle must add up to the bundle's price. Edited in the product form (repeater, options from `/products/options/items`).
- **Orders** (`orders`, `order_lines`, `order_status_histories`, `order_sequences`): `OrderService::create()` checks what can be bought (active, on sale, public unless an admin adds it, stock, amount limits), turns a bundle into one line per item (own price, discount, price paid), copies the prices onto the lines and gives the order a **reference** per organisation and prefix (`TTV-MEET-0001`). Statuses awaiting payment → under review → paid / rejected (proof can be sent again) / cancelled, with a history; a free order is paid at once. **Paid** fills each line's validity and fires **`OrderPaid`** (and `OrderStatusChanged` on every move) so other modules react without commerce knowing them.
- **Orders** screen (generic table `order-table`, `/orders/data`): reference, buyer, total, status; the record shows the lines (price, discount, total, validity) and the history; **Cancel the order** (form `order-cancel`).

### Changed (renamed to commerce)
- **`iquesters/product` is now `iquesters/commerce`** (repo `iquesters/commerce`), because it will also hold sales orders and receipts. Namespace `Iquesters\Commerce`, provider `CommerceServiceProvider`, conf `CommerceConf` (`Iquesters\Commerce\Enums\Module::COMMERCE`), seeder `CommerceSeeder`, command **`commerce:seed`**. Tables, models (`Product`, `ProductDiscount`...), routes (`/products`), permissions (`manage-products`) and table/form schema slugs keep their names.
- **Existing installs carry over:** migration `rename_product_module_to_commerce` renames the `product` module row (keeping its roles and metas), its settings (`module_settings`) and its navigation keys. Switch with `composer remove iquesters/product`, `composer require iquesters/commerce`, `php artisan migrate`, `php artisan commerce:seed`.

### Added
- **Products with a price:** `name`, `type` (membership, ticket, merchandise, donation, other), `description`, `price`, `currency`; the SKU is optional.
- **Discounts** (`product_discounts`, model `ProductDiscount`): percent or fixed; on one product, every product of a type, or all of an organisation's products; valid from / until; uses in total and per person; **automatic** or with a **coupon code** (stored upper case, unique per organisation).
- **Redemptions** (`product_discount_redemptions`): who used a discount, for what (e.g. a membership period), how much.
- **`Pricing`:** `quote($product, $buyer, $code)` returns the list price, the best valid discount (a code applies when it gives more than the automatic one), the final price (never below 0), or why the code was refused; `redeem(...)` records a use, checking the limits again under a lock.
- **Admin screens** (`manage-products`): **Products** and **Discounts & coupons** on user-interface's generic table (rows from `/products/data` and `/products/discounts/data`, the table's `data_url`) with form schemas `product-details` and `product-discount-details`. Super-admins and organisation admins (organisation module's `OrganisationAccess`), each limited to their organisations and to the one they work in.
- **Quote endpoint** for signed-in users: `GET /products/{uid}/quote?code=`.
- Settings in the DB conf: `default_currency` (`INR`).

### Changed
- **2.0 conventions:** `BaseServiceProvider` (routes, views, migrations, `commerce:seed`, conf auto-detected); requires PHP 8.3, Laravel 12/13, `iquesters/foundation`, `iquesters/user-interface` and `iquesters/organisation` 2.x; tests (Testbench), Pint, Larastan, CI.
- `product_metas.meta_value` is text.
- The products migration has a date prefix (`2025_10_01_000001_…`) and skips tables that exist.

### Removed
- The old product pages and `ProductController` (they fell back to a made-up "Demo Organisation"), `config/product.php` and `PRODUCT_LAYOUT`, and the package layout.
