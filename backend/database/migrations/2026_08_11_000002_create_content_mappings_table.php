<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per canonical field, per feed. This table IS the normalization layer.
 *
 * Provider A sends  {"show": {"name": "..."}}      -> source_expression $.show.name
 * Provider B sends  <item><title>...</title>       -> source_expression title
 * Both land in contents.title. No PHP changes between the two.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('feed_id')->constrained()->cascadeOnDelete();

            // Canonical target. Validated against Content::CANONICAL_FIELDS at write
            // time so a typo can't create a silently dead mapping.
            $table->string('target_field');

            // JSONPath subset for json feeds, relative XPath for xml feeds.
            $table->string('source_expression')->nullable();

            // Tried in order when source_expression misses. MRSS in the wild is
            // inconsistent enough that this is not optional.
            $table->json('fallback_expressions')->nullable();

            // Value used when everything above misses.
            $table->text('default_value')->nullable();

            // Named transformer + args, resolved through TransformerRegistry.
            // e.g. duration.iso8601, date.parse, enum.map with {"Comedy":"comedy"}
            $table->string('transformer')->nullable();
            $table->json('transformer_args')->nullable();

            $table->boolean('is_required')->default(false)
                ->comment('a miss rejects the item into the quarantine log rather than saving a half record');

            $table->timestamps();

            $table->unique(['feed_id', 'target_field']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_mappings');
    }
};
