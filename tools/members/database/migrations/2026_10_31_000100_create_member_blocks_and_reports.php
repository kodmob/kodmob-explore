<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Üyeler arası engelleme ve şikâyet (Modules\Members\MemberBlocks, MemberReports): mesajlar ve sosyal ortak kullanır.
 * Şikâyet, şikâyet anındaki metnin kopyasını taşır (moderatör yazışmanın tamamını görmez); şikâyet eden ya da
 * şikâyet edilen silinince satır kalır, kimliği boşalır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_blocks', function (Blueprint $table) {
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('members')->cascadeOnDelete();
            $table->dateTime('created_at');
            $table->primary(['member_id', 'blocked_id']);
            $table->index('blocked_id');
        });

        Schema::create('member_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->nullable()->constrained('members')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->constrained('members')->nullOnDelete();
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
        Schema::dropIfExists('member_reports');
        Schema::dropIfExists('member_blocks');
    }
};
