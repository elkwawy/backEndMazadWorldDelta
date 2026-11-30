<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReviewFraudFlagRequest;
use App\Http\Resources\FraudFlagResource;
use App\Models\FraudFlag;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

/**
 * Wave Final (A6): admin review of fraud flags.
 *
 * Every method here is admin-only: the constructor applies
 * auth:api + the admin gate (same pattern as
 * AdminOrderController). Flags are read-only evidence until an
 * admin acts on them:
 *   - index: all flags, newest first, optional ?status= and
 *     ?rule= filters;
 *   - review: marks a flag 'reviewed' and stores the admin's
 *     note (the audit trail) and the reviewing admin's id;
 *   - dismiss: marks a flag 'dismissed' (false positive) and
 *     stores the reviewing admin's id.
 * There is NO automatic action on a flag - no restriction, no
 * ban, no bid reversal. What happens after a review (warning a
 * client, suspending a seller, ...) is a manual admin decision
 * outside this API.
 */
class FraudFlagController extends Controller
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
            'status' => 'nullable|in:open,reviewed,dismissed',
            'rule' => 'nullable|string|max:100',
        ]);

        // Dashboard QA (M14): reviewedBy is eager-loaded so the
        // resource can expose the reviewer's name without an
        // extra query per row.
        $query = FraudFlag::query()->with(['client', 'auction', 'reviewedBy']);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['rule'])) {
            $query->where('rule', $validated['rule']);
        }

        return $this->successPaginated(
            $query->orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            FraudFlagResource::class,
            'Fraud flags retrieved successfully'
        );
    }

    public function review(ReviewFraudFlagRequest $request, $id)
    {
        $flag = FraudFlag::findOrFail($id);

        $flag->update([
            'status' => 'reviewed',
            'reviewed_by' => $request->user()->id,
            'admin_note' => $request->validated()['admin_note'] ?? $flag->admin_note,
        ]);

        return $this->success(
            $this->resourceArray(new FraudFlagResource($flag->fresh()->load(['client', 'auction', 'reviewedBy']))),
            'Fraud flag marked as reviewed'
        );
    }

    public function dismiss(Request $request, $id)
    {
        $flag = FraudFlag::findOrFail($id);

        $flag->update([
            'status' => 'dismissed',
            'reviewed_by' => $request->user()->id,
        ]);

        return $this->success(
            $this->resourceArray(new FraudFlagResource($flag->fresh()->load(['client', 'auction', 'reviewedBy']))),
            'Fraud flag dismissed'
        );
    }
}
