<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Sosyal 3.0 (6.0 aşama 3g4b; Kodmob\Social\Posts): kişinin gönderisi (metin + en çok 4 görsel), beğeni, yorum. Takip
 * yok (K8). Beğeni ve yorum sayısı gönderide tutulur (akış tek sorguyla). Hesap silinince gönderileri, yorumları ve
 * beğenileri gider (SocialModule::erasePersonalData sayıları da düzeltir; yabancı anahtar yedek). Moderatörün
 * kaldırdığı gönderi ve yorum `removed` olur (şikâyetin izi kalsın).
 *
 * Sosyal 2.x'in gönderileri 6.0.x'te buraya kopyalanıyordu (`member_moves`: üye → kişi); 6.1'de kopya ve eski
 * tablolar kalktı (2026_12_11_000300).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_feed_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->text('images')->nullable();
            $table->unsignedInteger('likes')->default(0);
            $table->unsignedInteger('comments')->default(0);
            $table->string('status', 12)->default('publish');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->index(['status', 'id']);
            $table->index(['user_id', 'id']);
        });

        Schema::create('social_feed_likes', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained('social_feed_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('created_at');
            $table->primary(['post_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('social_feed_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('social_feed_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->string('status', 12)->default('publish');
            $table->dateTime('created_at');
            $table->index(['post_id', 'id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_feed_comments');
        Schema::dropIfExists('social_feed_likes');
        Schema::dropIfExists('social_feed_posts');
    }
};
