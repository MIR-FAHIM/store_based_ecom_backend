<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogProductImage extends Model
{
    protected $fillable = ['catalog_product_id', 'upload_id', 'sort_order'];

    protected $casts = [
        'catalog_product_id' => 'integer',
        'upload_id' => 'integer',
        'sort_order' => 'integer',
    ];

    public function upload()
    {
        return $this->belongsTo(Upload::class);
    }
}
