<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Planlı işler (Görevler 3.2; Kodmob\Tasks\Planner): görev bir modülün planlanabilir işini taşır (Kodmob 1.1,
 * Core\Planning). `action` işin anahtarı (ör. `sosyal-studyo.share`), `action_params` ayarları (JSON), `repeat` tekrarı
 * ('' | daily | every:N | weekly:1,3,5). Çalışma: `run_status` planned → running → done | failed, `next_run_at`
 * sıradaki deneme (ilk: teslim zamanı), `action_state` uzun işin durumu, `run_attempts` deneme sayısı.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('action', 80)->nullable();
            $table->text('action_params')->nullable();
            $table->string('recurrence', 40)->default('');
            $table->string('run_status', 16)->default('');
            $table->string('run_message', 500)->default('');
            $table->text('action_state')->nullable();
            $table->unsignedSmallInteger('run_attempts')->default(0);
            $table->dateTime('next_run_at')->nullable();
            $table->index(['run_status', 'next_run_at']);
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropIndex(['run_status', 'next_run_at']);
            $table->dropColumn(['action', 'action_params', 'recurrence', 'run_status', 'run_message', 'action_state', 'run_attempts', 'next_run_at']);
        });
    }
};
