<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Site üyesinin bildirimleri (Modules\Members\MemberNotifications): Hesabım'daki zil, okunmadı sayısı. Panelin
 * bildirimlerinden ayrı (onlar panel kullanıcısının). Üye silinince yabancı anahtarla gider; okunanlar 90 günde silinir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('title', 190);
            $table->string('body', 500)->default('');
            $table->string('url', 500)->default('');
            $table->dateTime('read_at')->nullable();
            $table->dateTime('created_at');
            $table->index(['member_id', 'read_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_notifications');
    }
};
