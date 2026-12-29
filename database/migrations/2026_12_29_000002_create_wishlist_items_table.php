<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wishlist_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('card_id')->constrained()->restrictOnDelete();
            // A CardVariants key; null means any print.
            $table->string('variant', 120)->nullable();
            $table->timestamps();
        });

        // COALESCE: Postgres treats each NULL as distinct, which would let "any print" be wanted twice.
        DB::statement("create unique index wishlist_items_identity_unique on wishlist_items (user_id, card_id, coalesce(variant, ''))");
        DB::statement("alter table wishlist_items add constraint wishlist_items_variant_not_empty check (variant <> '')");
    }

    public function down(): void
    {
        Schema::dropIfExists('wishlist_items');
    }
};
