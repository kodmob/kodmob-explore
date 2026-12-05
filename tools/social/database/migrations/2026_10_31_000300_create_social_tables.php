<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Sosyal (araç `social`; Modules\Social\Posts): üyenin gönderisi (metin + en çok 4 görsel), beğeni, yorum. Takip yok (K8).
 * Beğeni ve yorum sayısı gönderide tutulur (akış tek sorguyla). Hesap silinince gönderileri, yorumları ve beğenileri
 * gider (yabancı anahtar). Moderatörün kaldırdığı gönderi ve yorum `removed` olur (şikâyetin izi kalsın).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->text('body');
            $table->text('images')->nullable();
            $table->unsignedInteger('likes')->default(0);
            $table->unsignedInteger('comments')->default(0);
            $table->string('status', 12)->default('publish');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->index(['status', 'id']);
            $table->index(['member_id', 'id']);
        });

        Schema::create('social_likes', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained('social_posts')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->dateTime('created_at');
            $table->primary(['post_id', 'member_id']);
            $table->index('member_id');
        });

        Schema::create('social_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('social_posts')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->text('body');
            $table->string('status', 12)->default('publish');
            $table->dateTime('created_at');
            $table->index(['post_id', 'id']);
            $table->index(['member_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_comments');
        Schema::dropIfExists('social_likes');
        Schema::dropIfExists('social_posts');
    }
};
