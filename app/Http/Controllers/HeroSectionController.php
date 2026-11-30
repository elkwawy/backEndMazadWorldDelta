<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreHeroSectionRequest;
use App\Http\Requests\UpdateHeroSectionRequest;
use App\Http\Resources\HeroSectionResource;
use App\Models\hero_sections;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

class HeroSectionController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        // Phase 0: reading the hero section (index) stays public site content.
        // Creating/updating/deleting are admin-only.
        $this->middleware('auth:api')->except(['index']);
        $this->middleware('admin')->except(['index']);
    }

    public function create(StoreHeroSectionRequest $request)
    {
        $heroSection = hero_sections::create($request->validated());

        return $this->success($this->resourceArray(new HeroSectionResource($heroSection)), 'Hero section created successfully', 201);
    }

    public function index(Request $request)
    {
        return $this->successPaginated(
            hero_sections::orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            HeroSectionResource::class,
            'Hero sections retrieved successfully'
        );
    }

    public function update(UpdateHeroSectionRequest $request, $id)
    {
        $heroSection = hero_sections::findOrFail($id);
        $heroSection->update($request->validated());

        return $this->success($this->resourceArray(new HeroSectionResource($heroSection)), 'Hero section updated successfully');
    }

    /**
     * Round 2 fix 1: the hero section could never be deleted - the
     * controller had create/index/update but NO destroy, and no
     * delete route existed (the dashboard even noted that). Once
     * deleted, a new hero can be created again via create().
     */
    public function destroy($id)
    {
        $heroSection = hero_sections::findOrFail($id);
        $heroSection->delete();

        return $this->success(null, 'Hero section deleted successfully');
    }
}
