<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Shops;
use App\Models\User;
use App\Models\StoreProduct;
use App\Models\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ShopController extends Controller
{
    private const STATUSES = ['active', 'inactive', 'pending', 'suspended', 'banned'];

    private function canChangeShopStatus(Request $request): bool
    {
        return $request->attributes->get('api_user')?->user_type === 'admin';
    }

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status' => 'failed',
            'message' => $message,
            'errors' => $errors
        ], $code);
    }

    private function generateShopCode(): string
    {
        do {
            $code = (string) random_int(100000, 999999);
        } while (Shops::where('code', $code)->exists());

        return $code;
    }

    private function saveShopImageUpload(Request $request, Shops $shop, string $field): ?int
    {
        if (!$request->hasFile($field)) {
            return null;
        }

        $file = $request->file($field);
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
        $filename = now()->format('YmdHis') . '_' . Str::random(12) . '.' . $extension;
        $path = "shops/{$shop->id}/{$filename}";

        Storage::disk('public')->putFileAs("shops/{$shop->id}", $file, $filename);

        $user = $request->attributes->get('api_user');
        $upload = Upload::create([
            'file_original_name' => $file->getClientOriginalName(),
            'file_name' => $path,
            'user_id' => $user?->id,
            'seller_id' => $shop->user_id,
            'file_size' => $file->getSize(),
            'extension' => $extension,
            'type' => $file->getClientMimeType(),
            'external_link' => null,
        ]);

        return (int) $upload->id;
    }

    /**
     * POST /shops/create
     * Create shop for a user (typically vendor)
     */
    public function createShop(Request $request)
    {
        try {
            $validated = $request->validate([
                'user_id' => ['nullable', 'integer', 'exists:users,id'],

                'name' => ['nullable', 'string', 'max:255'],
                'shop_name' => ['nullable', 'string', 'max:255'],
                'slug' => ['nullable', 'string', 'max:255', 'unique:shops,slug'],
                'code' => ['nullable', 'string', 'regex:/^\\d{6}$/', 'unique:shops,code'],
                'description' => ['nullable', 'string'],

                'logo' => ['nullable', 'string', 'max:255'],
                'banner' => ['nullable', 'string', 'max:255'],

                'phone' => ['nullable', 'string', 'max:50'],
                'email' => ['nullable', 'email', 'max:255'],

                'address' => ['nullable', 'string', 'max:1000'],
                'zone' => ['nullable', 'string', 'max:100'],
                'district' => ['nullable', 'string', 'max:100'],
                'area' => ['nullable', 'string', 'max:100'],
                'lat' => ['nullable', 'numeric'],
                'lon' => ['nullable', 'numeric'],

                'status' => ['nullable', 'string', 'max:50'], // pending, active, suspended
                'product_limit' => ['nullable', 'integer', 'min:0'],
            ]);

            if (!empty($validated['code'])) {
                $validated['code'] = strtoupper(trim($validated['code']));
            }

            // Optional: enforce vendor role if user_id is provided 
            //delivery_boy, customer, seller, admin
            if (!empty($validated['user_id'])) {
                $user = User::find($validated['user_id']);
                if ($user && $user->user_type !== 'seller') {
                    $user->user_type = 'seller';
                    $user->save();
                }
            }

            // Optional: prevent multiple shops for same user (if you want one shop per vendor)
            if (!empty($validated['user_id'])) {
                $exists = Shops::where('user_id', $validated['user_id'])->exists();
                if ($exists) {
                    return $this->failed('This user already has a shop', null, 409);
                }
            }

            $shop = Shops::create([
                'user_id' => $validated['user_id'] ?? null,

                'shop_name' => $validated['shop_name'] ?? null,
                'name' => $validated['name'] ?? null,
                'slug' => $validated['slug'] ?? null,
                'code' => $validated['code'] ?? $this->generateShopCode(),
                'description' => $validated['description'] ?? null,

                'logo' => $validated['logo'] ?? null,
                'banner' => $validated['banner'] ?? null,

                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,

                'address' => $validated['address'] ?? null,
                'zone' => $validated['zone'] ?? null,
                'district' => $validated['district'] ?? null,
                'area' => $validated['area'] ?? null,
                'lat' => $validated['lat'] ?? null,
                'lon' => $validated['lon'] ?? null,

                'status' => $validated['status'] ?? 'pending',
                'product_limit' => $validated['product_limit'] ?? null,
            ]);

            return $this->success('Shop created successfully', $shop, 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /shops/list?status=&user_id=&per_page=&all=1
     */
    public function listShops(Request $request)
    {
        try {
            $query = Shops::query()
                ->withCount([
                    'reviews as total_reviews' => fn ($reviewQuery) => $reviewQuery->where('status', true),
                ])
                ->withAvg([
                    'reviews as average_review_rating' => fn ($reviewQuery) => $reviewQuery->where('status', true),
                ], 'star_count');

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('user_id')) {
                $query->where('user_id', $request->user_id);
            }

            if ($request->filled('search')) {
                $search = trim((string) $request->search);
                $query->where(function ($searchQuery) use ($search) {
                    $searchQuery->where('shop_name', 'like', '%' . $search . '%')
                        ->orWhere('name', 'like', '%' . $search . '%')
                        ->orWhere('phone', 'like', '%' . $search . '%')
                        ->orWhere('slug', 'like', '%' . $search . '%')
                        ->orWhere('code', 'like', '%' . $search . '%')
                        ->orWhere('email', 'like', '%' . $search . '%');
                });
            }

            $query->latest();

            if ($request->filled('all') && (int) $request->get('all') === 1) {
                $shops = $query->with(['logo', 'banner', 'user', 'latestSubscription.package', 'currentSubscription.package'])->get()
                    ->map(fn ($shop) => $this->attachReviewSummary($shop));

                return $this->success('Shops fetched successfully', $shops);
            }

            $perPage = (int) $request->get('per_page', 100);
            $shops = $query->with(['logo', 'banner', 'user', 'latestSubscription.package', 'currentSubscription.package'])->paginate($perPage);

            foreach ($shops as $shop) {
                $this->attachReviewSummary($shop);
            }

            return $this->success('Shops fetched successfully', $shops);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    private function attachReviewSummary(Shops $shop): Shops
    {
        $averageRating = $shop->average_review_rating;

        $shop->setAttribute('rating', [
            'average_review_rating' => $averageRating !== null ? round((float) $averageRating, 2) : 0,
            'total_reviews' => (int) ($shop->total_reviews ?? 0),
        ]);

        $storeProductCount = StoreProduct::where('store_id', $shop->id)->count();

        if ($storeProductCount > 0) {
            $totalProducts = $storeProductCount;
            $activeProducts = StoreProduct::where('store_id', $shop->id)->where('is_active', true)->count();
            $inactiveProducts = StoreProduct::where('store_id', $shop->id)->where('is_active', false)->count();
        } else {
            $productQuery = Product::where(function ($q) use ($shop) {
                $q->where('shop_id', $shop->id);
                if (!empty($shop->user_id)) {
                    $q->orWhere('user_id', $shop->user_id);
                }
            });

            $totalProducts = (clone $productQuery)->count();
            $activeProducts = (clone $productQuery)->where('published', 1)->count();
            $inactiveProducts = max(0, $totalProducts - $activeProducts);
        }

        $shop->setAttribute('products_count', [
            'total' => (int) $totalProducts,
            'active' => (int) $activeProducts,
            'inactive' => (int) $inactiveProducts,
        ]);

        // Clean up internal query attributes from JSON output
        unset($shop->total_products_count, $shop->active_products_count, $shop->inactive_products_count, $shop->product_count);

        $lastSubscription = $shop->latestSubscription ?? $shop->currentSubscription;
        $shop->setRelation('last_subscription', $lastSubscription);
        $shop->setRelation('latest_subscription', $lastSubscription);

        return $shop;
    }

    /**
     * GET /shops/{id}/product-limit-report
     */
    public function productLimitReport($id)
    {
        try {
            $shop = Shops::find($id);

            if (!$shop) {
                return $this->failed('Shop not found', null, 404);
            }

            $productLimit = $shop->product_limit;
            $totalProductAdded = Product::where('shop_id', $shop->id)->count();

            return $this->success('Shop product limit report fetched successfully', [
                'shop_id' => (int) $shop->id,
                'product_limit' => $productLimit !== null ? (int) $productLimit : null,
                'total_product_added' => (int) $totalProductAdded,
                'remaining_product_limit' => $productLimit !== null
                    ? max(0, (int) $productLimit - (int) $totalProductAdded)
                    : null,
                'can_add_more_product' => $productLimit === null || $totalProductAdded < (int) $productLimit,
            ]);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /shops/find-by-code/{code}
     */
    public function findShopByCode($code)
    {
        try {
            $shop = Shops::with('logo', 'banner', 'user')
                ->where('code', strtoupper(trim($code)))
                ->where('status', 'active')
                ->first();

            if (!$shop) {
                return $this->failed('Shop not found', null, 404);
            }

            return $this->success('Shop fetched successfully', $shop);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    /**
     * GET /public/stores/{slug}/availability
     */
    public function storefrontAvailability(string $slug)
    {
        $available = Shops::where('slug', $slug)->where('status', 'active')->exists();

        return ($available
            ? $this->success('Store is available', ['available' => true])
            : $this->failed('This store is currently unavailable', null, 404))
            ->header('Cache-Control', 'no-store');
    }

    /**
     * GET /shops/details/{id}
     */
    public function getShopDetails($id)
    {
        try {
            $shop = Shops::with('logo','banner','user')
                ->withCount([
                    'reviews as total_reviews' => fn ($reviewQuery) => $reviewQuery->where('status', true),
                ])
                ->withAvg([
                    'reviews as average_review_rating' => fn ($reviewQuery) => $reviewQuery->where('status', true),
                ], 'star_count')
                ->find($id);

            if (!$shop) {
                return $this->failed('Shop not found', null, 404);
            }

            return $this->success('Shop fetched successfully', $this->attachReviewSummary($shop));
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /shops/products/{id}
     * List products by shop owner (shop.user_id === product.user_id)
     */
    public function getShopProducts(Request $request, $id)
    {
        try {
            $shop = Shops::find($id);

            if (!$shop) {
                return $this->failed('Shop not found', null, 404);
            }

            if (empty($shop->user_id)) {
                return $this->success('Shop has no owner user', []);
            }

            $query = Product::query()
                ->with(['primaryImage', 'images', 'category', 'subCategory', 'brand'])
                ->where('user_id', $shop->user_id);

            if ($request->filled('search')) {
                $search = trim($request->search);
                $tokens = preg_split('/\s+/', $search);

                $query->where(function ($q) use ($tokens) {
                    foreach ($tokens as $token) {
                        $t = "%" . $token . "%";
                        $q->where(function ($qq) use ($t) {
                            $qq->where('name', 'like', $t)
                                ->orWhere('slug', 'like', $t)
                                ->orWhereHas('category', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                })
                                ->orWhereHas('brand', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                });
                        });
                    }
                });
            }

            if ($request->filled('all') && (int) $request->get('all') === 1) {
                $products = $query->latest()->get();
                return $this->success('Products fetched successfully', $products);
            }

            $perPage = (int) $request->get('per_page', 100);
            $products = $query->latest()->paginate($perPage);

            return $this->success('Products fetched successfully', $products);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /shops/update/{id}
     */
    public function updateShop(Request $request, $id)
    {
        try {
            $shop = Shops::find($id);

            if (!$shop) {
                return $this->failed('Shop not found', null, 404);
            }

            $validateShopImageValue = static function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                    if (!Upload::whereKey((int) $value)->exists()) {
                        $fail("The {$attribute} must reference an existing upload.");
                    }

                    return;
                }

                if (!is_string($value) || mb_strlen($value) > 255) {
                    $fail("The {$attribute} must be an upload ID or a string no longer than 255 characters.");
                }
            };

            $validated = $request->validate([
                'user_id' => ['nullable', 'integer', 'exists:users,id'],

                'name' => ['nullable', 'string', 'max:255'],
                'shop_name' => ['nullable', 'string', 'max:255'],
                'slug' => ['nullable', 'string', 'max:255', Rule::unique('shops', 'slug')->ignore($shop->id)],
                'code' => ['nullable', 'string', 'regex:/^\\d{6}$/', Rule::unique('shops', 'code')->ignore($shop->id)],
                'description' => ['nullable', 'string'],

                'logo' => $request->hasFile('logo')
                    ? ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']
                    : ['nullable', $validateShopImageValue],
                'banner' => $request->hasFile('banner')
                    ? ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']
                    : ['nullable', $validateShopImageValue],

                'phone' => ['nullable', 'string', 'max:50'],
                'email' => ['nullable', 'email', 'max:255'],

                'address' => ['nullable', 'string', 'max:1000'],
                'zone' => ['nullable', 'string', 'max:100'],
                'district' => ['nullable', 'string', 'max:100'],
                'area' => ['nullable', 'string', 'max:100'],
                'lat' => ['nullable', 'numeric'],
                'lon' => ['nullable', 'numeric'],

                'status' => ['sometimes', 'required', 'string', Rule::in(self::STATUSES)],
                'product_limit' => ['nullable', 'integer', 'min:0'],
            ]);

            if (array_key_exists('status', $validated) && !$this->canChangeShopStatus($request)) {
                if ($validated['status'] !== $shop->status) {
                    return $this->failed('Only an admin can change shop status', null, 403);
                }
                unset($validated['status']);
            }

            // Normalize shop code before update.
            if (!empty($validated['code'])) {
                $validated['code'] = strtoupper(trim($validated['code']));
            }

            // Optional: enforce vendor role if user_id is being updated
            if (array_key_exists('user_id', $validated) && !empty($validated['user_id'])) {
                $user = User::find($validated['user_id']);
                if ($user && $user->role !== 'seller') {
                    return $this->failed('Only seller users can own a shop', null, 409);
                }

                // Optional: prevent multiple shops per user
                $anotherShopExists = Shops::where('user_id', $validated['user_id'])
                    ->where('id', '!=', $shop->id)
                    ->exists();

                if ($anotherShopExists) {
                    return $this->failed('This user already has another shop', null, 409);
                }
            }

            foreach (['logo', 'banner'] as $imageField) {
                if ($request->hasFile($imageField)) {
                    $validated[$imageField] = $this->saveShopImageUpload($request, $shop, $imageField);
                }
            }

            $shop->fill($validated);
            $shop->save();

            return $this->success('Shop updated successfully', $shop);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /seller/stores/{storeId}/branding
     * The shop owner (or an admin) changes the shop's profile picture (logo)
     * and/or cover photo (banner). Send `logo` and/or `banner` as image files,
     * or `remove_logo=1` / `remove_banner=1` to clear one.
     */
    public function updateBranding(Request $request, $storeId)
    {
        try {
            $user = $request->attributes->get('api_user');
            $shop = Shops::find($storeId);

            $isAdmin = $user && in_array('admin', [
                strtolower((string) ($user->role ?? '')),
                strtolower((string) ($user->user_type ?? '')),
            ], true);

            if (!$shop || !$user || (!$isAdmin && (int) $shop->user_id !== (int) $user->id)) {
                return $this->failed('Store not found or access denied', null, 404);
            }

            $request->validate([
                'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
                'banner' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
                'remove_logo' => ['nullable', 'boolean'],
                'remove_banner' => ['nullable', 'boolean'],
            ], [
                'logo.image' => 'Profile picture must be an image.',
                'logo.max' => 'Profile picture must be smaller than 5 MB.',
                'banner.image' => 'Cover photo must be an image.',
                'banner.max' => 'Cover photo must be smaller than 5 MB.',
            ]);

            $changed = false;
            foreach (['logo', 'banner'] as $field) {
                if ($request->hasFile($field)) {
                    $shop->{$field} = $this->saveShopImageUpload($request, $shop, $field);
                    $changed = true;
                } elseif ($request->boolean('remove_' . $field)) {
                    $shop->{$field} = null;
                    $changed = true;
                }
            }

            if (!$changed) {
                return $this->failed('Choose a profile picture or cover photo to upload', [
                    'logo' => ['Send a logo or banner image.'],
                ], 422);
            }

            $shop->save();

            return $this->success('Shop photos updated successfully', $shop->fresh(['logo', 'banner']));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /shops/status/{id}
     */
    public function updateShopStatus(Request $request, $id)
    {
        try {
            if (!$this->canChangeShopStatus($request)) {
                return $this->failed('Only an admin can change shop status', null, 403);
            }

            $shop = Shops::find($id);

            if (!$shop) {
                return $this->failed('Shop not found', null, 404);
            }

            $validated = $request->validate([
                'status' => ['required', 'string', Rule::in(self::STATUSES)],
            ]);

            $shop->update(['status' => $validated['status']]);

            return $this->success('Shop status updated successfully', $shop);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * DELETE /shops/delete/{id}
     */
    public function deleteShop($id)
    {
        try {
            $shop = Shops::find($id);

            if (!$shop) {
                return $this->failed('Shop not found', null, 404);
            }

            $shop->delete();

            return $this->success('Shop deleted successfully');
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
