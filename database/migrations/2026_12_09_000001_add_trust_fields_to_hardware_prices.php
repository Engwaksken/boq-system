<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trusted prices (roadmap 02): a material code, how long a quote is valid,
 * whether tax is included, delivery terms, and whether a person has checked an
 * AI-collected price. Existing prices are treated as already reviewed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hardware_prices', function (Blueprint $table) {
            $table->string('material_code', 50)->nullable()->after('item_name');
            $table->date('valid_until')->nullable()->after('fetched_at');
            $table->boolean('tax_inclusive')->nullable()->after('currency');
            $table->string('delivery_terms', 191)->nullable()->after('tax_inclusive');
            $table->string('review_status', 10)->default('verified')->after('is_active'); // verified | pending
            $table->foreignId('reviewed_by')->nullable()->after('review_status')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');

            $table->index('material_code');
            $table->index(['review_status', 'is_active']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('price_changes_seen_at')->nullable();
        });

        Schema::create('recent_price_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('hardware_price_id')->constrained()->cascadeOnDelete();
            $table->timestamp('viewed_at');

            $table->unique(['user_id', 'hardware_price_id']);
            $table->index(['user_id', 'viewed_at']);
        });

        Schema::create('saved_comparisons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->json('hardware_price_ids');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_comparisons');
        Schema::dropIfExists('recent_price_views');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('price_changes_seen_at');
        });

        Schema::table('hardware_prices', function (Blueprint $table) {
            $table->dropIndex(['review_status', 'is_active']);
            $table->dropIndex(['material_code']);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['material_code', 'valid_until', 'tax_inclusive', 'delivery_terms', 'review_status', 'reviewed_at']);
        });
    }
};
