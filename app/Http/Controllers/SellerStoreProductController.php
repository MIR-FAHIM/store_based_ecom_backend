<?php

namespace App\Http\Controllers;

use App\Models\CatalogProduct;
use App\Models\Category;
use App\Models\Shops;
use App\Models\StoreProduct;
use App\Service\ReadyCatalogService;
use Illuminate\Http\Request;

class SellerStoreProductController extends Controller
{
    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
            'errors' => $errors,
        ], $code);
    }

    private function isAdminUser($user): bool
    {
        if (!$user) {
            return false;
        }

        $role = strtolower((string) ($user->role ?? ''));
        $userType = strtolower((string) ($user->user_type ?? ''));

        return in_array('admin', [$role, $userType], true);
    }

    private function resolveOwnedStore(Request $request, int $storeId): ?Shops
    {
        $user = $request->attributes->get('api_user');

        if (!$user) {
            return null;
        }

        $query = Shops::whereKey($storeId);

        if (!$this->isAdminUser($user)) {
            $query->where('user_id', $user->id);
        }

        return $query->first();
    }

    private function getFinalSalePrice(float $price, ?float $discount, ?string $discountType): float
    {
        if (!$discount || !$discountType) {
            return round($price, 2);
        }

        if ($discountType === 'percent') {
            return round(max(0, $price - ($price * ($discount / 100))), 2);
        }

        return round(max(0, $price - $discount), 2);
    }

    private function productDetailsRelations(): array
    {
        return [
            'images.upload',
            'primaryImage',
            'brand',
            'category',
            'subCategory',
            'averageReview',
            'shop',
            'related',
            'productAttributes.attribute',
            'productAttributes.value',
        ];
    }

    private function formatStoreProduct(StoreProduct $storeProduct): array
    {
        $product = $storeProduct->product;
        $price = (float) ($product->unit_price ?? 0);
        $discount = $product->discount !== null ? (float) $product->discount : null;
        $discountType = $product->discount_type ?? null;

        return [
            'store_product_id' => (int) $storeProduct->id,
            'id' => (int) $product->id,
            'product_id' => (int) $product->id,
            'name' => $product->name,
            'master_name' => $product->name,
            'slug' => $product->slug,
            'description' => $product->description,
            'master_description' => $product->description,
            'price' => $price,
            'unit_price' => $price,
            'sale_price' => $this->getFinalSalePrice($price, $discount, $discountType),
            'final_sale_price' => $this->getFinalSalePrice($price, $discount, $discountType),
            'discount' => $discount,
            'discount_type' => $discountType,
            'primary_image' => $product->primaryImage,
            'category_id' => $product->category_id ? (int) $product->category_id : null,
            'brand_id' => $product->brand_id ? (int) $product->brand_id : null,
            'stock' => $product->current_stock,
            'current_stock' => $product->current_stock,
            'sku' => $product->sku ?: $storeProduct->sku,
            'shop_id' => (int) ($product->shop_id ?? $storeProduct->store_id),
            'store_id' => (int) ($product->shop_id ?? $storeProduct->store_id),
            'is_active' => (bool) $storeProduct->is_active,
            'featured' => (bool) ($product->featured ?? $storeProduct->is_featured),
            'is_featured' => (bool) ($product->featured ?? $storeProduct->is_featured),
            'todays_deal' => (bool) ($product->todays_deal ?? $storeProduct->todays_deal),
            'category' => $product->category,
            'brand' => $product->brand,
            'product' => $product,
        ];
    }

    /** Ready catalog items this shop can copy into its own product list. */
    public function catalog(Request $request, int $storeId, ReadyCatalogService $catalog)
    {
        try {
            $store = $this->resolveOwnedStore($request, $storeId);

            if (!$store) {
                return $this->failed('Store not found or access denied', null, 404);
            }

            $query = CatalogProduct::with(['images.upload', 'category:id,name', 'brand:id,name'])->where('status', 'active');

            if ($request->filled('category_id')) {
                $query->where('category_id', (int) $request->category_id);
            }

            if ($request->filled('brand_id')) {
                $query->where('brand_id', (int) $request->brand_id);
            }

            if ($request->filled('search')) {
                foreach (preg_split('/\s+/', trim((string) $request->search)) as $token) {
                    $like = '%' . $token . '%';
                    $query->where(function ($q) use ($like) {
                        $q->where('name', 'like', $like)
                            ->orWhere('tags', 'like', $like)
                            ->orWhereHas('brand', fn ($brandQuery) => $brandQuery->where('name', 'like', $like))
                            ->orWhereHas('category', fn ($categoryQuery) => $categoryQuery->where('name', 'like', $like));
                    });
                }
            }

            $items = $query->orderByDesc('pick_count')->orderByDesc('id')
                ->paginate(min(100, max(1, (int) $request->get('per_page', 24))));
            $owned = $catalog->ownedCatalogIds((int) $store->id, $items->getCollection()->pluck('id'));

            $items->setCollection($items->getCollection()->map(fn ($item) => [
                'id' => (int) $item->id,
                'catalog_product_id' => (int) $item->id,
                'name' => $item->name,
                'description' => $item->description,
                'unit' => $item->unit,
                'suggested_price' => (float) $item->suggested_price,
                'image_url' => $item->images->first()?->upload?->url,
                'images' => $item->images->map(fn ($image) => $image->upload?->url)->filter()->values(),
                'category' => $item->category,
                'brand' => $item->brand,
                'already_added_to_store' => $owned->contains((int) $item->id),
            ]));

            return $this->success('Product catalog fetched successfully', $items);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /** Categories that have catalog items, and how many more products this shop may add. */
    public function catalogInfo(Request $request, int $storeId, ReadyCatalogService $catalog)
    {
        try {
            $store = $this->resolveOwnedStore($request, $storeId);

            if (!$store) {
                return $this->failed('Store not found or access denied', null, 404);
            }

            $counts = CatalogProduct::where('status', 'active')
                ->selectRaw('category_id, COUNT(*) as total')
                ->groupBy('category_id')
                ->pluck('total', 'category_id');

            $categories = Category::whereIn('id', $counts->keys())->orderBy('name')->get(['id', 'name'])
                ->map(fn ($category) => [
                    'id' => (int) $category->id,
                    'name' => $category->name,
                    'total' => (int) $counts[$category->id],
                ]);

            return $this->success('Catalog info fetched successfully', [
                'categories' => $categories,
                'total' => (int) $counts->sum(),
                // null means the shop has no limit.
                'remaining_product_limit' => $catalog->remainingLimit($store),
            ]);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /** Body: items: [{catalog_product_id, price, stock}] */
    public function addFromCatalog(Request $request, int $storeId, ReadyCatalogService $catalog)
    {
        try {
            $store = $this->resolveOwnedStore($request, $storeId);

            if (!$store) {
                return $this->failed('Store not found or access denied', null, 404);
            }

            $validated = $request->validate([
                'items' => ['required', 'array', 'min:1', 'max:100'],
                'items.*.catalog_product_id' => ['required', 'integer', 'distinct'],
                'items.*.price' => ['required', 'numeric', 'gt:0', 'max:99999999'],
                'items.*.stock' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            ], [
                'items.required' => 'Select at least one product and confirm its price.',
                'items.*.price.*' => 'Enter a price above 0 for every product.',
            ]);

            $result = $catalog->pick($store, $validated['items'], $request->attributes->get('api_user'));

            return $this->success(
                count($result['added']) . ' product(s) added to your store',
                $result + ['remaining_product_limit' => $catalog->remainingLimit($store)],
                $result['added'] ? 201 : 200
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed(collect($e->errors())->flatten()->first() ?? 'Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function index(Request $request, int $storeId)
    {
        try {
            $store = $this->resolveOwnedStore($request, $storeId);

            if (!$store) {
                return $this->failed('Store not found or access denied', null, 404);
            }

            $query = StoreProduct::with(['product.primaryImage', 'product.images.upload', 'product.category', 'product.brand'])
                ->where('store_id', $store->id);

            if ($request->filled('is_active')) {
                $query->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN));
            }

            if ($request->filled('category_id')) {
                $query->whereHas('product', fn ($productQuery) => $productQuery->where('category_id', (int) $request->category_id));
            }

            if ($request->filled('search')) {
                $tokens = preg_split('/\s+/', trim((string) $request->search));

                $query->whereHas('product', function ($productQuery) use ($tokens) {
                    foreach ($tokens as $token) {
                        $like = '%' . $token . '%';
                        $productQuery->where(function ($qq) use ($like) {
                            $qq->where('name', 'like', $like)
                                ->orWhere('slug', 'like', $like);
                        });
                    }
                });
            }

            $perPage = (int) $request->get('per_page', 24);
            $storeProducts = $query->latest()->paginate($perPage);
            $storeProducts->setCollection($storeProducts->getCollection()->map(fn ($storeProduct) => $this->formatStoreProduct($storeProduct)));

            return $this->success('Store products fetched successfully', $storeProducts);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function showStoreProductDetails(Request $request, int $storeId, int $storeProductId)
    {
        try {
            $store = $this->resolveOwnedStore($request, $storeId);

            if (!$store) {
                return $this->failed('Store not found or access denied', null, 404);
            }

            $storeProduct = StoreProduct::with([
                    'product' => fn ($productQuery) => $productQuery->with($this->productDetailsRelations()),
                ])
                ->where('store_id', $store->id)
                ->find($storeProductId);

            if (!$storeProduct || !$storeProduct->product) {
                return $this->failed('Store product not found', null, 404);
            }

            $product = $storeProduct->product;
            $productArr = $this->formatStoreProduct($storeProduct);
            $productArr['primary_image'] = $product->primaryImage;
            $productArr['images'] = $product->images;
            $productArr['average_review'] = $product->averageReview;
            $productArr['shop'] = $product->shop;
            $productArr['related'] = $product->related;
            $productArr['product_attributes'] = $product->productAttributes;
            $productArr['seo'] = $product->seo;

            return $this->success('Store product fetched successfully', $productArr);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function update(Request $request, int $storeId, int $storeProductId)
    {
        try {
            $store = $this->resolveOwnedStore($request, $storeId);

            if (!$store) {
                return $this->failed('Store not found or access denied', null, 404);
            }

            $storeProduct = StoreProduct::where('store_id', $store->id)->find($storeProductId);

            if (!$storeProduct) {
                return $this->failed('Store product not found', null, 404);
            }

            $validated = $request->validate([
                'price' => ['nullable', 'numeric', 'min:0'],
                'discount' => ['nullable', 'numeric', 'min:0'],
                'discount_type' => ['nullable', 'string', 'max:20'],
                'stock' => ['nullable', 'integer', 'min:0'],
                'sku' => ['nullable', 'string', 'max:255'],
                'title_override' => ['nullable', 'string', 'max:255'],
                'description_override' => ['nullable', 'string'],
                'is_active' => ['nullable', 'boolean'],
                'is_featured' => ['nullable', 'boolean'],
                'todays_deal' => ['nullable', 'boolean'],
            ]);

            foreach (['is_active', 'is_featured', 'todays_deal'] as $flag) {
                if (array_key_exists($flag, $validated)) {
                    $validated[$flag] = (bool) $validated[$flag];
                }
            }

            $storeProduct->fill($validated);
            $storeProduct->save();

            return $this->success('Store product updated successfully', $this->formatStoreProduct($storeProduct->load('product.primaryImage', 'product.category', 'product.brand')));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function remove(Request $request, int $storeId, int $storeProductId)
    {
        try {
            $store = $this->resolveOwnedStore($request, $storeId);

            if (!$store) {
                return $this->failed('Store not found or access denied', null, 404);
            }

            $storeProduct = StoreProduct::where('store_id', $store->id)->find($storeProductId);

            if (!$storeProduct) {
                return $this->failed('Store product not found', null, 404);
            }

            $storeProduct->is_active = false;
            $storeProduct->save();

            return $this->success('Store product removed successfully');
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
