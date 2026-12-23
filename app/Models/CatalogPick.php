<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogPick extends Model
{
    protected $fillable = ['store_id', 'catalog_product_id', 'product_id', 'user_id', 'charge'];

    protected $casts = [
        'store_id' => 'integer',
        'catalog_product_id' => 'integer',
        'product_id' => 'integer',
        'charge' => 'float',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
