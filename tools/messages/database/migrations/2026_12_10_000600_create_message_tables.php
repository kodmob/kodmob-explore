<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Kişiler arası mesajlar (Mesajlar 3.0, 6.0 aşama 3g4; Kodmob\Messages\Conversations). Konuşma iki kişiliktir: `pair`
 * ("küçük:büyük" kişi kimliği) aynı ikiliye ikinci konuşma açılmasın diye tektir. Kişinin konuşmadaki yeri
 * `message_participants`: son okuduğu mesaj ve "sohbeti sil"in sınırı (o mesaja kadarkiler onun görünümünde yok).
 *
 * Hesap silinince (K9) mesajları kalır, göndereni boşalır ("silinmiş kişi"); konuşmadaki yeri gider. Yedeğe girmez
 * (özel yazışma).
 *
 * Mesajlar 2.x'in yazışmaları 6.0.x'te buraya kopyalanıyordu (`member_moves`: üye → kişi); 6.1'de kopya ve eski
 * tablolar kalktı (2026_12_11_000200).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('pair', 41)->unique();
            $table->unsignedBigInteger('last_message_id')->default(0);
            $table->dateTime('last_message_at')->nullable();
            $table->dateTime('created_at');
        });

        Schema::create('message_participants', function (Blueprint $table) {
            $table->foreignId('conversation_id')->constrained('message_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_id')->default(0);
            $table->unsignedBigInteger('cleared_id')->default(0);
            $table->primary(['conversation_id', 'user_id']);
            $table->index(['user_id', 'conversation_id']);
        });

        Schema::create('message_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('message_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->boolean('removed')->default(false);
            $table->dateTime('created_at');
            $table->index(['conversation_id', 'id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_entries');
        Schema::dropIfExists('message_participants');
        Schema::dropIfExists('message_conversations');
    }
};
