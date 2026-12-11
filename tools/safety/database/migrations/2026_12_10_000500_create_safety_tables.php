<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Engelleme ve şikâyet (Kodmob\Safety; 6.0 aşama 3g3): kişinin engelledikleri ve kişilerin şikâyetleri (şikâyet
 * anındaki metnin kopyasıyla).
 *
 * Site üyeliği paketinin engelleri ve şikâyetleri 6.0.x'te buraya kopyalanıyordu (`member_moves`); 6.1'de kopya ve
 * eski tablolar kalktı (çatının migration'ı).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('safety_blocks', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('created_at');
            $table->primary(['user_id', 'blocked_id']);
            $table->index('blocked_id');
        });

        Schema::create('safety_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject_type', 30);
            $table->unsignedBigInteger('subject_id');
            $table->string('reason', 20);
            $table->string('note', 500)->default('');
            $table->text('excerpt');
            $table->string('status', 12)->default('open');
            $table->string('action', 20)->default('');
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('created_at');
            $table->index(['status', 'id']);
            $table->index(['subject_type', 'subject_id']);
            $table->index(['reporter_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('safety_reports');
        Schema::dropIfExists('safety_blocks');
    }
};
