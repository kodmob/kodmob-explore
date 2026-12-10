<?php

use App\Core\Support\Clock;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Kurumlar (Kodmob\Orgs; 6.0 aşama 3g2): kişi (`users`) bir ya da birkaç kuruma rolüyle bağlanır (sahip, yönetici,
 * üye); modüller kurumun kaydını kendi tablolarında `org_id` ile tutar. Davet e-postaya ya da telefona, anahtarın
 * yalnızca özeti saklanır.
 *
 * Site üyeliği paketinin kurumları (`member_orgs`, `member_org_members`, `member_org_invites`) varsa kopyalanır: üye
 * taşınmış kişiye (`member_moves`; 3b), kısa ad (`slug`) aynı kalır (eski kimlikle kayıt tutan modül onunla eşler),
 * süresi dolmamış davetler anahtarıyla. Ayar `members.orgs` → `orgs.mode`. Eski tablolar yerinde kalır (K43).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orgs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 80)->unique();
            $table->string('status', 12)->default('active');
            $table->text('data')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at')->nullable();
        });

        Schema::create('org_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('orgs')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 12)->default('member');
            $table->string('title', 80)->default('');
            $table->dateTime('created_at');
            $table->unique(['org_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('org_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('orgs')->cascadeOnDelete();
            $table->string('email', 190)->nullable();
            $table->string('phone', 20)->nullable()->index();
            $table->string('role', 12)->default('member');
            $table->string('title', 80)->default('');
            $table->char('token_hash', 64)->unique();
            $table->unsignedBigInteger('invited_by')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('expires_at');
            $table->index(['org_id', 'email']);
            $table->index('email');
        });

        $this->copyFromMembers();
    }

    public function down(): void
    {
        Schema::dropIfExists('org_invites');
        Schema::dropIfExists('org_members');
        Schema::dropIfExists('orgs');
    }

    private function copyFromMembers(): void
    {
        // Ayar satırı olduğu gibi (kapsamıyla); "kapalı" kopyalanmaz (paketi kapatmak kurumları kapatır).
        foreach (Schema::hasTable('settings') ? DB::table('settings')->where('setting_key', 'members.orgs')->get() : [] as $row) {
            if (in_array((string) $row->value, ['admins', 'members'], true) && ! DB::table('settings')->where('setting_key', 'orgs.mode')->where('scope', $row->scope)->exists()) {
                $copy = (array) $row;
                unset($copy['id']);
                DB::table('settings')->insert(['setting_key' => 'orgs.mode'] + $copy);
            }
        }
        if (! Schema::hasTable('member_orgs')) {
            return;
        }
        $moved = Schema::hasTable('member_moves') ? DB::table('member_moves')->pluck('user_id', 'member_id')->map('intval')->all() : [];
        $users = DB::table('users')->pluck('id')->map('intval')->flip()->all();
        $person = static fn ($memberId) => $memberId !== null && isset($moved[(int) $memberId], $users[$moved[(int) $memberId]]) ? $moved[(int) $memberId] : null;
        $now = Clock::now();
        DB::table('member_orgs')->orderBy('id')->each(function (object $org) use ($person, $now) {
            if (DB::table('orgs')->where('slug', $org->slug)->exists()) {
                return;
            }
            $id = (int) DB::table('orgs')->insertGetId([
                'name' => $org->name, 'slug' => $org->slug, 'status' => $org->status, 'data' => $org->data,
                'created_at' => $org->created_at, 'updated_at' => $org->updated_at,
            ]);
            $seen = [];
            foreach (DB::table('member_org_members')->where('org_id', $org->id)->orderBy('id')->get() as $row) {
                $userId = $person($row->member_id);
                if ($userId === null || isset($seen[$userId])) {
                    continue;
                }
                $seen[$userId] = true;
                DB::table('org_members')->insert(['org_id' => $id, 'user_id' => $userId, 'role' => $row->role, 'title' => $row->title, 'created_at' => $row->created_at]);
            }
            foreach (DB::table('member_org_invites')->where('org_id', $org->id)->where('expires_at', '>', $now)->orderBy('id')->get() as $row) {
                DB::table('org_invites')->insert([
                    'org_id' => $id, 'email' => $row->email, 'phone' => $row->phone ?? null, 'role' => $row->role, 'title' => $row->title,
                    'token_hash' => $row->token_hash, 'invited_by' => $person($row->invited_by), 'created_at' => $row->created_at, 'expires_at' => $row->expires_at,
                ]);
            }
        });
    }
};
