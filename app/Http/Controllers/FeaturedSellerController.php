<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFeaturedSellerRequest;
use App\Http\Requests\UpdateFeaturedSellerRequest;
use App\Http\Resources\FeaturedSellerResource;
use App\Models\FeaturedSeller;
use App\Services\FileUploadService;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

class FeaturedSellerController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        $this->middleware('auth:api')->except(['index', 'show']);
        $this->middleware('admin')->except(['index', 'show']);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $featuredSellers = FeaturedSeller::orderBy('created_at', 'desc')
            ->paginate($this->perPage($request));

        return $this->successPaginated($featuredSellers, FeaturedSellerResource::class, 'Featured sellers retrieved successfully');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function create(StoreFeaturedSellerRequest $request)
    {
        $validated = $request->validated();

        if (isset($validated['image'])) {
            $validated['image'] = app(FileUploadService::class)->store($validated['image'], 'featured-sellers');
        }

        $featuredSeller = FeaturedSeller::create($validated);

        return $this->success($this->resourceArray(new FeaturedSellerResource($featuredSeller)), 'Featured Seller created successfully', 201);
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        $featuredSeller = FeaturedSeller::findOrFail($id);

        return $this->success($this->resourceArray(new FeaturedSellerResource($featuredSeller)), 'Featured seller retrieved successfully');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateFeaturedSellerRequest $request, $id)
    {
        $featuredSeller = FeaturedSeller::findOrFail($id);

        $validated = $request->validated();

        if (isset($validated['image'])) {
            app(FileUploadService::class)->delete($featuredSeller->getRawOriginal('image'));
            $validated['image'] = app(FileUploadService::class)->store($validated['image'], 'featured-sellers');
        }

        $featuredSeller->update($validated);

        return $this->success($this->resourceArray(new FeaturedSellerResource($featuredSeller)), 'Featured Seller updated successfully');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function kill($id)
    {
        $featuredSeller = FeaturedSeller::findOrFail($id);

        app(FileUploadService::class)->delete($featuredSeller->getRawOriginal('image'));
        $featuredSeller->delete();

        return $this->success(null, 'Featured seller deleted successfully');
    }
}
