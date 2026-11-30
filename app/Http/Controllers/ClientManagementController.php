<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateClientProfileRequest;
use App\Http\Requests\UpdateClientRequest;
use App\Http\Resources\ClientResource;
use App\Models\Client;
use App\Traits\HttpResponses;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/**
 * Wave Final (client management fix): the missing client
 * show / update / delete, and the client self-service profile.
 *
 * SiteAuthController had no show/update/delete for clients at
 * all - an admin could list clients (GET /clients) but could not
 * open one, correct one, or remove one. This controller closes
 * that gap. It has NO constructor middleware on purpose: the
 * admin methods and the client self-service methods run under
 * different guards, so the middleware lives on the route groups
 * in routes/api.php (admin: auth:api + admin; self-service:
 * auth:site).
 *
 * Admin (auth:api + admin):
 *   - show: one client;
 *   - update: name / email / is_verified only - password and otp
 *     are prohibited by UpdateClientRequest (see there);
 *   - destroy: deletes the client. The existing FKs decide what
 *     happens to their records (bids/orders keep the row with
 *     client_id NULL via nullOnDelete; watchlists, auto-bids and
 *     price alerts cascade). If a constraint still blocks the
 *     delete, the QueryException is caught and answered 409 -
 *     the client is NOT deleted by force and no records are
 *     touched. NOTE: this fix deliberately does NOT change any
 *     Wave 1 / Wave 2-A migration to alter FK behaviour.
 *
 * Client self-service (auth:site):
 *   - me: the authenticated client's own profile;
 *   - updateMe: the client may change their own name ONLY.
 *     Email change is rejected (UpdateClientProfileRequest):
 *     the email is the login identity + the OTP identity, so a
 *     self-service email change would let an account move to a
 *     new address without any verification. A client who needs
 *     a different email must contact an admin.
 */
class ClientManagementController extends Controller
{
    use HttpResponses;

    public function show($id)
    {
        $client = Client::findOrFail($id);

        return $this->success($this->resourceArray(new ClientResource($client)), 'Client found');
    }

    public function update(UpdateClientRequest $request, $id)
    {
        $client = Client::findOrFail($id);

        // Low fixes (L9): is_verified is internal-only now (not
        // $fillable), so this is forceFill() - the old update()
        // would have silently dropped it and the admin's change
        // would have "succeeded" without doing anything.
        $client->forceFill($request->validated())->save();

        return $this->success($this->resourceArray(new ClientResource($client->fresh())), 'Client updated successfully');
    }

    public function destroy($id)
    {
        $client = Client::findOrFail($id);

        try {
            $client->delete();
        } catch (QueryException $e) {
            return $this->error(null, 'Cannot delete client with existing records', 409);
        }

        return $this->success(null, 'Client deleted successfully');
    }

    public function me(Request $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        return $this->success($this->resourceArray(new ClientResource($client)), 'Profile retrieved successfully');
    }

    public function updateMe(UpdateClientProfileRequest $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        $client->update($request->validated());

        return $this->success($this->resourceArray(new ClientResource($client->fresh())), 'Profile updated successfully');
    }

    private function client(Request $request): ?Client
    {
        $client = $request->user('site') ?? $request->user();

        return $client instanceof Client ? $client : null;
    }
}
