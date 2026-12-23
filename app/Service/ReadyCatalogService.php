<?php

namespace App\Service;

use App\Models\CatalogPick;
use App\Models\CatalogProduct;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Shops;
use App\Models\StoreCategory;
use App\Models\StoreProduct;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ready catalog. The admin puts products in, shops copy them out.
 * Both steps copy, so a shop's price, stock and edits never touch anyone else's product.
 */
class ReadyCatalogService
{
    /** Copies a shop's product into the catalog. Returns null when it has no usable image. */
    public function addFromProduct(Product $product, ?User $admin): ?CatalogProduct
    {
        $product->loadMissing(['images', 'primaryImage']);

        $uploads = collect([$product->primaryImage])
            ->merge(Upload::whereIn('id', $product->images->pluck('image')->filter(fn ($id) => ctype_digit((string) $id)))->get())
            ->filter()
            ->unique('id')
            ->values();

        $copies = [];

        try {
            return DB::transaction(function () use ($product, $admin, $uploads, &$copies) {
                $copies = $uploads->map(fn (Upload $upload) => $this->copyUpload($upload, $admin))->filter()->values()->all();

                if (empty($copies)) {
                    return null;
                }

                $item = CatalogProduct::create([
                    'source_product_id' => $product->id,
                    'source_shop_id' => $product->shop_id,
                    'name' => $product->name,
                    'category_id' => $product->category_id,
                    'brand_id' => $product->brand_id,
                    'description' => $product->description,
                    'tags' => $product->tags,
                    'unit' => $product->unit,
                    'weight' => $product->weight ?? 0,
                    'barcode' => $product->barcode,
                    'suggested_price' => $product->unit_price ?? 0,
                    'status' => 'active',
                    'created_by' => $admin?->id,
                ]);

                foreach ($copies as $order => $copy) {
                    $item->images()->create(['upload_id' => $copy->id, 'sort_order' => $order]);
                }

                return $item;
            });
        } catch (\Throwable $e) {
            // The rows are rolled back, so the files they pointed to must go too.
            foreach ($copies as $copy) {
                if ($copy->file_name) {
                    Storage::disk('public')->delete($copy->file_name);
                }
            }

            throw $e;
        }
    }

    /** The catalog keeps its own file: the seller may later delete theirs. */
    private function copyUpload(Upload $upload, ?User $admin): ?Upload
    {
        $data = [
            'file_original_name' => $upload->file_original_name,
            'user_id' => $admin?->id,
            'seller_id' => null,
            'file_size' => $upload->file_size,
            'extension' => $upload->extension,
            'type' => $upload->type,
        ];

        if ($upload->external_link) {
            return Upload::create($data + ['external_link' => $upload->external_link]);
        }

        $disk = Storage::disk('public');

        if (!$upload->file_name || !$disk->exists($upload->file_name)) {
            return null;
        }

        $path = 'catalog/' . Str::uuid() . '.' . ($upload->extension ?: 'jpg');

        if (!$disk->copy($upload->file_name, $path)) {
            return null;
        }

        return Upload::create($data + ['file_name' => $path]);
    }

    /** Catalog ids this shop already has: picked before, or made from its own product. */
    public function ownedCatalogIds(int $storeId, Collection $catalogIds): Collection
    {
        $picked = CatalogPick::where('store_id', $storeId)
            ->whereIn('catalog_product_id', $catalogIds)
            ->whereHas('product')
            ->pluck('catalog_product_id');

        $own = CatalogProduct::whereIn('id', $catalogIds)
            ->where('source_shop_id', $storeId)
            ->whereIn('source_product_id', Product::where('shop_id', $storeId)->select('id'))
            ->pluck('id');

        return $picked->merge($own)->map(fn ($id) => (int) $id)->unique()->values();
    }

    /**
     * Copies catalog items into the shop with the prices the shop confirmed.
     *
     * @param  array<int, array{catalog_product_id:int, price:float|int|string, stock:int|null}>  $items
     * @return array{added: array, skipped: array}
     */
    public function pick(Shops $store, array $items, ?User $user): array
    {
        return DB::transaction(function () use ($store, $items, $user) {
            // Two taps at once must not add the same item twice or pass the limit.
            $store = Shops::whereKey($store->id)->lockForUpdate()->firstOrFail();

            $ids = collect($items)->pluck('catalog_product_id')->map(fn ($id) => (int) $id);
            $catalog = CatalogProduct::with('images')->whereIn('id', $ids)->where('status', 'active')->get()->keyBy('id');
            $owned = $this->ownedCatalogIds((int) $store->id, $ids);

            $added = [];
            $skipped = [];
            $toAdd = [];

            foreach ($items as $item) {
                $id = (int) $item['catalog_product_id'];

                if (!$catalog->has($id)) {
                    $skipped[] = ['catalog_product_id' => $id, 'reason' => 'not_available'];
                } elseif ($owned->contains($id)) {
                    $skipped[] = ['catalog_product_id' => $id, 'reason' => 'already_added'];
                } else {
                    $toAdd[] = $item;
                }
            }

            $this->ensureWithinLimit($store, count($toAdd));
            $this->activateCategories($store, collect($toAdd)->map(fn ($item) => $catalog[(int) $item['catalog_product_id']]->category_id));

            foreach ($toAdd as $item) {
                $catalogItem = $catalog[(int) $item['catalog_product_id']];
                $product = $this->copyToStore($catalogItem, $store, (float) $item['price'], (int) ($item['stock'] ?? 0));

                CatalogPick::updateOrCreate(
                    ['store_id' => $store->id, 'catalog_product_id' => $catalogItem->id],
                    ['product_id' => $product->id, 'user_id' => $user?->id]
                );
                $catalogItem->increment('pick_count');

                $added[] = [
                    'catalog_product_id' => (int) $catalogItem->id,
                    'product_id' => (int) $product->id,
                    'name' => $product->name,
                    'price' => (float) $product->unit_price,
                ];
            }

            return ['added' => $added, 'skipped' => $skipped];
        });
    }

    public function remainingLimit(Shops $store): ?int
    {
        if ($store->product_limit === null) {
            return null;
        }

        return max(0, (int) $store->product_limit - Product::where('shop_id', $store->id)->count());
    }

    private function ensureWithinLimit(Shops $store, int $count): void
    {
        $remaining = $this->remainingLimit($store);

        if ($remaining !== null && $count > $remaining) {
            throw ValidationException::withMessages([
                'items' => ["Your package allows {$remaining} more products, but you selected {$count}."],
            ]);
        }
    }

    /** The shop only shows products from its active categories, so picks must switch theirs on. */
    private function activateCategories(Shops $store, Collection $categoryIds): void
    {
        $categoryIds = $categoryIds->filter()->unique();

        if ($categoryIds->isEmpty()) {
            return;
        }

        // No active category means "show everything". Turning on just one would hide the
        // shop's other products, so keep their categories on as well.
        if (!StoreCategory::where('store_id', $store->id)->where('is_active', true)->exists()) {
            $existing = Product::whereIn('id', StoreProduct::where('store_id', $store->id)->where('is_active', true)->select('product_id'))
                ->distinct()
                ->pluck('category_id');
            $categoryIds = $categoryIds->merge($existing)->filter()->unique();
        }

        foreach ($categoryIds as $categoryId) {
            StoreCategory::updateOrCreate(
                ['store_id' => $store->id, 'category_id' => $categoryId],
                ['is_active' => true]
            );
        }
    }

    private function copyToStore(CatalogProduct $item, Shops $store, float $price, int $stock): Product
    {
        $uploadIds = $item->images->pluck('upload_id')->all();

        $product = Product::create([
            'name' => $item->name,
            'added_by' => 'seller',
            'user_id' => $store->user_id,
            'shop_id' => $store->id,
            'category_id' => $item->category_id,
            'brand_id' => $item->brand_id,
            'photos' => $uploadIds ? implode(',', $uploadIds) : null,
            'thumbnail_img' => $uploadIds[0] ?? null,
            'description' => $item->description,
            'tags' => $item->tags,
            'unit_price' => $price,
            'purchase_price' => 0,
            'attributes' => '[]',
            'published' => 1,
            'approved' => 1,
            'cash_on_delivery' => 1,
            'current_stock' => $stock,
            'unit' => $item->unit,
            'weight' => $item->weight ?? 0,
            'min_qty' => 1,
            'shipping_type' => 'flat_rate',
            'barcode' => $item->barcode,
            'slug' => $this->uniqueSlug($item->name),
            'frequently_brought_selection_type' => 'product',
        ]);

        $sku = 'p' . $product->id . 'v' . $store->id;

        if (Schema::hasColumn('products', 'sku')) {
            $product->sku = $sku;
            $product->save();
        }

        foreach ($uploadIds as $order => $uploadId) {
            ProductImage::create([
                'product_id' => $product->id,
                'image' => $uploadId,
                'sort_order' => $order,
                'is_primary' => $order === 0,
                'status' => 'active',
            ]);
        }

        StoreProduct::updateOrCreate(
            ['store_id' => $store->id, 'product_id' => $product->id],
            ['price' => $price, 'stock' => $stock, 'sku' => $sku, 'is_active' => true]
        );

        return $product;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'product', 240, '');

        do {
            $slug = $base . '-' . Str::lower(Str::random(6));
        } while (Product::where('slug', $slug)->exists());

        return $slug;
    }
}
