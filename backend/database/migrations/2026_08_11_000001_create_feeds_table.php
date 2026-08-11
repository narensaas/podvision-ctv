<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A feed is one third-party source of content.
 *
 * Nothing here describes the *shape* of that source. The shape lives in
 * content_mappings, one row per canonical field, so adding a provider is an
 * INSERT and never a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feeds', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();

            // How we fetch it.
            $table->text('source_url');
            $table->enum('format', ['json', 'xml'])->comment('parser family; rss/mrss/atom are all xml');
            $table->string('http_method', 8)->default('GET');
            $table->json('http_headers')->nullable();
            $table->json('auth')->nullable()->comment('{driver: none|bearer|basic|query, ...} secrets encrypted at rest');

            // Where the repeating item lives inside the payload.
            // JSON:  $.data.items[*]      XML:  //channel/item
            $table->string('items_path');

            // XML only. Prefix => URI, so //media:content resolves on an MRSS feed
            // instead of silently matching nothing.
            $table->json('namespaces')->nullable();

            // Which mapped field identifies an item across syncs. Used for upsert.
            $table->string('external_id_field')->default('external_id');

            // Scheduling and health.
            $table->string('refresh_cron')->default('0 * * * *');
            $table->enum('status', ['draft', 'active', 'paused', 'failing'])->default('draft');
            $table->timestamp('last_synced_at')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->text('last_error')->nullable();

            // Cached sample of the last fetch. Powers the mapping UI's field tree
            // without re-hitting the provider every time an admin opens the screen.
            $table->longText('sample_payload')->nullable();
            $table->timestamp('sample_captured_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'last_synced_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feeds');
    }
};
