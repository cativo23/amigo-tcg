<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('wishlist_is_public')->default(false);
        });

        Schema::table('wishlist_items', function (Blueprint $table): void {
            // US cents; null means no target.
            $table->bigInteger('target_minor')->nullable();
        });

        DB::statement('alter table wishlist_items add constraint wishlist_items_target_positive check (target_minor > 0)');
    }

    public function down(): void
    {
        Schema::table('wishlist_items', fn (Blueprint $table) => $table->dropColumn('target_minor'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('wishlist_is_public'));
    }
};
