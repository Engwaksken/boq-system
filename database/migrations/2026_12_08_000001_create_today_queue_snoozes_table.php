<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A user's choice to hide one kind of entry from their dashboard Today queue:
 * deferred until a date, or dismissed with a reason until its count grows past
 * the count they dismissed. Per user, so it never hides work from anyone else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('today_queue_snoozes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('entry_key', 40);
            $table->string('action', 10); // dismiss | defer
            $table->string('reason', 500)->nullable();
            $table->unsignedInteger('count_at_snooze')->default(0);
            $table->timestamp('until')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'entry_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('today_queue_snoozes');
    }
};
