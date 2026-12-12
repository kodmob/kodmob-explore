<?php

namespace Kodmob\Messages\Tests;

use App\Core\Security\Roles;
use App\Core\Support\Clock;
use App\Modules\Account\AccountErasure;
use App\Modules\Account\AppUrl;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\TokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        // Konuşma listesi imleçle: son mesaja göre yeniden eskiye, son dilimde next yok.
        $other = (int) $this->postJson('/v1/messages', ['to' => 'oteki', 'body' => 'Merhaba'], $a)->assertCreated()->json('conversation');
        $slice = $this->getJson('/v1/messages?limit=1', $a)->assertJsonPath('items.0.id', $other);
        $this->getJson('/v1/messages?limit=1&cursor='.$slice->json('next'), $a)->assertJsonPath('items.0.id', $id)->assertJsonPath('next', null);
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

    public function test_app_page(): void
    {
        $page = collect($this->getJson('/v1/extensions')->assertOk()->json('app'))->firstWhere('key', 'messages');
        $this->assertSame(['tr' => 'mesajlar', 'en' => 'messages'], $page['path']);
        $this->get('/v1/extensions/messages/app/messages.js')->assertOk();
        $this->assertSame('/app/mesajlar?yaz=ali', AppUrl::to('messages', 'tr', ['yaz' => 'ali']));
    }
}
