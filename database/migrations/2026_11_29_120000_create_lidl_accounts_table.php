<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lidl_accounts', function (Blueprint $table) {
            $table->id();
            // Login secrets, stored encrypted (see the model casts), hence text.
            $table->text('refresh_token');
            $table->text('access_token')->nullable();
            $table->timestamp('access_expires_at')->nullable();
            // The chat that logged in — where new receipts and expiry are reported.
            $table->foreignId('telegraph_chat_id')->nullable()->constrained('telegraph_chats')->nullOnDelete();
            $table->timestamp('last_ok_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lidl_accounts');
    }
};
