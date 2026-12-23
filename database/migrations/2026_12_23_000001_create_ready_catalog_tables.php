<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ready catalog: products chosen by the admin that shops can copy into their own list.
 * No foreign keys on purpose: some production id columns are INT, others BIGINT.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('catalog_products')) {
            Schema::create('catalog_products', function (Blueprint $table) {
                $table->id();
                // The product it was made from. Only used to avoid adding the same one twice.
                $table->unsignedBigInteger('source_product_id')->nullable()->unique();
                $table->unsignedBigInteger('source_shop_id')->nullable()->index();
                $table->string('name', 200)->index();
                $table->unsignedBigInteger('category_id')->index();
                $table->unsignedBigInteger('brand_id')->nullable()->index();
                $table->longText('description')->nullable();
                $table->string('tags', 500)->nullable();
                $table->string('unit', 20)->nullable();
                $table->decimal('weight', 10, 2)->default(0);
                $table->string('barcode')->nullable();
                $table->decimal('suggested_price', 20, 2)->default(0);
                $table->string('status', 20)->default('active')->index();
                $table->unsignedInteger('pick_count')->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('catalog_product_images')) {
            Schema::create('catalog_product_images', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('catalog_product_id')->index();
                $table->unsignedBigInteger('upload_id')->index();
                $table->integer('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('catalog_picks')) {
            Schema::create('catalog_picks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->unsignedBigInteger('catalog_product_id')->index();
                // The shop's own copy.
                $table->unsignedBigInteger('product_id')->index();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->decimal('charge', 10, 2)->default(0);
                $table->timestamps();
                $table->unique(['store_id', 'catalog_product_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_picks');
        Schema::dropIfExists('catalog_product_images');
        Schema::dropIfExists('catalog_products');
    }
};
