<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Üye rolleri (3. Arayüz — Üye & Uygulama Portalı; App\Core\Portal\PortalRegistry):
 * Dışarıdan giriş yapan üyelerin iş rolleri JSON dizisi olarak saklanır (ör. ["pharmacist"], ["chamber_admin"]).
 * Boş/null kayıtlar varsayılan ["member"] rolüne sahiptir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('members', 'roles')) {
            Schema::table('members', function (Blueprint $table) {
                $table->text('roles')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('members', 'roles')) {
            Schema::table('members', function (Blueprint $table) {
                $table->dropColumn('roles');
            });
        }
    }
};
