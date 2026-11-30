<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\FileUploadService;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        $this->middleware('auth:api')->except(['index', 'show']);
        $this->middleware('admin')->except(['index', 'show']);
    }

    public function index(Request $request)
    {
        $products = Product::orderBy('created_at', 'desc')
            ->paginate($this->perPage($request));

        return $this->successPaginated($products, ProductResource::class, 'Products found');
    }

    public function store(StoreProductRequest $request)
    {
        $validated = $request->validated();

        if (isset($validated['image'])) {
            $validated['image'] = app(FileUploadService::class)->store($validated['image'], 'products');
        }

        $product = Product::create($validated);

        return $this->success($this->resourceArray(new ProductResource($product)), 'Product created successfully', 201);
    }

    public function show($id)
    {
        $product = Product::findOrFail($id);

        return $this->success($this->resourceArray(new ProductResource($product)), 'Product found');
    }

    public function update(UpdateProductRequest $request, $id)
    {
        $product = Product::findOrFail($id);

        $validated = $request->validated();

        if (isset($validated['image'])) {
            app(FileUploadService::class)->delete($product->getRawOriginal('image'));
            $validated['image'] = app(FileUploadService::class)->store($validated['image'], 'products');
        }

        $product->update($validated);

        return $this->success($this->resourceArray(new ProductResource($product)), 'Product updated successfully');
    }

    public function destroy($id)
    {
        $product = Product::findOrFail($id);

        app(FileUploadService::class)->delete($product->getRawOriginal('image'));
        $product->delete();

        return $this->success(null, 'Product deleted successfully');
    }
}
