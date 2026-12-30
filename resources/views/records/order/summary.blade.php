{{--
    Record component "order.summary": one row of the Orders list. The reference with its
    status badge, who bought, the total, how many items and when. Filled in the browser from the row (see user-interface docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $bindings = [
        '__REF__' => ['type' => 'text', 'paths' => ['reference'], 'fallback' => '—', 'skeleton' => '5rem'],
        '__STATUS__' => RecordParts::status(),
        '__BUYER__' => RecordParts::text('user', ['buyer_name', 'buyer_email', 'buyer_phone'], '8rem'),
        '__TOTAL__' => ['type' => 'text', 'paths' => ['total_label'], 'fallback' => '', 'skeleton' => '5rem'],
        '__ITEMS_LABEL__' => RecordParts::text('bag-shopping', ['lines_label'], '3rem'),
        '__CREATED__' => ['type' => 'text', 'paths' => ['created_at'], 'fallback' => '', 'skeleton' => '7rem'],
    ];
@endphp
<x-userinterface::record-summary title="__REF__">
    <div class="d-flex justify-content-between gap-2">
        <span class="text-truncate">__BUYER__</span>
        <span class="fw-semibold text-body text-nowrap">__TOTAL__</span>
    </div>
    <div class="d-flex justify-content-between gap-2">
        <span class="text-truncate">__ITEMS_LABEL__</span>
        <span class="text-nowrap">__CREATED__</span>
    </div>
</x-userinterface::record-summary>
<script type="application/json" data-component-bindings>@json($bindings)</script>
