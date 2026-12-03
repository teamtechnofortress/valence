<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Products master data (spec Section 9): Categories, Brands, Products (+ Color/Size
 * variants and crate/pack/unit bulk price tiers) and Services.
 * Money is integer kobo; stock is decimal (fractional stock is supported).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type')->default('product'); // product | service
            $table->timestamps();
            $table->unique(['business_id', 'name', 'type']);
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('sku');
            $table->string('barcode')->nullable();
            $table->text('description')->nullable();
            $table->string('unit')->default('Piece');       // Piece, Pack, Carton, Crate, kg…
            $table->bigInteger('cost')->default(0);          // kobo (min across variants when variant product)
            $table->bigInteger('selling_price')->default(0); // kobo (min across variants when variant product)
            $table->decimal('stock', 15, 3)->default(0);     // fractional stock supported
            $table->decimal('min_stock_level', 15, 3)->default(0);
            $table->boolean('allow_bulk_sale')->default(false);
            $table->date('expiry_date')->nullable();
            $table->string('image_url')->nullable();
            $table->string('status')->default('active');     // active | inactive
            $table->boolean('has_variants')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['business_id', 'sku']);
            $table->index(['business_id', 'status']);
            $table->index('barcode');
        });

        // Color / Size variants (spec Section 9: CSV same-name rows merge into one product).
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('color')->nullable();
            $table->string('size')->nullable();
            $table->string('sku');
            $table->string('barcode')->nullable();
            $table->bigInteger('cost')->default(0);
            $table->bigInteger('selling_price')->default(0);
            $table->decimal('stock', 15, 3)->default(0);
            $table->string('image_url')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'sku']);
            $table->index('barcode');
        });

        // Bulk price tiers — sell by crate / pack / carton without breaking into singles.
        Schema::create('product_bulk_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('bulk_unit');                 // Crate, Pack, Carton…
            $table->unsignedInteger('units_per_bulk');   // base units contained in one bulk
            $table->bigInteger('price');                 // kobo, price for one bulk unit
            $table->timestamps();
        });

        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->bigInteger('price')->default(0);     // kobo
            $table->string('status')->default('active'); // active | inactive
            $table->timestamps();
            $table->softDeletes();
            $table->index(['business_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['services', 'product_bulk_prices', 'product_variants', 'products', 'brands', 'categories'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
