<?php

namespace Iquesters\Commerce\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Support\OrderDetails;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Commerce\Support\ProductAccess;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationContext;

/**
 * Orders for the generic table (order-table, rows from data()): super-admins
 * and organisation admins, each for their organisations. Paying is the payment
 * module's screen; here: the order, its lines and history, and cancelling it.
 */
class OrderAdminController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function data(Request $request): JsonResponse
    {
        $query = $this->scoped($request)->with('organisation:id,name')->withCount('lines');

        if (in_array($request->query('status'), Order::STATUSES, true)) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('ref_type')) {
            $query->where('ref_type', (string) $request->query('ref_type'))
                ->when($request->filled('ref_id'), fn ($q) => $q->where('ref_id', (int) $request->query('ref_id')));
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('reference', 'like', $like)
                ->orWhere('buyer_name', 'like', $like)->orWhere('buyer_email', 'like', $like)->orWhere('buyer_phone', 'like', $like));
        }

        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        // The table's column → what it sorts by; ?sort=status_label,-created_at sorts by several (Shift-click).
        $sorts = [
            'reference' => 'orders.reference',
            'buyer' => 'orders.buyer_name',
            'total' => 'orders.total', 'total_label' => 'orders.total',
            'status' => 'orders.status', 'status_label' => 'orders.status',
            'organisation' => Organisation::query()->select('name')->whereColumn('organisations.id', 'orders.organisation_id'),
            'created_at' => 'orders.created_at',
        ];
        $sorted = false;
        foreach (array_filter(explode(',', (string) $request->query('sort', ''))) as $sort) {
            if ($column = $sorts[ltrim($sort, '-')] ?? null) {
                $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
                $sorted = true;
            }
        }
        $sorted ? $query->orderByDesc('orders.id') : $query->latest('orders.id');

        $rows = $query->skip($offset)->take($length)->get()->map(fn (Order $o) => $this->row($o))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    public function record(Request $request, string $uid): JsonResponse
    {
        $order = $this->find($request, $uid);

        return ApiResponse::success($this->row($order) + OrderDetails::of($order));
    }

    /** The order as a page part, for a list whose admin kept it (the component order.details shows it now). */
    public function summary(Request $request, string $uid): View
    {
        $order = $this->find($request, $uid)->load(['lines', 'histories']);

        return view('commerce::orders.summary', ['order' => $order]);
    }

    /** The cancel form (order-cancel) posts here. */
    public function cancel(Request $request, string $uid): JsonResponse
    {
        $order = $this->find($request, $uid);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $from = $order->status;

        try {
            $cancelled = $this->orders->cancel($order, $data['reason'], (int) $request->user()->id);
        } catch (OrderException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors ?: ['reason' => [$e->getMessage()]]], 422);
        }
        // Cancelled here by an admin; other ways (a registration, time to pay ran out) are in the
        // order's history, and in the activity log as what they are.
        ActivityLog::recordChange('commerce.order_cancelled', $order, ['status' => [$from, Order::STATUS_CANCELLED]],
            ['order' => $order->reference, 'total' => $order->total, 'currency' => $order->currency]);
        Hook::fire('commerce.order.cancelled', $cancelled, ['by' => 'admin']);

        return response()->json(['success' => true, 'message' => 'Order cancelled; its stock is free again.']);
    }

    private function scoped(Request $request): Builder
    {
        $allowed = ProductAccess::organisationIds($request->user());
        $context = app()->bound(OrganisationContext::class) ? app(OrganisationContext::class)->id($request->user()) : null;
        if ($context && in_array($context, $allowed, true)) {
            $allowed = [$context];
        }

        return Order::query()->whereIn('organisation_id', $allowed);
    }

    private function find(Request $request, string $uid): Order
    {
        $order = Order::query()->with('organisation:id,name')->where('uid', $uid)->first();
        abort_unless($order && ProductAccess::canManageOrganisation($request->user(), (int) $order->organisation_id), 404);

        return $order;
    }

    private function row(Order $order): array
    {
        return [
            'uid' => $order->uid,
            'reference' => $order->reference,
            'organisation' => $order->organisation?->name,
            'buyer_name' => $order->buyer_name,
            'buyer_email' => $order->buyer_email,
            'buyer_phone' => $order->buyer_phone,
            'buyer' => trim(($order->buyer_name ?? '').($order->buyer_phone ? ' · '.$order->buyer_phone : '')),
            'total' => $order->total,
            'total_label' => $order->currency.' '.number_format((float) $order->total, 2),
            'status' => $order->status,
            'status_label' => $order->statusLabel(),
            'status_tone' => Order::TONES[$order->status] ?? 'unknown',
            'source' => $order->source,
            'lines' => $lines = (int) ($order->lines_count ?? $order->lines()->count()),
            'lines_label' => $lines.' '.Str::plural('item', $lines),
            'created_at' => (LocalTime::show($order->created_at, 'datetime') ?: null),
            'paid_at' => (LocalTime::show($order->paid_at, 'datetime') ?: null),
            'can_cancel' => $order->canMoveTo(Order::STATUS_CANCELLED) ? '1' : '0',
        ];
    }
}
