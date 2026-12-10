<?php

use App\Core\Support\Clock;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Engelleme ve şikâyet (Kodmob\Safety; 6.0 aşama 3g3): kişinin engelledikleri ve kişilerin şikâyetleri (şikâyet
 * anındaki metnin kopyasıyla).
 *
 * Site üyeliği paketinin engelleri ve şikâyetleri (`member_blocks`, `member_reports`) varsa kopyalanır: üye taşınmış
 * kişiye (`member_moves`; 3b), taşınmamış üyenin engeli atlanır, şikâyette bağı boş kalır. Profil şikâyeti
 * (`member`) kişinin profiline (`user`) döner; mesaj, gönderi ve yorum şikâyetleri kimlikleriyle kalır (araçlar
 * kişiye geçerken kayıtlarının kimliği korunur, 3g4). Eski tablolar yerinde kalır (K43).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('safety_blocks', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('created_at');
            $table->primary(['user_id', 'blocked_id']);
            $table->index('blocked_id');
        });

        Schema::create('safety_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject_type', 30);
            $table->unsignedBigInteger('subject_id');
            $table->string('reason', 20);
            $table->string('note', 500)->default('');
            $table->text('excerpt');
            $table->string('status', 12)->default('open');
            $table->string('action', 20)->default('');
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('created_at');
            $table->index(['status', 'id']);
            $table->index(['subject_type', 'subject_id']);
            $table->index(['reporter_id', 'created_at']);
        });

        $this->copyFromMembers();
    }

    public function down(): void
    {
        Schema::dropIfExists('safety_reports');
        Schema::dropIfExists('safety_blocks');
    }

    private function copyFromMembers(): void
    {
        // Şikâyetlere bakan roller (Site üyeliğinin km_moderate_members'ı, projede verilmiş) yeni yetkiyi de alır.
        foreach (Schema::hasTable('roles') ? DB::table('roles')->whereNotNull('caps')->get(['slug', 'caps']) : [] as $row) {
            $caps = json_decode((string) $row->caps, true);
            if (is_array($caps) && in_array('km_moderate_members', $caps, true) && ! in_array('km_moderate_reports', $caps, true)) {
                $caps[] = 'km_moderate_reports';
                DB::table('roles')->where('slug', $row->slug)->update(['caps' => json_encode(array_values($caps)), 'updated_at' => Clock::now()]);
            }
        }
        if (! Schema::hasTable('member_blocks') || ! Schema::hasTable('member_moves')) {
            return;
        }
        $moved = DB::table('member_moves')->pluck('user_id', 'member_id')->map('intval')->all();
        $users = DB::table('users')->pluck('id')->map('intval')->flip()->all();
        $person = static fn ($memberId) => $memberId !== null && isset($moved[(int) $memberId], $users[$moved[(int) $memberId]]) ? $moved[(int) $memberId] : null;

        $seen = [];
        foreach (DB::table('member_blocks')->orderBy('created_at')->get() as $row) {
            [$user, $blocked] = [$person($row->member_id), $person($row->blocked_id)];
            if ($user === null || $blocked === null || $user === $blocked || isset($seen["{$user}:{$blocked}"])) {
                continue;
            }
            $seen["{$user}:{$blocked}"] = true;
            DB::table('safety_blocks')->insert(['user_id' => $user, 'blocked_id' => $blocked, 'created_at' => $row->created_at]);
        }

        if (! Schema::hasTable('member_reports')) {
            return;
        }
        DB::table('member_reports')->orderBy('id')->each(function (object $row) use ($person) {
            $type = (string) $row->subject_type;
            $subject = (int) $row->subject_id;
            if ($type === 'member') {
                $subject = (int) $person($subject);
                if ($subject === 0) {
                    return;
                }
                $type = 'user';
            }
            DB::table('safety_reports')->insert([
                'reporter_id' => $person($row->reporter_id), 'target_id' => $person($row->target_id), 'subject_type' => $type,
                'subject_id' => $subject, 'reason' => $row->reason, 'note' => $row->note, 'excerpt' => $row->excerpt,
                'status' => $row->status, 'action' => $row->action, 'resolved_by' => $row->resolved_by, 'resolved_at' => $row->resolved_at,
                'created_at' => $row->created_at,
            ]);
        });
    }
};
