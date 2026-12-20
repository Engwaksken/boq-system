<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Site notes and follow-ups recorded on the phone, often offline:
 * - client_reference lets the app send the same one again (after a lost
 *   response) without creating a duplicate;
 * - photos attached to a project comment (a site note).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('follow_ups', function (Blueprint $table) {
            $table->string('client_reference', 64)->nullable()->after('status');
            $table->unique(['created_by', 'client_reference']);
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->string('client_reference', 64)->nullable()->after('mentions');
            $table->unique(['user_id', 'client_reference']);
        });

        Schema::create('comment_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('original_filename');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('file_size');
            $table->string('storage_path');
            $table->string('storage_disk', 50);
            $table->char('sha256', 64);
            $table->timestamps();
            $table->index(['comment_id', 'sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_photos');

        Schema::table('comments', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'client_reference']);
            $table->dropColumn('client_reference');
        });

        Schema::table('follow_ups', function (Blueprint $table) {
            $table->dropUnique(['created_by', 'client_reference']);
            $table->dropColumn('client_reference');
        });
    }
};
