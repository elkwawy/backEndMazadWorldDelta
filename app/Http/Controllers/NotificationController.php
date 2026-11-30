<?php

namespace App\Http\Controllers;

use App\Http\Resources\NotificationResource;
use App\Models\Client;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

/**
 * Wave 1 (E1): the authenticated client's own notifications.
 *
 * All routes live under the /site group with the auth:site guard
 * (see routes/api.php). A client can only ever see or touch their
 * own notifications: lookups are scoped to the authenticated
 * client's notifications relation, so another client's id returns
 * 404, never 403 with a leak.
 */
class NotificationController extends Controller
{
    use HttpResponses;

    public function index(Request $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        return $this->successPaginated(
            $client->notifications()->latest()->paginate($this->perPage($request)),
            NotificationResource::class,
            'Notifications retrieved successfully'
        );
    }

    public function markAsRead(Request $request, $id)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // Scoped to the owner's notifications: another client's
        // notification id is a 404 here, not a leak.
        $notification = $client->notifications()->where('id', $id)->firstOrFail();
        $notification->markAsRead();

        return $this->success($this->resourceArray(new NotificationResource($notification->fresh())), 'Notification marked as read');
    }

    public function markAllAsRead(Request $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        $count = $client->unreadNotifications()->count();
        $client->unreadNotifications->markAsRead();

        return $this->success(['marked_as_read' => $count], 'All notifications marked as read');
    }

    private function client(Request $request): ?Client
    {
        $client = $request->user('site') ?? $request->user();

        return $client instanceof Client ? $client : null;
    }
}
