<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How the identity matcher matched a link it made. Null for every other method.
 * A nullable column with no default: metadata only, no rewrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        Schema::table('card_tcgplayer_links', fn (Blueprint $table) => $table->jsonb('evidence')->nullable());
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        Schema::table('card_tcgplayer_links', fn (Blueprint $table) => $table->dropColumn('evidence'));
    }
};
