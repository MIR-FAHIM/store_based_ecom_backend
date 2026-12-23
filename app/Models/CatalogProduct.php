<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogProduct extends Model
{
    protected $fillable = [
        'source_product_id',
        'source_shop_id',
        'name',
        'category_id',
        'brand_id',
        'description',
        'tags',
        'unit',
        'weight',
        'barcode',
        'suggested_price',
        'status',
        'pick_count',
        'created_by',
    ];

    protected $casts = [
        'source_product_id' => 'integer',
        'source_shop_id' => 'integer',
        'category_id' => 'integer',
        'brand_id' => 'integer',
        'weight' => 'float',
        'suggested_price' => 'float',
        'pick_count' => 'integer',
    ];

    public function images()
    {
        return $this->hasMany(CatalogProductImage::class)->orderBy('sort_order')->orderBy('id');
    }

    public function picks()
    {
        return $this->hasMany(CatalogPick::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }
}
