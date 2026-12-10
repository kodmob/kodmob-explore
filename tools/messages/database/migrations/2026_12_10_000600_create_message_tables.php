<?php

use App\Core\Database\Sql;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Kişiler arası mesajlar (Mesajlar 3.0, 6.0 aşama 3g4; Kodmob\Messages\Conversations). Konuşma iki kişiliktir: `pair`
 * ("küçük:büyük" kişi kimliği) aynı ikiliye ikinci konuşma açılmasın diye tektir. Kişinin konuşmadaki yeri
 * `message_participants`: son okuduğu mesaj ve "sohbeti sil"in sınırı (o mesaja kadarkiler onun görünümünde yok).
 *
 * Hesap silinince (K9) mesajları kalır, göndereni boşalır ("silinmiş kişi"); konuşmadaki yeri gider. Yedeğe girmez
 * (özel yazışma).
 *
 * Mesajlar 2.x kuruluysa üye kimliğiyle yazışmalar kopyalanır (`member_moves`: üye → kişi). Konuşma ve mesaj kimlikleri
 * korunur: kopyalanan mesaj şikâyetleri (Engelleme ve şikâyet) aynı mesajı gösterir. Eski tablolar salt okunur kalır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('pair', 41)->unique();
            $table->unsignedBigInteger('last_message_id')->default(0);
            $table->dateTime('last_message_at')->nullable();
            $table->dateTime('created_at');
        });

        Schema::create('message_participants', function (Blueprint $table) {
            $table->foreignId('conversation_id')->constrained('message_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_id')->default(0);
            $table->unsignedBigInteger('cleared_id')->default(0);
            $table->primary(['conversation_id', 'user_id']);
            $table->index(['user_id', 'conversation_id']);
        });

        Schema::create('message_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('message_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->boolean('removed')->default(false);
            $table->dateTime('created_at');
            $table->index(['conversation_id', 'id']);
            $table->index(['user_id', 'created_at']);
        });

        $this->copyFromMembers();
    }

    public function down(): void
    {
        Schema::dropIfExists('message_entries');
        Schema::dropIfExists('message_participants');
        Schema::dropIfExists('message_conversations');
    }

    /**
     * Mesajlar 2.x'in yazışmaları kişilere. Karşı tarafı taşınmamış (ya da hesabını silmiş) konuşma kalır, karşı taraf
     * "silinmiş kişi" olur (`pair`'de yeri `x<eski konuşma>`); iki tarafı da taşınmamış konuşma kopyalanmaz. Aynı ikiliye
     * düşen iki eski konuşma (iki üye aynı kişiye taşındıysa) birleşir.
     */
    private function copyFromMembers(): void
    {
        if (! Schema::hasTable('conversation_members') || ! Schema::hasTable('member_moves')) {
            return;
        }
        $map = DB::table('member_moves')->pluck('user_id', 'member_id')->map(static fn ($id) => (int) $id)->all();
        $user = static fn ($memberId) => $memberId === null ? null : ($map[(int) $memberId] ?? null);
        $into = [];
        foreach (DB::table('conversations')->orderBy('id')->get() as $conversation) {
            [$a, $b] = array_map('intval', explode(':', (string) $conversation->pair) + [0, 0]);
            $people = array_values(array_filter([$user($a), $user($b)]));
            if ($people === [] || (count($people) === 2 && $people[0] === $people[1])) {
                continue;
            }
            $pair = count($people) === 2 ? min($people).':'.max($people) : $people[0].':x'.$conversation->id;
            $target = (int) DB::table('message_conversations')->where('pair', $pair)->value('id');
            if ($target === 0) {
                $target = (int) $conversation->id;
                DB::table('message_conversations')->insert(['id' => $target, 'pair' => $pair, 'last_message_id' => 0, 'created_at' => $conversation->created_at]);
            }
            $into[(int) $conversation->id] = $target;
            foreach (DB::table('conversation_members')->where('conversation_id', $conversation->id)->get() as $row) {
                $person = $user($row->member_id);
                if ($person !== null && ! DB::table('message_participants')->where('conversation_id', $target)->where('user_id', $person)->exists()) {
                    DB::table('message_participants')->insert(['conversation_id' => $target, 'user_id' => $person, 'last_read_id' => $row->last_read_id, 'cleared_id' => $row->cleared_id]);
                }
            }
        }
        if ($into === []) {
            return;
        }
        foreach (array_chunk(array_keys($into), 200) as $ids) {
            foreach (DB::table('messages')->whereIn('conversation_id', $ids)->orderBy('id')->get() as $message) {
                DB::table('message_entries')->insert([
                    'id' => $message->id, 'conversation_id' => $into[(int) $message->conversation_id], 'user_id' => $user($message->member_id),
                    'body' => $message->body, 'removed' => (bool) $message->removed, 'created_at' => $message->created_at,
                ]);
            }
        }
        foreach (array_unique($into) as $id) {
            $last = DB::table('message_entries')->where('conversation_id', $id)->orderByDesc('id')->first(['id', 'created_at']);
            DB::table('message_conversations')->where('id', $id)->update(['last_message_id' => (int) ($last->id ?? 0), 'last_message_at' => $last->created_at ?? null]);
        }
        Sql::resetSequence('message_conversations');
        Sql::resetSequence('message_entries');
    }
};
