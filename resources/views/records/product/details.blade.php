{{--
    Record component "product.details": a product opened from the Products list (the view mode of its
    form; Edit shows the form). Its price, stock and whether it is on sale in colour, a bundle's
    products, then its sections. Filled in the browser from /products/data/{uid} (Support\ProductCard;
    see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $text = fn (string $path, string|false|null $skeleton = null, string $fallback = '') => ['type' => 'text', 'paths' => [$path], 'fallback' => $fallback] + ($skeleton === null ? [] : ['skeleton' => $skeleton]);
    $when = fn (string $path, string $template) => ['type' => 'template', 'fields' => ['value' => ['paths' => [$path]]], 'condition' => 'value', 'template' => $template, 'fallback_template' => ''];

    $item = '<div class="d-flex align-items-center gap-3 px-3 py-2 border-top">'
        .'<span class="d-flex align-items-center justify-content-center flex-shrink-0 rounded-circle bg-body-secondary" style="width: 2.25rem; height: 2.25rem;"><i class="fas fa-__ICON__" aria-hidden="true"></i></span>'
        .'<div class="flex-grow-1 fw-semibold text-break" style="min-width: 0;">__NAME__</div><div class="text-end text-nowrap"><div class="fw-semibold">__PRICE__</div>__FULL__</div></div>';

    $bindings = [
        '__NAME__' => $text('name', '13rem', '—'),
        '__STATUS__' => RecordParts::status(),
        '__TYPE__' => RecordParts::text('shapes', ['type_label'], '6rem'),
        '__ORGANISATION__' => RecordParts::text('building', ['organisation'], '9rem'),
        '__PRICE__' => RecordParts::stat('tag', 'Price', ['price_now_label']),
        '__STOCK__' => RecordParts::stat('boxes-stacked', 'Stock', ['stock_label'], 'info', false),
        '__SALE__' => RecordParts::stat('store', 'Now', ['on_sale'], ['sale_colour'], false),
        '__EARLY__' => $when('early_label', RecordParts::section('clock', 'Price for now', '__VALUE__', ['tone' => 'warning'])),
        '__ITEMS_LIST__' => ['type' => 'list', 'paths' => ['items_list'], 'fallback_template' => '', 'skeleton' => false,
            'template' => RecordParts::section('layer-group', 'In this bundle', '__ITEMS__', ['tone' => 'primary', 'flush' => true]),
            'item' => ['html' => $item, 'bindings' => [
                '__ICON__' => $text('icon', false, 'box'),
                '__NAME__' => $text('name', null, '—'),
                '__PRICE__' => $text('price_label'),
                '__FULL__' => $when('full_label', '<span class="text-muted text-decoration-line-through">__VALUE__</span>'),
            ]]],
        '__ABOUT__' => $when('description', RecordParts::section('file-lines', 'About', '<div class="text-break" style="white-space: pre-line;">__VALUE__</div>')),
        '__WHY__' => $when('donation_message', RecordParts::section('hand-holding-heart', 'Why give', '<div class="text-break" style="white-space: pre-line;">__VALUE__</div>')),
        '__INFO__' => RecordParts::rows([
            ['box', 'What it is', ['kind_label']],
            ['users', 'Who can buy it', ['visibility_label']],
            ['calendar-check', 'Valid', ['valid_label']],
            ['coins', 'Amount', ['limits_label']],
            ['hand-holding-heart', 'Suggested amounts', ['suggested_label']],
            ['star', 'Highlighted amount', ['highlight_label']],
            ['bag-shopping', 'Offered', ['offered_label']],
            ['door-open', 'On sale from', ['sale_from_label']],
            ['door-closed', 'On sale until', ['sale_until_label']],
            ['barcode', 'SKU', ['sku']],
            ['calendar', 'Added on', ['created_at']],
        ]),
    ];
@endphp
<div class="d-grid gap-3 small">
    <x-userinterface::record-header title="__NAME__">
        <div>__TYPE__</div>
        <div>__ORGANISATION__</div>
    </x-userinterface::record-header>

    <div class="d-flex flex-wrap gap-2">__PRICE__ __STOCK__ __SALE__</div>

    __EARLY__

    __ITEMS_LIST__

    __ABOUT__

    __WHY__

    <x-userinterface::record-section icon="circle-info" title="Details" flush>__INFO__</x-userinterface::record-section>
</div>
<script type="application/json" data-component-bindings>@json($bindings)</script>
