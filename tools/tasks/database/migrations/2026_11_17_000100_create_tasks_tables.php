<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Görevler (Kodmob paketi `tasks`; Kodmob\Tasks\Tasks): ekibin işleri. Durum `todo` → `doing` → (`review`: onay
 * isteniyorsa) → `done`. `approval`: bitince onay gerekir; onaylayan `approver_id` (boşsa onay yetkisi olan herkes).
 * `subject_type` / `subject_id`: görevin bağlı olduğu kayıt (içerik, talep…; isteğe bağlı). `data`: projenin ek
 * alanları (ör. harita bürosunda ada / parsel; config/project.php `task_fields`).
 *
 * Yorumlar `task_comments` (görev silinince gider). Kullanıcı silinince görev kalır, kişi alanı boşalır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->string('title', 190);
            $table->text('description')->nullable();
            $table->string('status', 20)->default('todo');
            $table->string('priority', 10)->default('normal');
            $table->string('label', 40)->default('');
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('approval')->default(false);
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->text('data')->nullable();
            $table->dateTime('due_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->index(['status', 'due_at']);
            $table->index(['assignee_id', 'status']);
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('task_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->dateTime('created_at');
            $table->index(['task_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_comments');
        Schema::dropIfExists('tasks');
    }
};
