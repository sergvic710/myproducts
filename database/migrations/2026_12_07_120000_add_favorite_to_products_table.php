<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Favorite products: the ones whose prices you want at hand in a shop.
     * The bot's /fav lists them with the last price in each shop. Separate
     * from `shoplist` (Time to buy) — wanting to know a price and wanting a
     * reminder are different things.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('favorite')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['favorite']);
            $table->dropColumn('favorite');
        });
    }
};
