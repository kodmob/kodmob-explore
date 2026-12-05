<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Üyeler arası mesajlar (araç `messages`; Modules\Messages\Conversations). Konuşma iki kişiliktir: `pair` ("küçük:büyük"
 * üye kimliği) aynı ikiliye ikinci konuşma açılmasın diye tektir. Üyenin konuşmadaki yeri `conversation_members`:
 * son okuduğu mesaj ve "sohbeti sil"in sınırı (o mesaja kadarkiler onun görünümünde yok).
 *
 * Hesap silinince (K9) mesajları kalır, göndereni boşalır ("silinmiş üye"); konuşmadaki yeri gider. Yedeğe girmez
 * (özel yazışma).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->string('pair', 41)->unique();
            $table->unsignedBigInteger('last_message_id')->default(0);
            $table->dateTime('last_message_at')->nullable();
            $table->dateTime('created_at');
        });

        Schema::create('conversation_members', function (Blueprint $table) {
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_id')->default(0);
            $table->unsignedBigInteger('cleared_id')->default(0);
            $table->primary(['conversation_id', 'member_id']);
            $table->index(['member_id', 'conversation_id']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->text('body');
            $table->boolean('removed')->default(false);
            $table->dateTime('created_at');
            $table->index(['conversation_id', 'id']);
            $table->index(['member_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversation_members');
        Schema::dropIfExists('conversations');
    }
};
