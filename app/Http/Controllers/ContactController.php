<?php

namespace App\Http\Controllers;

use App\Http\Resources\ContactResource;
use App\Models\Contact;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

class ContactController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        // Phase 0: only sending a message (store) stays public.
        // Listing, marking as read and deleting messages are admin-only.
        $this->middleware('auth:api')->except(['store']);
        $this->middleware('admin')->except(['store']);
    }

    // إرسال رسالة جديدة (POST)
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'message' => 'required|string',
        ]);

        $contact = Contact::create($validated);

        return $this->success($this->resourceArray(new ContactResource($contact)), 'Message sent successfully!', 201);
    }

    // عرض جميع الرسائل (GET)
    public function index(Request $request)
    {
        $query = Contact::query();

        // تصفية حسب حالة القراءة إذا تم توفيرها
        if ($request->has('is_read')) {
            $isRead = filter_var($request->input('is_read'), FILTER_VALIDATE_BOOLEAN);
            $query->where('is_read', $isRead);
        }

        return $this->successPaginated(
            $query->orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            ContactResource::class,
            'Messages retrieved successfully'
        );
    }

    // تمييز الرسالة كمقروءة (PUT/PATCH)
    public function markAsRead($id)
    {
        $message = Contact::findOrFail($id);
        $message->update(['is_read' => true]);

        return $this->success($this->resourceArray(new ContactResource($message)), 'Message marked as read');
    }

    // حذف رسالة (DELETE)
    public function destroy($id)
    {
        $message = Contact::findOrFail($id);
        $message->delete();

        return $this->success(null, 'Message deleted successfully');
    }
}
