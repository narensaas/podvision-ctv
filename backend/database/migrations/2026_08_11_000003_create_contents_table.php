<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The canonical schema. Every feed, however it is shaped, ends up here.
 *
 * Downstream (web, Roku, tvOS, Fire TV, Android TV) only ever reads this table,
 * so no client app ever learns that a provider exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contents', function (Blueprint $table) {
            $table->id();

            // Null for content uploaded directly to Bunny by the Podvision team.
            $table->foreignId('feed_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('podcaster_id')->nullable()->constrained()->nullOnDelete();

            // The provider's own id for this item. Together with feed_id this is
            // what makes re-syncing an update instead of a duplicate.
            $table->string('external_id')->nullable();

            $table->string('title');
            $table->text('description')->nullable();
            $table->text('thumbnail_url')->nullable();
            $table->text('stream_url')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('category')->nullable();
            $table->string('content_rating', 16)->nullable()->comment('TV-G .. TV-MA, required by the store review');
            $table->timestamp('published_at')->nullable();
            $table->json('captions')->nullable()->comment('[{lang, label, url, format}] sidecar srt/vtt');

            // Freemium gate. Read by the entitlement check before a token is minted.
            $table->boolean('is_premium')->default(false);

            $table->enum('status', ['pending', 'published', 'quarantined', 'archived'])->default('pending');

            // Hash of the normalized payload. If it has not changed we skip the
            // write entirely, which is what keeps an hourly sync of 40k items
            // from rewriting the whole table every hour.
            $table->char('content_hash', 40)->nullable();

            // Kept for support. When a mapping is wrong, this is the only way to
            // see what the provider actually sent without refetching.
            $table->json('raw_payload')->nullable();

            $table->timestamps();

            $table->unique(['feed_id', 'external_id']);
            $table->index(['status', 'published_at']);
            $table->index(['category', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contents');
    }
};
