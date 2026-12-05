<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * E-postasız üye (telefonla üyelik; MemberPhone): `members.email` boş olabilir (doluysa yine benzersiz; NULL'lar
 * çakışmaz), doğrulanmış telefon kimliktir (zaten benzersiz). Kurum daveti telefonla da (`member_org_invites.phone`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('email', 190)->nullable()->change();
        });
        Schema::table('member_org_invites', function (Blueprint $table) {
            $table->string('email', 190)->nullable()->change();
            $table->string('phone', 20)->nullable()->index();
        });
    }

    public function down(): void
    {
        // E-postasız üye ya da telefonla davet varken geri dönülmez: kişinin tek kimliği silinirdi.
        if (DB::table('members')->whereNull('email')->exists() || DB::table('member_org_invites')->whereNull('email')->exists()) {
            throw new RuntimeException('E-postası olmayan üye ya da telefonla davet var: geri dönüş durdu (önce onları kaldırın).');
        }
        Schema::table('member_org_invites', function (Blueprint $table) {
            $table->dropIndex(['phone']);
            $table->dropColumn('phone');
            $table->string('email', 190)->nullable(false)->change();
        });
        Schema::table('members', function (Blueprint $table) {
            $table->string('email', 190)->nullable(false)->change();
        });
    }
};
