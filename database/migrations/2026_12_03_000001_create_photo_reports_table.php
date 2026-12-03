<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reports about a member's uploaded photo, sent from the public card page.
 * A report goes with its copy (and so with the owner's account). The
 * reporter's account is only linked, never required, and no IP address is
 * kept: the per-address limits live in the cache for an hour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photo_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_item_id')->constrained()->cascadeOnDelete();
            $table->string('photo_path');
            $table->string('reason', 20);
            $table->text('note')->nullable();
            $table->string('reporter_email')->nullable();
            $table->foreignId('reporter_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable()->index();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution', 20)->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->index(['collection_item_id', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('photo_reports');
    }
};
