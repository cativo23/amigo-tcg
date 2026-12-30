<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A row is the choice: this member counts this set by print.
        Schema::create('master_sets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('set_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'set_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('master_sets');
    }
};
