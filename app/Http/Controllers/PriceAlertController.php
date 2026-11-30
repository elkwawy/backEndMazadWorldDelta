<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePriceAlertRequest;
use App\Http\Resources\PriceAlertResource;
use App\Models\Client;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

/**
 * Wave Final (I2): the authenticated client's smart price alerts.
 *
 * All routes live under the /site group with the auth:site guard
 * (see routes/api.php). A client can only ever create, list or
 * delete their own alerts: the client id always comes from the
 * token, never from the request body, and lookups are scoped to
 * the client's own alerts - another client's alert id returns
 * 404, never 403 with a leak. The hourly CheckPriceAlerts job
 * matches new active auctions against these alerts.
 */
class PriceAlertController extends Controller
{
    use HttpResponses;

    public function index(Request $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        return $this->successPaginated(
            $client->priceAlerts()->with('category')->orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            PriceAlertResource::class,
            'Price alerts retrieved successfully'
        );
    }

    public function store(StorePriceAlertRequest $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        $validated = $request->validated();

        $alert = $client->priceAlerts()->create([
            'category_id' => $validated['category_id'] ?? null,
            'keyword' => $validated['keyword'] ?? null,
            'max_price' => $validated['max_price'],
            'is_active' => true,
        ]);

        return $this->success(
            $this->resourceArray(new PriceAlertResource($alert)),
            'Price alert created successfully',
            201
        );
    }

    public function destroy(Request $request, $id)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // Scoped to the owner's alerts: another client's alert id
        // is a 404 here, not a leak.
        $alert = $client->priceAlerts()->findOrFail($id);

        $alert->delete();

        return $this->success(null, 'Price alert deleted successfully');
    }

    private function client(Request $request): ?Client
    {
        $client = $request->user('site') ?? $request->user();

        return $client instanceof Client ? $client : null;
    }
}
