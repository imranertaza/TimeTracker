<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('door_openings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_session_id')->nullable()->constrained()->nullOnDelete();
            // Only one staff member can claim the daily door-open bonus.
            $table->date('claimed_on')->unique();
            $table->unsignedInteger('bonus_seconds')->default(300);
            $table->string('status', 20)->default('pending');
            $table->timestamp('claimed_at');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'claimed_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('door_openings');
    }
};
