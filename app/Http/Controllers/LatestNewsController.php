<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreLatestNewsRequest;
use App\Http\Requests\UpdateLatestNewsRequest;
use App\Http\Resources\LatestNewsResource;
use App\Models\LatestNews;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

class LatestNewsController extends Controller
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
        $latestNews = LatestNews::orderBy('created_at', 'desc')
            ->paginate($this->perPage($request));

        return $this->successPaginated($latestNews, LatestNewsResource::class, 'Latest News retrieved successfully');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreLatestNewsRequest $request)
    {
        $latestNews = LatestNews::create($request->validated());

        return $this->success($this->resourceArray(new LatestNewsResource($latestNews)), 'Latest News created successfully', 201);
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        $latestNews = LatestNews::findOrFail($id);

        return $this->success($this->resourceArray(new LatestNewsResource($latestNews)), 'Latest News retrieved successfully');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateLatestNewsRequest $request, $id)
    {
        $latestNews = LatestNews::findOrFail($id);

        $latestNews->update($request->validated());

        return $this->success($this->resourceArray(new LatestNewsResource($latestNews)), 'Latest News updated successfully');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function kill($id)
    {
        $latestNews = LatestNews::findOrFail($id);
        $latestNews->delete();

        return $this->success(null, 'Latest News deleted successfully');
    }
}
