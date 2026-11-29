<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Article codes read off receipts, per shop.
     *
     * Per shop, not one column on products: a real EAN (6413467282508) is the
     * same everywhere, but Lidl's weighed goods, bakery and own lines carry
     * short internal numbers (50005 bananas, 0121471 croissant) that mean
     * something only at Lidl — and one product can have several codes over
     * time (a new pack, a new size).
     */
    public function up(): void
    {
        Schema::create('product_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('code', 32);
            $table->timestamps();
            $table->unique(['code', 'shop_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_codes');
    }
};
