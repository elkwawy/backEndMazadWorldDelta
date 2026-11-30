<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCategoryRequest;
use App\Http\Requests\UpdateCategoryRequest;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use App\Services\FileUploadService;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

/**
 * Medium fixes (M8): every upload / delete in this controller now
 * goes through FileUploadService - the old code called
 * $file->store() directly and deleted with Storage::disk('public')
 * without the service's null guard. The update flow is also
 * reordered (store new FIRST, then DB update, then delete old)
 * and the create flow cleans up its upload when the DB insert
 * fails - see the methods.
 */
class CategoryController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        $this->middleware('auth:api')->except(['index', 'showSingleCategory']);
        $this->middleware('admin')->except(['index', 'showSingleCategory']);
    }

    public function index(Request $request)
    {
        $categories = Category::orderBy('created_at', 'desc')
            ->paginate($this->perPage($request));

        return $this->successPaginated($categories, CategoryResource::class, 'Categories found');
    }

    public function showSingleCategory($id)
    {
        $category = Category::findOrFail($id);

        return $this->success($this->resourceArray(new CategoryResource($category)), 'Category found');
    }

    public function create(StoreCategoryRequest $request)
    {
        $validated = $request->validated();

        $path = app(FileUploadService::class)->store($validated['photo'], 'categories');

        try {
            $category = Category::create([
                'name' => $validated['name'],
                'photo' => $path,
            ]);
        } catch (\Throwable $e) {
            app(FileUploadService::class)->delete($path);

            throw $e;
        }

        return $this->success($this->resourceArray(new CategoryResource($category)), 'Category created successfully', 201);
    }

    public function update(UpdateCategoryRequest $request, $id)
    {
        $category = Category::findOrFail($id);

        $validated = $request->validated();

        // Store new FIRST, then save, then delete old (M8 - see the
        // class docblock). The old code deleted the old photo
        // before storing the new one.
        $newPath = null;
        $oldPath = null;

        if (isset($validated['photo'])) {
            $oldPath = $category->getRawOriginal('photo');
            $newPath = app(FileUploadService::class)->store($validated['photo'], 'categories');
            $category->photo = $newPath;
        }

        if (isset($validated['name'])) {
            $category->name = $validated['name'];
        }

        try {
            $category->save();
        } catch (\Throwable $e) {
            if ($newPath !== null) {
                app(FileUploadService::class)->delete($newPath);
            }

            throw $e;
        }

        if ($newPath !== null) {
            app(FileUploadService::class)->delete($oldPath);
        }

        return $this->success($this->resourceArray(new CategoryResource($category)), 'Category updated successfully');
    }

    public function kill($id)
    {
        $category = Category::findOrFail($id);

        app(FileUploadService::class)->delete($category->getRawOriginal('photo'));
        $category->delete();

        return $this->success(null, 'Category deleted successfully');
    }
}
