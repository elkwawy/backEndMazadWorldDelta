<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConfirmPaymentRequest;
use App\Http\Resources\OrderResource;
use App\Models\Client;
use App\Models\Order;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Wave 2-A (E2): the authenticated client's own orders.
 *
 * All routes live under the /site group with the auth:site guard
 * (see routes/api.php). A client can only ever see or confirm
 * their own orders: lookups are scoped to the authenticated
 * client's orders, so another client's id returns 404, never
 * 403 with a leak. Payment here is MANUAL: the client confirms
 * they paid (with a payment reference); an admin then verifies
 * it and marks the order paid (AdminOrderController).
 */
class ClientOrderController extends Controller
{
    use HttpResponses;

    public function index(Request $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        return $this->successPaginated(
            $client->orders()->with(['auction', 'client'])->orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            OrderResource::class,
            'Orders retrieved successfully'
        );
    }

    public function show(Request $request, $id)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // Scoped to the owner's orders: another client's order id
        // is a 404 here, not a leak.
        $order = $client->orders()->with(['auction', 'client'])->findOrFail($id);

        return $this->success($this->resourceArray(new OrderResource($order)), 'Order found');
    }

    public function confirmPayment(ConfirmPaymentRequest $request, $id)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // Medium fixes (M4): the order row is locked and both the
        // status AND the payment deadline are re-checked inside
        // the transaction - a confirmation racing the expiry job
        // cannot slip through after the deadline. The old code
        // checked the status only, on an unlocked row, so a
        // confirmation submitted one second after the deadline
        // (before the hourly job swept it) was accepted.
        $result = DB::transaction(function () use ($client, $request, $id) {
            $order = $client->orders()->where('id', $id)->lockForUpdate()->first();

            if (! $order) {
                return ['error' => ['message' => 'Order not found', 'status' => 404]];
            }

            if ($order->status !== 'pending_payment') {
                return ['error' => ['message' => 'Only a pending payment order can be confirmed', 'status' => 409]];
            }

            if ($order->payment_deadline !== null && $order->payment_deadline->isPast()) {
                return ['error' => ['message' => 'The payment deadline has expired', 'status' => 409]];
            }

            $order->update([
                'proof_submitted' => true,
                'payment_reference' => $request->validated()['payment_reference'],
            ]);

            return ['order' => $order->fresh()->load(['auction', 'client'])];
        });

        if (isset($result['error'])) {
            return $this->error(null, $result['error']['message'], $result['error']['status']);
        }

        return $this->success(
            $this->resourceArray(new OrderResource($result['order'])),
            'Payment confirmation submitted successfully'
        );
    }

    private function client(Request $request): ?Client
    {
        $client = $request->user('site') ?? $request->user();

        return $client instanceof Client ? $client : null;
    }
}
