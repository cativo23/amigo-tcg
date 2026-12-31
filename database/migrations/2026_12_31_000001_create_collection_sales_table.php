<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copies that left a collection by sale or trade. The copy's identity is
 * copied into the record, because its collection_items row is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // One per opened form, so a resent request records nothing twice.
            $table->uuid('submission_id');
            $table->foreignId('collection_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('card_id')->constrained()->restrictOnDelete();
            $table->string('card_tcgdex_id');
            $table->string('variant')->nullable();
            $table->string('condition');
            $table->string('grade_company')->nullable();
            $table->string('grade_value')->nullable();
            $table->unsignedInteger('quantity');
            $table->string('kind', 8);
            // Per copy, in USD cents; null means no price was given.
            $table->bigInteger('price_minor')->nullable();
            $table->date('occurred_on');
            $table->string('counterparty', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'occurred_on', 'id']);
            $table->unique(['user_id', 'submission_id']);
        });

        DB::statement("ALTER TABLE collection_sales ADD CONSTRAINT collection_sales_kind_check CHECK (kind IN ('sold', 'traded'))");
        DB::statement('ALTER TABLE collection_sales ADD CONSTRAINT collection_sales_quantity_check CHECK (quantity >= 1)');
        DB::statement('ALTER TABLE collection_sales ADD CONSTRAINT collection_sales_price_check CHECK (price_minor >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_sales');
    }
};
