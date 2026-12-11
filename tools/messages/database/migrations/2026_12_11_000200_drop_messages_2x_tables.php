<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/*
 * Mesajlar 2.x'in üye kimliğiyle tabloları (6.1): yazışmalar 6.0.x'te kişilere kopyalandı, tablolar 6.0 boyunca salt
 * okunur kaldı. `messages` yalnızca 2.x'inki ise (üye sütunu ve konuşma üyeleri tablosu varsa) silinir. Geri dönüşü yok.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('conversation_members')) {
            return;
        }
        if (Schema::hasTable('messages') && Schema::hasColumn('messages', 'member_id')) {
            Schema::drop('messages');
        }
        Schema::drop('conversation_members');
        Schema::dropIfExists('conversations');
    }

    public function down(): void {}
};
