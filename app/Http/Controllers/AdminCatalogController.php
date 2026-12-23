<?php

namespace App\Http\Controllers;

use App\Models\CatalogProduct;
use App\Models\Product;
use App\Service\ReadyCatalogService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin side of the ready catalog: choose products, fix their details, hide them. */
class AdminCatalogController extends Controller
{
    public function __construct(private ReadyCatalogService $catalog)
    {
    }

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $code);
    }

    private function denyUnlessAdmin(Request $request): void
    {
        $user = $request->attributes->get('api_user');
        $roles = [strtolower((string) ($user?->role ?? '')), strtolower((string) ($user?->user_type ?? ''))];

        if (!in_array('admin', $roles, true)) {
            abort(response()->json(['status' => 'error', 'message' => 'Only admin can manage the catalog', 'errors' => null], 403));
        }
    }

    public function index(Request $request)
    {
        $this->denyUnlessAdmin($request);

        $items = CatalogProduct::with(['images.upload', 'category:id,name', 'brand:id,name'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', (int) $request->category_id))
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%' . trim((string) $request->search) . '%'))
            ->latest('id')
            ->paginate(min(100, max(1, (int) $request->get('per_page', 24))));

        return $this->success('Catalog fetched successfully', $items);
    }

    /** Which of the given products are already in the catalog, for the admin product list. */
    public function sourceIds(Request $request)
    {
        $this->denyUnlessAdmin($request);

        return $this->success('Catalog source products fetched successfully',
            CatalogProduct::whereNotNull('source_product_id')->pluck('source_product_id'));
    }

    public function addFromProducts(Request $request)
    {
        $this->denyUnlessAdmin($request);

        $validated = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:50'],
            'product_ids.*' => ['integer', 'distinct', 'exists:products,id'],
        ]);

        $existing = CatalogProduct::whereIn('source_product_id', $validated['product_ids'])->pluck('source_product_id')->all();
        $added = [];
        $noImage = [];

        foreach (Product::with(['images', 'primaryImage'])->whereIn('id', $validated['product_ids'])->whereNotIn('id', $existing)->get() as $product) {
            $item = $this->catalog->addFromProduct($product, $request->attributes->get('api_user'));

            if ($item) {
                $added[] = (int) $product->id;
            } else {
                $noImage[] = (int) $product->id;
            }
        }

        return $this->success(count($added) . ' product(s) added to the catalog', [
            'added' => $added,
            'already_in_catalog' => $existing,
            'no_image' => $noImage,
        ], $added ? 201 : 200);
    }

    public function update(Request $request, int $id)
    {
        $this->denyUnlessAdmin($request);

        $item = CatalogProduct::findOrFail($id);
        $item->update($request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'category_id' => ['sometimes', 'required', 'integer', 'exists:categories,id'],
            'brand_id' => ['sometimes', 'nullable', 'integer', 'exists:brands,id'],
            'description' => ['sometimes', 'nullable', 'string'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:20'],
            'suggested_price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'hidden'])],
        ]));

        return $this->success('Catalog item updated successfully', $item->load(['images.upload', 'category:id,name', 'brand:id,name']));
    }
}
