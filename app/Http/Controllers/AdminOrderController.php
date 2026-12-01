<?php

namespace App\Http\Controllers;

use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\OrderService;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

/**
 * Wave 2-A (E2): admin order management (manual payment flow).
 *
 * Every method here is admin-only: the constructor applies
 * auth:api + the admin gate (same pattern as BidController).
 *   - index: all orders, newest first, optional ?status= filter;
 *   - markPaid: the admin verified the client's manual payment
 *     (sets the order paid and the auction 'completed');
 *   - cancel: the admin cancels a pending order (the auction goes
 *     back to 'ended').
 * Both transitions go through OrderService, which locks the order
 * row and re-checks the status: a non-pending order answers 409.
 */
class AdminOrderController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        $this->middleware('auth:api');
        $this->middleware('admin');
    }

    public function index(Request $request)
    {
        $validated = $request->validate([
            'status' => 'nullable|in:pending_payment,paid,cancelled,expired',
            // Dashboard QA (M15 / B18): server-side search. Matches
            // the client's name or email, the auction's title, and
            // the payment_reference. Plain LIKE on every driver
            // (sqlite AND MySQL) - the same fallback pattern the
            // auctions `q` uses on non-MySQL drivers.
            'q' => 'nullable|string|max:255',
        ]);

        $query = Order::query()->with(['auction', 'client']);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['q'])) {
            $q = $validated['q'];

            $query->where(function ($sub) use ($q) {
                $sub->where('payment_reference', 'like', '%'.$q.'%')
                    ->orWhereHas('client', fn ($clients) => $clients
                        ->where('name', 'like', '%'.$q.'%')
                        ->orWhere('email', 'like', '%'.$q.'%'))
                    ->orWhereHas('auction', fn ($auctions) => $auctions
                        ->where('title', 'like', '%'.$q.'%'));
            });
        }

        return $this->successPaginated(
            $query->orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            OrderResource::class,
            'Orders retrieved successfully'
        );
    }

    public function show($id)
    {
        $order = Order::with(['auction', 'client'])->findOrFail($id);

        return $this->success($this->resourceArray(new OrderResource($order)), 'Order found');
    }

    public function markPaid($id)
    {
        $order = Order::findOrFail($id);

        if (! app(OrderService::class)->markPaid($order)) {
            return $this->error(null, 'Only a pending payment order can be marked as paid', 409);
        }

        return $this->success(
            $this->resourceArray(new OrderResource($order->fresh()->load(['auction', 'client']))),
            'Order marked as paid'
        );
    }

    public function cancel($id)
    {
        $order = Order::findOrFail($id);

        if (! app(OrderService::class)->cancel($order)) {
            $message = 'Only a pending payment order can be cancelled';

            if ($order->status === 'pending_payment'
                && $order->payment_deadline !== null
                && $order->payment_deadline->isPast()
            ) {
                $message = 'This order has passed its payment deadline and can no longer be cancelled. It will be expired by the payment-expiry process.';
            }

            return $this->error(null, $message, 409);
        }

        return $this->success(
            $this->resourceArray(new OrderResource($order->fresh()->load(['auction', 'client']))),
            'Order cancelled'
        );
    }
}
