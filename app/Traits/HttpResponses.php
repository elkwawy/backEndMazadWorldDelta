<?php

namespace App\Traits;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

trait HttpResponses
{
    /**
     * Phase 3: the single API envelope for every response.
     * Success: {success: true, message, data} (+ 'meta' only when given).
     */
    protected function success($data, $message = null, $code = 200, $meta = null): JsonResponse
    {
        $payload = [
            'success' => true,
            'message' => $message,
            'data' => $data,
        ];

        if ($meta !== null) {
            $payload['meta'] = $meta;
        }

        return response()->json($payload, $code);
    }

    /**
     * Phase 3: error envelope: {success: false, message, data}.
     * $data is null unless the caller has structured error detail.
     */
    protected function error($data, $message = null, $code = 500): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    /**
     * Phase 3: paginated list responses. $resourceClass is the
     * JsonResource class for one item; data is a plain array of
     * resolved resources, meta carries the pagination info.
     * Resolves each resource via toArray() directly (no framework
     * resolve() magic), so the shape is identical to single-item
     * responses.
     */
    protected function successPaginated(LengthAwarePaginator $paginator, string $resourceClass, $message = null): JsonResponse
    {
        $data = collect($paginator->items())
            ->map(fn ($item) => (new $resourceClass($item))->toArray(request()))
            ->all();

        $meta = [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];

        return $this->success($data, $message, 200, $meta);
    }

    /**
     * Phase 3: page size for list endpoints. Default 15, capped at 100.
     */
    protected function perPage(Request $request): int
    {
        return min(max((int) $request->input('per_page', 15), 1), 100);
    }

    /**
     * Phase 3: resolve one resource to a plain array for embedding
     * inside another response (e.g. placeBid returns bid + auction).
     */
    protected function resourceArray($resource): array
    {
        return $resource->toArray(request());
    }
}
