<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a product *is*, across shops and spellings: "BANAANI" at Lidl,
     * "Banaani Chiquita" at Prisma and "Luomubanaani" are all Bananas.
     *
     * The shopping list predicts per group, so buying any of them counts.
     * Optional: a product without a group is predicted on its own, as before.
     *
     * `grouped_at` says the product has been looked at — by the model or by a
     * person — so "no group" is remembered as a decision and not asked again.
     */
    public function up(): void
    {
        Schema::create('product_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('product_group_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('grouped_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_group_id');
            $table->dropColumn('grouped_at');
        });

        Schema::dropIfExists('product_groups');
    }
};
