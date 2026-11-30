<?php

namespace App\Http\Controllers;
use App\Http\Requests\StoreFaqRequest;
use App\Http\Requests\UpdateFaqRequest;
use App\Http\Resources\FaqResource;
use App\Models\Faq;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

class FaqController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        $this->middleware('auth:api')->except(['index', 'showSingleFaq']);
        $this->middleware('admin')->except(['index', 'showSingleFaq']);
    }

    public function index(Request $request)
    {
        // Dashboard QA fixes (H7): the admin dashboard filters by
        // is_active (All / Active / Inactive) and re-activates hidden
        // FAQs. Without the param the public behaviour is unchanged:
        // only active FAQs are listed.
        $query = Faq::query();

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        } else {
            $query->where('is_active', true);
        }

        return $this->successPaginated(
            $query->orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            FaqResource::class,
            'FAQs found'
        );
    }

    public function showSingleFaq($id)
    {
        $faq = Faq::findOrFail($id);

        return $this->success($this->resourceArray(new FaqResource($faq)), 'Faq found');
    }

    public function store(StoreFaqRequest $request)
    {
        $faq = Faq::create($request->validated());

        return $this->success($this->resourceArray(new FaqResource($faq)), 'FAQ created successfully', 201);
    }

    public function update(UpdateFaqRequest $request, $id)
    {
        $faq = Faq::findOrFail($id);
        $faq->update($request->validated());

        return $this->success($this->resourceArray(new FaqResource($faq)), 'FAQ updated successfully');
    }


    public function kill($id)
    {
        $faq = Faq::findOrFail($id);
        $faq->delete();

        return $this->success(null, 'faq deleted successfully');
    }
}
