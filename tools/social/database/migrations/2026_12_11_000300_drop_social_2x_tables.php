<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/*
 * Sosyal 2.x'in üye kimliğiyle tabloları (6.1): gönderiler 6.0.x'te kişilere kopyalandı, tablolar 6.0 boyunca salt
 * okunur kaldı. Geri dönüşü yok.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['social_comments', 'social_likes', 'social_posts'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function down(): void {}
};
