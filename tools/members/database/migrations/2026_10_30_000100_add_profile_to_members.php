<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kodmob\Members\MemberProfile;

/*
 * Üye profili (Kodmob\Members\MemberProfile): kullanıcı adı (herkese açık profil adresi),
 * telefon (isteğe bağlı), avatar (kitaplıktaki görsel), "hakkında" ve projenin alanları (`profile` JSON), alan başına
 * herkese açıklık (`privacy` JSON). Eski kullanıcı adları `member_usernames`'te: eski profil adresi yenisine yönlenir.
 * Mevcut üyelerin kullanıcı adı addan üretilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('username', 40)->nullable()->unique();
            $table->string('phone', 20)->nullable()->unique();
            $table->dateTime('phone_verified_at')->nullable();
            $table->unsignedBigInteger('avatar_id')->nullable();
            $table->text('profile')->nullable();
            $table->text('privacy')->nullable();
        });
        Schema::create('member_usernames', function (Blueprint $table) {
            $table->string('username', 40)->primary();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->dateTime('created_at');
        });
        foreach (DB::table('members')->whereNull('username')->orderBy('id')->get(['id', 'name', 'email']) as $member) {
            DB::table('members')->where('id', $member->id)->update(['username' => MemberProfile::freeUsername((string) $member->name, (string) $member->email)]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('member_usernames');
        Schema::table('members', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropUnique(['phone']);
            $table->dropColumn(['username', 'phone', 'phone_verified_at', 'avatar_id', 'profile', 'privacy']);
        });
    }
};
