<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Site üyeliği paketinin Google ayarları bu pakete (6.0, K61): `members.google_client_*` → `google.client_*`. Sır
 * mühürlü olduğu gibi kopyalanır (aynı sitenin anahtarı). Bu pakette değer varsa dokunulmaz; eski satırlar kalır (K43).
 */
return new class extends Migration
{
    private const KEYS = ['members.google_client_id' => 'google.client_id', 'members.google_client_secret' => 'google.client_secret'];

    public function up(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }
        foreach (self::KEYS as $old => $new) {
            foreach (DB::table('settings')->where('setting_key', $old)->get() as $row) {
                $exists = DB::table('settings')->where('setting_key', $new)->where('scope', $row->scope)->exists();
                if (! $exists && (string) $row->value !== '') {
                    $copy = (array) $row;
                    unset($copy['id']);
                    $copy['setting_key'] = $new;
                    DB::table('settings')->insert($copy);
                }
            }
        }
    }

    public function down(): void {}
};
