<?php

namespace Kodmob\Messages\Tests;

use App\Core\Security\Roles;
use App\Core\Support\Clock;
use App\Modules\Account\AccountErasure;
use App\Modules\Account\AppUrl;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\TokenService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kodmob\Messages\Conversations;
use Tests\TestCase;

/**
 * Kişiler arası mesajlar (araç `messages`; 6.0 aşama 3g4'ten kişiye) ve Engelleme ve şikâyet paketiyle birlikteliği:
 * konuşma açma, okundu, bildirim (app'in zili), sohbeti silme, engel, sınırlar, mesaj şikâyeti ve yönetimin kararı,
 * hesabı silinen kişi (K9), kişinin verisi, app sayfası, Mesajlar 2.x'in yazışmalarının kopyalanması.
 */
class MessagesTest extends TestCase
{
    private const ENV = 'blog,briefs,safety,messages';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    /** @return array{0:User,1:array<string,string>} Üye ve oturumu */
    private function person(string $username, bool $verified = true): array
    {
        $user = User::query()->create([
            'username' => $username, 'email' => $username.'@ornek.test', 'display_name' => ucfirst($username), 'password' => 'gizli-sifre-123',
            'role' => Roles::MEMBER, 'status' => User::ACTIVE, 'email_verified_at' => $verified ? now() : null,
        ]);
        $token = app(TokenService::class)->issue($user, Request::create('/'))['token'];

        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']];
    }

    public function test_conversation_read_clear_block_and_deleted_person(): void
    {
        [$ayse, $a] = $this->person('ayse');
        [$mehmet, $m] = $this->person('mehmet');
        [, $u] = $this->person('yeni', false);

        // Oturumsuz, doğrulanmamış, kendine yazılmaz.
        $this->getJson('/v1/messages')->assertUnauthorized();
        $this->postJson('/v1/messages', ['to' => 'mehmet', 'body' => 'Merhaba'], $u)->assertStatus(403)->assertJsonPath('code', 'km_message_unverified');
        $this->postJson('/v1/messages', ['to' => 'ayse', 'body' => 'Ben'], $a)->assertStatus(422);
        $this->postJson('/v1/messages', ['to' => 'yok', 'body' => 'Selam'], $a)->assertNotFound()->assertJsonPath('code', 'km_user_not_found');

        // Ayşe yazar: konuşma açılır; ikinci "yeni konuşma" aynı konuşmaya düşer. Kontrol karakterleri atılır, satır sonu kalır.
        $first = $this->postJson('/v1/messages', ['to' => '@Mehmet', 'body' => "Tarla hâlâ satılık mı?\r\nacil\u{0007}"], $a)->assertCreated()->json();
        $id = (int) $first['conversation'];
        $this->assertSame("Tarla hâlâ satılık mı?\nacil", $first['message']['body']);
        $this->assertSame($id, (int) $this->postJson('/v1/messages', ['to' => 'mehmet', 'body' => 'Fiyatı nedir?'], $a)->assertCreated()->json('conversation'));
        $this->assertSame(1, DB::table('message_conversations')->count());
        // Bildirim app'in zilinde, okunana dek tek; bağlantı konuşmayı açar.
        $note = DB::table('notifications')->where('user_id', $mehmet->id)->where('type', 'messages.new')->get();
        $this->assertCount(1, $note);
        $this->assertSame(['app', 'Ayse size mesaj yazdı', AppUrl::to('messages', 'tr', ['konusma' => $id])], [$note[0]->surface, $note[0]->title, $note[0]->url]);

        // Mehmet: listede okunmamış; açınca okundu.
        $this->getJson('/v1/messages', $m)->assertOk()->assertJsonPath('unread', 1)->assertJsonPath('safety', true)
            ->assertJsonPath('items.0.unread', 2)->assertJsonPath('items.0.peer.name', 'Ayse')->assertJsonPath('items.0.last.body', 'Fiyatı nedir?');
        $thread = $this->getJson("/v1/messages/{$id}", $m)->assertOk()->assertJsonCount(2, 'messages')->assertJsonPath('messages.0.mine', false)->json();
        $this->getJson('/v1/messages/unread', $m)->assertJsonPath('unread', 0);
        $reply = $this->postJson("/v1/messages/{$id}", ['body' => 'Evet, satılık.'], $m)->assertCreated()->json('message');
        // Yoklama: yalnızca yeniler.
        $this->getJson("/v1/messages/{$id}?after=".$thread['messages'][1]['id'], $a)->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $reply['id']);
        // Başkasının konuşması görünmez.
        [, $o] = $this->person('oteki');
        $this->getJson("/v1/messages/{$id}", $o)->assertNotFound();

        // Sohbeti sil: yalnızca Ayşe'nin görünümünden; yeni mesaj gelince konuşma döner (eskiler yok).
        $this->deleteJson("/v1/messages/{$id}", [], $a)->assertOk();
        $this->getJson('/v1/messages', $a)->assertJsonCount(0, 'items');
        $this->getJson("/v1/messages/{$id}", $m)->assertJsonCount(3, 'messages');
        $this->postJson("/v1/messages/{$id}", ['body' => 'Orada mısınız?'], $m)->assertCreated();
        $this->getJson("/v1/messages/{$id}", $a)->assertJsonCount(1, 'messages');

        // Engel (Engelleme ve şikâyet paketi): iki yönde de yazılamaz; engellenen nedenini görmez.
        $this->postJson('/v1/blocks', ['username' => 'mehmet'], $a)->assertOk();
        $this->postJson("/v1/messages/{$id}", ['body' => 'Hey'], $m)->assertStatus(422)->assertJsonPath('code', 'km_message_blocked');
        $this->getJson("/v1/messages/{$id}", $a)->assertJsonPath('conversation.blocked', true)->assertJsonPath('conversation.writable', false);
        $this->getJson("/v1/messages/{$id}", $m)->assertJsonPath('conversation.blocked', false)->assertJsonPath('conversation.writable', false);
        $this->deleteJson('/v1/blocks/mehmet', [], $a)->assertOk();
        $this->postJson("/v1/messages/{$id}", ['body' => 'Tekrar merhaba'], $m)->assertCreated();

        // Kişinin verisinde gönderdikleri.
        $this->assertSame('Tekrar merhaba', collect($this->getJson('/v1/me/export', $m)->assertOk()->json('modules.sent'))->last()['body']);

        // Hesabı silinen kişinin mesajları kalır: "silinmiş hesap" (K9); ona yazılmaz.
        AccountErasure::purge($mehmet);
        $after = $this->getJson("/v1/messages/{$id}", $a)->assertOk()->assertJsonPath('conversation.peer', null)->assertJsonPath('conversation.writable', false)->json();
        $this->assertTrue(collect($after['messages'])->every(fn ($msg) => $msg['deleted']));
        $this->assertSame('Tekrar merhaba', end($after['messages'])['body']);
        $this->getJson('/v1/messages', $a)->assertJsonPath('items.0.peer', null);
        $this->postJson("/v1/messages/{$id}", ['body' => 'Alo'], $a)->assertStatus(422)->assertJsonPath('code', 'km_message_closed');
        $this->assertSame(0, DB::table('message_participants')->where('user_id', $mehmet->id)->count());
        $this->assertSame(1, DB::table('message_conversations')->count());
        unset($ayse);
    }

    public function test_limits_reports_and_moderation(): void
    {
        [$ayse, $a] = $this->person('ayse');
        [$mehmet, $m] = $this->person('mehmet');
        $admin = $this->admin();
        $id = (int) $this->postJson('/v1/messages', ['to' => 'mehmet', 'body' => 'Selam'], $a)->json('conversation');
        $bad = (int) $this->postJson("/v1/messages/{$id}", ['body' => 'Kaba bir söz'], $m)->json('message.id');

        // Uzunluk ve saatlik sınır.
        $this->postJson("/v1/messages/{$id}", ['body' => str_repeat('a', Conversations::MAX_LENGTH + 1)], $a)->assertStatus(422);
        DB::table('message_entries')->insert(array_fill(0, Conversations::HOURLY, ['conversation_id' => $id, 'user_id' => $ayse->id, 'body' => 'x', 'removed' => false, 'created_at' => Clock::now()]));
        $this->postJson("/v1/messages/{$id}", ['body' => 'bir tane daha'], $a)->assertStatus(429)->assertJsonPath('code', 'km_message_rate');

        // Şikâyet: kendi mesajı ve görmediği mesaj olmaz; aynı konuya tek açık şikâyet; metnin kopyası saklanır.
        $own = (int) DB::table('message_entries')->where('conversation_id', $id)->orderBy('id')->value('id');
        $this->postJson('/v1/reports', ['type' => 'message', 'id' => $own, 'reason' => 'abuse'], $a)->assertStatus(422);
        [, $o] = $this->person('oteki');
        $this->postJson('/v1/reports', ['type' => 'message', 'id' => $bad, 'reason' => 'abuse'], $o)->assertNotFound();
        $report = (int) $this->postJson('/v1/reports', ['type' => 'message', 'id' => $bad, 'reason' => 'abuse', 'note' => 'Hakaret etti'], $a)->assertCreated()->json('id');
        $this->assertSame($report, (int) $this->postJson('/v1/reports', ['type' => 'message', 'id' => $bad, 'reason' => 'spam'], $a)->json('id'));

        // Yönetim: Gelenler › Şikâyetler; içeriği kaldır: mesaj "kaldırıldı".
        $row = collect($this->getJson('/v1/admin/reports', $admin)->assertOk()->json('items'))->firstWhere('id', $report);
        $this->assertSame(['Mesaj', 'Kaba bir söz', 'Hakaret etti', true], [$row['type_label'], $row['excerpt'], $row['note'], $row['removable']]);
        $this->postJson("/v1/admin/reports/{$report}", ['action' => 'remove'], $admin)->assertOk();
        $this->assertTrue((bool) DB::table('message_entries')->where('id', $bad)->value('removed'));
        $this->getJson("/v1/messages/{$id}", $a)->assertJsonPath('messages.1.removed', true)->assertJsonPath('messages.1.body', '');

        // Kişi kapatılınca (pasif) ona yazılmaz.
        $mehmet->forceFill(['status' => User::PASSIVE])->save();
        $this->getJson("/v1/messages/{$id}", $a)->assertJsonPath('conversation.writable', false);
        $this->postJson("/v1/messages/{$id}", ['body' => 'Alo'], $a)->assertStatus(422)->assertJsonPath('code', 'km_message_closed');
    }

    public function test_app_page_and_copy_from_site_membership(): void
    {
        $page = collect($this->getJson('/v1/extensions')->assertOk()->json('app'))->firstWhere('key', 'messages');
        $this->assertSame(['tr' => 'mesajlar', 'en' => 'messages'], $page['path']);
        $this->get('/v1/extensions/messages/app/messages.js')->assertOk();
        $this->assertSame('/app/mesajlar?yaz=ali', AppUrl::to('messages', 'tr', ['yaz' => 'ali']));

        if (! Schema::hasTable('member_moves')) {
            $this->markTestSkipped('Kişiye taşıma tablosu yok');
        }
        // Mesajlar 2.x'in tabloları (üye kimliğiyle): ayşe ↔ ali, ayşe ↔ taşınmamış üye, iki taşınmamış üye.
        [$ayse] = $this->person('ayse');
        [$ali] = $this->person('ali');
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->string('pair', 41)->unique();
            $table->unsignedBigInteger('last_message_id')->default(0);
            $table->dateTime('last_message_at')->nullable();
            $table->dateTime('created_at');
        });
        Schema::create('conversation_members', function (Blueprint $table) {
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('member_id');
            $table->unsignedBigInteger('last_read_id')->default(0);
            $table->unsignedBigInteger('cleared_id')->default(0);
        });
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('member_id')->nullable();
            $table->text('body');
            $table->boolean('removed')->default(false);
            $table->dateTime('created_at');
        });
        $now = Clock::now();
        DB::table('member_moves')->insert([
            ['member_id' => 11, 'user_id' => $ayse->id, 'how' => 'merged', 'created_at' => $now],
            ['member_id' => 12, 'user_id' => $ali->id, 'how' => 'created', 'created_at' => $now],
        ]);
        DB::table('conversations')->insert([
            ['id' => 5, 'pair' => '11:12', 'last_message_id' => 42, 'last_message_at' => $now, 'created_at' => $now],
            ['id' => 6, 'pair' => '11:13', 'last_message_id' => 44, 'last_message_at' => $now, 'created_at' => $now],
            ['id' => 7, 'pair' => '13:14', 'last_message_id' => 45, 'last_message_at' => $now, 'created_at' => $now],
        ]);
        DB::table('conversation_members')->insert([
            ['conversation_id' => 5, 'member_id' => 11, 'last_read_id' => 42, 'cleared_id' => 0],
            ['conversation_id' => 5, 'member_id' => 12, 'last_read_id' => 41, 'cleared_id' => 0],
            ['conversation_id' => 6, 'member_id' => 11, 'last_read_id' => 44, 'cleared_id' => 0],
        ]);
        DB::table('messages')->insert([
            ['id' => 41, 'conversation_id' => 5, 'member_id' => 11, 'body' => 'Merhaba Ali', 'removed' => false, 'created_at' => $now],
            ['id' => 42, 'conversation_id' => 5, 'member_id' => 11, 'body' => 'Orada mısın?', 'removed' => false, 'created_at' => $now],
            ['id' => 43, 'conversation_id' => 6, 'member_id' => 11, 'body' => 'Silinen üyeye', 'removed' => false, 'created_at' => $now],
            ['id' => 44, 'conversation_id' => 6, 'member_id' => null, 'body' => 'Silinen üyeden', 'removed' => false, 'created_at' => $now],
            ['id' => 45, 'conversation_id' => 7, 'member_id' => 13, 'body' => 'Kimse taşınmadı', 'removed' => false, 'created_at' => $now],
        ]);
        $migration = require dirname(__DIR__).'/database/migrations/2026_12_10_000600_create_message_tables.php';
        $migration->down();
        $migration->up();

        // Kimlikler korunur; taşınmamış karşı taraf "silinmiş hesap"; iki tarafı da taşınmamış konuşma kopyalanmaz.
        $this->assertSame([5 => $ayse->id.':'.$ali->id, 6 => $ayse->id.':x6'], DB::table('message_conversations')->orderBy('id')->pluck('pair', 'id')->all());
        $this->assertSame([41, 42, 43, 44], DB::table('message_entries')->orderBy('id')->pluck('id')->map(static fn ($id) => (int) $id)->all());
        $this->assertSame(42, (int) DB::table('message_conversations')->where('id', 5)->value('last_message_id'));
        $list = Conversations::list((int) $ayse->id);
        $this->assertSame([6, 5], array_column($list, 'id'));
        $this->assertNull($list[0]['peer']);
        $this->assertSame(['ali', 0], [$list[1]['peer']['username'], $list[1]['unread']]);
        $this->assertSame(1, Conversations::unreadCount((int) $ali->id));
        // Yeni konuşma eski kimliklerin üstünden sürer.
        $this->assertGreaterThan(44, (int) DB::table('message_entries')->insertGetId(['conversation_id' => 5, 'user_id' => $ali->id, 'body' => 'yeni', 'removed' => false, 'created_at' => $now]));
        Schema::drop('messages');
        Schema::drop('conversation_members');
        Schema::drop('conversations');
    }
}
