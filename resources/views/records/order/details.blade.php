{{--
    Record component "order.details": an order opened from the Orders list. Who bought, what (each
    item with its price, discount and notes), the payment in its status' colour, and what happened.
    Filled in the browser from /orders/data/{uid} (Support\OrderDetails; see user-interface
    docs/record-components.md).
--}}
@use('Iquesters\UserInterface\Support\RecordParts')
@php
    $text = fn (string $path, string|false|null $skeleton = null, string $fallback = '') => ['type' => 'text', 'paths' => [$path], 'fallback' => $fallback] + ($skeleton === null ? [] : ['skeleton' => $skeleton]);
    $when = fn (string $path, string $template, array $more = []) => ['type' => 'template', 'fields' => ['value' => ['paths' => [$path]]], 'condition' => 'value', 'template' => $template, 'fallback_template' => ''] + $more;

    $note = '<div class="d-flex gap-2"><span class="text-muted" style="min-width: 7rem;">__LABEL__</span><span class="text-break">__VALUE__</span></div>';
    $item = '<div class="d-flex gap-3 px-3 py-2 border-top">'
        .'<span class="d-flex align-items-center justify-content-center flex-shrink-0 rounded-circle bg-body-secondary" style="width: 2.25rem; height: 2.25rem;"><i class="fas fa-__ICON__" aria-hidden="true"></i></span>'
        .'<div class="flex-grow-1" style="min-width: 0;"><div class="d-flex justify-content-between gap-3"><span class="fw-semibold text-break">__NAME__</span><span class="fw-semibold text-nowrap">__PRICE__</span></div>'
        .'<div class="d-flex justify-content-between gap-3 text-muted"><span>__COUNT__</span>__FULL__</div>__OFF____FOR____BUNDLE____VALID____NOTES__</div></div>';
    $step = '<div class="d-flex gap-3 pb-3">'
        .'<span class="d-flex align-items-center justify-content-center flex-shrink-0 rounded-circle bg-__COLOUR__-subtle text-__COLOUR__-emphasis" style="width: 2.25rem; height: 2.25rem;"><i class="fas fa-__ICON__" aria-hidden="true"></i></span>'
        .'<div style="min-width: 0;"><div class="fw-semibold">__LABEL__</div><div class="text-muted">__WHEN__</div>__NOTE__</div></div>';

    $bindings = [
        '__REF__' => $text('reference', '8rem', '—'),
        '__STATUS__' => RecordParts::status(),
        '__CREATED__' => RecordParts::text('calendar', ['created_at'], '9rem'),
        '__ORGANISATION__' => RecordParts::text('building', ['organisation'], '9rem'),
        '__TOTAL__' => $text('total_label', '6rem'),
        '__BUYER__' => RecordParts::text('user', ['buyer_name', 'buyer_email', 'buyer_phone'], '9rem'),
        '__PHONE__' => $when('buyer_phone', '<a class="text-decoration-none" href="tel:__VALUE__"><i class="fas fa-fw fa-phone me-1" aria-hidden="true"></i>__VALUE__</a>', ['skeleton' => '8rem']),
        '__EMAIL__' => $when('buyer_email', '<a class="text-decoration-none text-break" href="mailto:__VALUE__"><i class="fas fa-fw fa-envelope me-1" aria-hidden="true"></i>__VALUE__</a>'),
        '__LINES__' => [
            'type' => 'list', 'paths' => ['items'], 'template' => '__ITEMS__', 'fallback_template' => '',
            'item' => ['html' => $item, 'bindings' => [
                '__ICON__' => $text('icon', false, 'box'),
                '__NAME__' => $text('description', '11rem', '—'),
                '__PRICE__' => $text('total_label', '5rem'),
                '__COUNT__' => $text('count_label', '7rem'),
                '__FULL__' => $when('full_label', '<span class="text-decoration-line-through text-nowrap">__VALUE__</span>'),
                '__OFF__' => $when('off_label', '<div class="text-muted"><i class="fas fa-fw fa-tag me-1 opacity-75" aria-hidden="true"></i>Discount __VALUE__</div>'),
                '__FOR__' => $when('for', '<div class="text-muted"><i class="fas fa-fw fa-user me-1 opacity-75" aria-hidden="true"></i>For __VALUE__</div>'),
                '__BUNDLE__' => $when('bundle', '<div class="text-muted"><i class="fas fa-fw fa-layer-group me-1 opacity-75" aria-hidden="true"></i>In __VALUE__</div>'),
                '__VALID__' => $when('valid_label', '<div class="text-muted"><i class="fas fa-fw fa-calendar-check me-1 opacity-75" aria-hidden="true"></i>Valid __VALUE__</div>'),
                '__NOTES__' => [
                    'type' => 'list', 'paths' => ['notes'], 'fallback_template' => '', 'skeleton' => false,
                    'template' => RecordParts::more('More about this item', '__ITEMS__'),
                    'item' => ['html' => $note, 'bindings' => ['__LABEL__' => $text('label'), '__VALUE__' => $text('value')]],
                ],
            ]],
        ],
        '__PAYMENT_TONE__' => $text('payment_colour', false, 'secondary'),
        '__DISCOUNTS__' => [
            'type' => 'template', 'condition' => 'discount', 'fallback_template' => '',
            'fields' => ['subtotal' => ['paths' => ['subtotal_label']], 'discount' => ['paths' => ['discount_label']]],
            'template' => '<div class="d-flex justify-content-between text-muted"><span>Subtotal</span><span class="text-nowrap">__SUBTOTAL__</span></div>'
                .'<div class="d-flex justify-content-between text-muted"><span><i class="fas fa-fw fa-tag me-1 opacity-75" aria-hidden="true"></i>Discount</span><span class="text-nowrap">−__DISCOUNT__</span></div>',
        ],
        '__INFO__' => RecordParts::rows([
            ['arrow-right-to-bracket', 'Came from', ['source_label']],
            ['tag', 'Discount code', ['code_label']],
            ['note-sticky', 'Note', ['note_label']],
            ['hourglass-half', 'To be paid by', ['pay_by_label']],
            ['play', 'Payment started', ['payment_started_label']],
            ['calendar-check', 'Paid on', ['paid_at']],
        ]),
        '__HISTORY__' => [
            'type' => 'list', 'paths' => ['history'], 'fallback_template' => '',
            'template' => RecordParts::section('clock-rotate-left', 'What happened', '<div class="pt-2">__ITEMS__</div>'),
            'item' => ['html' => $step, 'bindings' => [
                '__COLOUR__' => $text('colour', false, 'secondary'),
                '__ICON__' => $text('icon', false, 'circle'),
                '__LABEL__' => $text('label', '8rem'),
                '__WHEN__' => $text('when', '9rem'),
                '__NOTE__' => $when('note', '<div class="text-break">__VALUE__</div>'),
            ]],
        ],
    ];
@endphp
<div class="d-grid gap-3 small">
    <x-userinterface::record-header title="__REF__">
        <div>__CREATED__</div>
        <div>__ORGANISATION__</div>
        <x-slot:aside><div class="fs-4 fw-semibold">__TOTAL__</div></x-slot:aside>
    </x-userinterface::record-header>

    <x-userinterface::record-section icon="address-card" title="Buyer">
        <div class="fw-semibold text-break">__BUYER__</div>
        <div class="d-flex flex-wrap column-gap-3">__PHONE__ __EMAIL__</div>
    </x-userinterface::record-section>

    <x-userinterface::record-section icon="bag-shopping" title="Items" flush>__LINES__</x-userinterface::record-section>

    <x-userinterface::record-section icon="receipt" title="Payment" tone="__PAYMENT_TONE__">
        <div class="d-grid gap-1">
            __DISCOUNTS__
            <div class="d-flex justify-content-between fw-semibold fs-5"><span>Total</span><span class="text-nowrap">__TOTAL__</span></div>
        </div>
    </x-userinterface::record-section>

    <x-userinterface::record-section icon="circle-info" title="Details" flush>__INFO__</x-userinterface::record-section>

    __HISTORY__
</div>
<script type="application/json" data-component-bindings>@json($bindings)</script>
