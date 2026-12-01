<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Decks and their cards. Additive: nothing existing is touched.
 *
 * A deck card is a printing key (official set code + collector number), not
 * a foreign key into the catalogue: decks use their own Standard index and
 * stay independent of the collection. Player details used on the print
 * sheet are never stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('decks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The browser-generated id, and the deck's key in its URL.
            $table->string('client_id', 64)->unique();
            $table->string('name', 60);
            $table->string('format', 32)->default('standard');
            $table->string('visibility', 16)->default('private');
            $table->timestamps();

            $table->index('user_id');
        });

        // Url-safe only, which also rules out "index.json" (the /decks/index.json route).
        DB::statement("ALTER TABLE decks ADD CONSTRAINT decks_client_id_url_safe CHECK (client_id ~ '^[A-Za-z0-9_-]{1,64}$')");

        Schema::create('deck_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deck_id')->constrained()->cascadeOnDelete();
            $table->string('set_code', 16);
            $table->string('number', 16);
            $table->unsignedSmallInteger('quantity');
            $table->timestamps();

            $table->unique(['deck_id', 'set_code', 'number']);
        });

        DB::statement('ALTER TABLE deck_cards ADD CONSTRAINT deck_cards_quantity_range CHECK (quantity BETWEEN 1 AND 60)');
    }

    public function down(): void
    {
        Schema::dropIfExists('deck_cards');
        Schema::dropIfExists('decks');
    }
};
