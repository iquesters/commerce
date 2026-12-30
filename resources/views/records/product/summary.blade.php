{{--
    Record component "product.summary": one row of the Products list. The name with its status badge,
    what kind of product it is, its price now, whether it is on sale and what is left. Filled in the
    browser from the row (Support\ProductCard; see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $bindings = [
        '__NAME__' => ['type' => 'text', 'paths' => ['name'], 'fallback' => '—', 'skeleton' => '10rem'],
        '__STATUS__' => RecordParts::status(),
        '__TYPE__' => RecordParts::text('shapes', ['type_label'], '5rem'),
        '__PRICE__' => ['type' => 'text', 'paths' => ['price_now_label'], 'fallback' => '', 'skeleton' => '5rem'],
        '__SALE__' => RecordParts::text('store', ['on_sale'], '5rem'),
        '__STOCK__' => RecordParts::text('boxes-stacked', ['stock_label'], '5rem'),
    ];
@endphp
<x-userinterface::record-summary title="__NAME__">
    <div class="d-flex justify-content-between gap-2">
        <span class="text-truncate">__TYPE__</span>
        <span class="fw-semibold text-body text-nowrap">__PRICE__</span>
    </div>
    <div class="d-flex justify-content-between gap-2">
        <span class="text-truncate">__SALE__</span>
        <span class="text-nowrap">__STOCK__</span>
    </div>
</x-userinterface::record-summary>
<script type="application/json" data-component-bindings>@json($bindings)</script>
