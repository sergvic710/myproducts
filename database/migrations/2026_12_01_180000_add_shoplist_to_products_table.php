<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which products "Time to buy" watches. Opt-in: most things on a receipt
     * are not worth a reminder, so only products ticked here are predicted.
     * A group is watched when any of its products is.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('shoplist')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['shoplist']);
            $table->dropColumn('shoplist');
        });
    }
};
