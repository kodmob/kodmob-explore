<?php

namespace Kodmob\Messages\Tests;

use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Kodmob\Messages\Conversations;
use Tests\TestCase;

/**
 * Üyeler arası mesajlar (araç `messages`, Modules\Messages) ve ortak güvenlik (Members\MemberBlocks, MemberReports):
 * konuşma açma, okundu, sohbeti silme, engel, sınırlar, şikâyet ve moderatörün kararı, hesabı silinen üye (K9).
 */
class MessagesTest extends TestCase
{
    private const ENV = 'blog,briefs,members,messages';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
        $this->withCredentials();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response("0000000000000000000000000000000000A:1\n", 200)]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    /** @return array{0:int,1:string} üye kimliği ve oturum çerezi (e-postası doğrulanmış) */
    private function member(string $name, string $email, bool $verified = true): array
    {
        $res = $this->postJson('/v1/members/register', [
            'name' => $name, 'email' => $email, 'password' => 'Guclu-sifre-2026', 'consent' => true, 'website' => '',
            'started_at' => (int) (microtime(true) * 1000) - 10000, 'locale' => 'tr',
        ])->assertOk();
        $id = (int) DB::table('members')->where('email', $email)->value('id');
        if ($verified) {
            DB::table('members')->where('id', $id)->update(['email_verified_at' => Clock::now()]);
        }

        return [$id, (string) $res->getCookie('km_member', false)?->getValue()];
    }

    private function asMember(string $cookie): self
    {
        $this->flushHeaders();

        return $this->withUnencryptedCookie('km_member', $cookie);
    }

    public function test_conversation_read_clear_block_and_deleted_member(): void
    {
        [$ayse, $a] = $this->member('Ayşe Yılmaz', 'ayse@ornek.test');
        [$mehmet, $m] = $this->member('Mehmet Kaya', 'mehmet@ornek.test');
        [, $u] = $this->member('Doğrulanmamış', 'yeni@ornek.test', false);
        $mehmetName = (string) DB::table('members')->where('id', $mehmet)->value('username');
        $ayseName = (string) DB::table('members')->where('id', $ayse)->value('username');

        // Doğrulanmamış e-postayla yazılmaz; kendine yazılmaz.
        $this->asMember($u)->postJson('/v1/members/messages', ['to' => $mehmetName, 'body' => 'Merhaba'])->assertStatus(403)->assertJsonPath('code', 'km_message_unverified');
        $this->asMember($a)->postJson('/v1/members/messages', ['to' => $ayseName, 'body' => 'Ben'])->assertStatus(422);

        // Ayşe yazar: konuşma açılır; ikinci "yeni konuşma" aynı konuşmaya düşer. HTML etiketleri atılır, satır sonu kalır.
        $first = $this->asMember($a)->postJson('/v1/members/messages', ['to' => '@'.$mehmetName, 'body' => "Tarla hâlâ satılık mı?\r\n<b>acil</b>"])->assertCreated()->json();
        $id = (int) $first['conversation'];
        $this->assertStringStartsWith("Tarla hâlâ satılık mı?\n", $first['message']['body']);
        $this->assertStringNotContainsString('<b>', $first['message']['body']);
        $this->assertSame($id, (int) $this->asMember($a)->postJson('/v1/members/messages', ['to' => $mehmetName, 'body' => 'Fiyatı nedir?'])->assertCreated()->json('conversation'));
        $this->assertSame(1, DB::table('conversations')->count());
        $this->assertSame(1, DB::table('member_notifications')->where('member_id', $mehmet)->where('type', 'messages.new')->count(), 'okunana dek tek bildirim');

        // Mehmet: listede okunmamış; açınca okundu.
        $this->asMember($m)->getJson('/v1/members/messages')->assertOk()->assertJsonPath('unread', 1)
            ->assertJsonPath('items.0.unread', 2)->assertJsonPath('items.0.peer.name', 'Ayşe Yılmaz')->assertJsonPath('items.0.last.body', 'Fiyatı nedir?');
        $thread = $this->asMember($m)->getJson("/v1/members/messages/{$id}")->assertOk()->assertJsonCount(2, 'messages')->assertJsonPath('messages.0.mine', false)->json();
        $this->asMember($m)->getJson('/v1/members/messages/unread')->assertJsonPath('unread', 0);
        $reply = $this->asMember($m)->postJson("/v1/members/messages/{$id}", ['body' => 'Evet, satılık.'])->assertCreated()->json('message');
        // Yoklama: yalnızca yeniler.
        $this->asMember($a)->getJson("/v1/members/messages/{$id}?after=".$thread['messages'][1]['id'])->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $reply['id']);
        // Başkasının konuşması görünmez.
        [, $o] = $this->member('Öteki', 'oteki@ornek.test');
        $this->asMember($o)->getJson("/v1/members/messages/{$id}")->assertStatus(404);

        // Sohbeti sil: yalnızca Ayşe'nin görünümünden; yeni mesaj gelince konuşma döner (eskiler yok).
        $this->asMember($a)->deleteJson("/v1/members/messages/{$id}")->assertOk();
        $this->asMember($a)->getJson('/v1/members/messages')->assertJsonCount(0, 'items');
        $this->asMember($m)->getJson("/v1/members/messages/{$id}")->assertJsonCount(3, 'messages');
        $this->asMember($m)->postJson("/v1/members/messages/{$id}", ['body' => 'Orada mısınız?'])->assertCreated();
        $this->asMember($a)->getJson("/v1/members/messages/{$id}")->assertJsonCount(1, 'messages');

        // Engel: iki yönde de yazılamaz; engellenen nedenini görmez.
        $this->asMember($a)->postJson('/v1/members/blocks', ['username' => $mehmetName])->assertOk();
        $this->asMember($a)->getJson('/v1/members/blocks')->assertJsonPath('items.0.username', $mehmetName);
        $this->asMember($m)->postJson("/v1/members/messages/{$id}", ['body' => 'Hey'])->assertStatus(422)->assertJsonPath('code', 'km_message_blocked');
        $this->asMember($a)->getJson("/v1/members/messages/{$id}")->assertJsonPath('conversation.blocked', true)->assertJsonPath('conversation.writable', false);
        $this->asMember($m)->getJson("/v1/members/messages/{$id}")->assertJsonPath('conversation.blocked', false)->assertJsonPath('conversation.writable', false);
        $this->asMember($a)->deleteJson('/v1/members/blocks/'.$mehmetName)->assertOk();
        $this->asMember($m)->postJson("/v1/members/messages/{$id}", ['body' => 'Tekrar merhaba'])->assertCreated();

        // Hesabı silinen üyenin mesajları kalır: "silinmiş üye" (K9); ona yazılmaz.
        $this->asMember($m)->postJson('/v1/members/delete', ['password' => 'Guclu-sifre-2026', 'confirm' => 'SİL'])->assertOk();
        $after = $this->asMember($a)->getJson("/v1/members/messages/{$id}")->assertOk()->assertJsonPath('conversation.peer', null)->assertJsonPath('conversation.writable', false)->json();
        $this->assertTrue(collect($after['messages'])->every(fn ($msg) => $msg['deleted']));
        $this->assertSame('Tekrar merhaba', end($after['messages'])['body']);
        $this->asMember($a)->getJson('/v1/members/messages')->assertJsonPath('items.0.peer', null);
        $this->asMember($a)->postJson("/v1/members/messages/{$id}", ['body' => 'Alo'])->assertStatus(422)->assertJsonPath('code', 'km_message_closed');
    }

    public function test_limits_reports_and_moderation(): void
    {
        [, $a] = $this->member('Ayşe', 'ayse@ornek.test');
        [$mehmet, $m] = $this->member('Mehmet', 'mehmet@ornek.test');
        $mehmetName = (string) DB::table('members')->where('id', $mehmet)->value('username');
        $id = (int) $this->asMember($a)->postJson('/v1/members/messages', ['to' => $mehmetName, 'body' => 'Selam'])->json('conversation');
        $bad = (int) $this->asMember($m)->postJson("/v1/members/messages/{$id}", ['body' => 'Kaba bir söz'])->json('message.id');

        // Uzunluk ve saatlik sınır.
        $this->asMember($a)->postJson("/v1/members/messages/{$id}", ['body' => str_repeat('a', Conversations::MAX_LENGTH + 1)])->assertStatus(422);
        DB::table('messages')->insert(array_fill(0, Conversations::HOURLY, ['conversation_id' => $id, 'member_id' => DB::table('members')->where('email', 'ayse@ornek.test')->value('id'), 'body' => 'x', 'removed' => false, 'created_at' => Clock::now()]));
        $this->asMember($a)->postJson("/v1/members/messages/{$id}", ['body' => 'bir tane daha'])->assertStatus(429)->assertJsonPath('code', 'km_message_rate');

        // Şikâyet: kendi mesajı ve görmediği mesaj olmaz; aynı konuya tek açık şikâyet; metnin kopyası saklanır.
        $own = (int) DB::table('messages')->where('conversation_id', $id)->orderBy('id')->value('id');
        $this->asMember($a)->postJson('/v1/members/reports', ['type' => 'message', 'id' => $own, 'reason' => 'abuse'])->assertStatus(422);
        [, $o] = $this->member('Öteki', 'oteki@ornek.test');
        $this->asMember($o)->postJson('/v1/members/reports', ['type' => 'message', 'id' => $bad, 'reason' => 'abuse'])->assertStatus(404);
        $report = (int) $this->asMember($a)->postJson('/v1/members/reports', ['type' => 'message', 'id' => $bad, 'reason' => 'abuse', 'note' => 'Hakaret etti'])->assertCreated()->json('id');
        $this->assertSame($report, (int) $this->asMember($a)->postJson('/v1/members/reports', ['type' => 'message', 'id' => $bad, 'reason' => 'spam'])->json('id'));
        $this->asMember($a)->postJson('/v1/members/reports', ['type' => 'member', 'username' => $mehmetName, 'reason' => 'spam'])->assertCreated();
        $this->asMember($a)->postJson('/v1/members/reports', ['type' => 'olmayan', 'id' => 1, 'reason' => 'spam'])->assertStatus(422);

        // Panel: şikâyetler ve karar. İçeriği kaldır: mesaj "kaldırıldı"; üyeyi kapat: girişi kapanır.
        $this->flushHeaders();
        $h = $this->admin();
        $list = $this->getJson('/v1/admin/member-reports', $h)->assertOk()->assertJsonPath('open', 2)->json('items');
        $message = collect($list)->firstWhere('type', 'message');
        $this->assertSame(['Kaba bir söz', 'Hakaret ya da taciz', 'Hakaret etti', true], [$message['excerpt'], $message['reason_label'], $message['note'], $message['removable']]);
        $this->postJson("/v1/admin/member-reports/{$report}", ['action' => 'remove'], $h)->assertOk()->assertJsonPath('open', 1);
        $this->assertTrue((bool) DB::table('messages')->where('id', $bad)->value('removed'));
        $profile = (int) collect($list)->firstWhere('type', 'member')['id'];
        $this->postJson("/v1/admin/member-reports/{$profile}", ['action' => 'disable'], $h)->assertOk()->assertJsonPath('open', 0);
        $this->assertSame('disabled', DB::table('members')->where('id', $mehmet)->value('status'));
        $this->assertTrue(DB::table('events')->where('event_type', 'member_reports.resolved')->exists());
        $this->asMember($a)->getJson("/v1/members/messages/{$id}")->assertJsonPath('messages.1.removed', true)->assertJsonPath('messages.1.body', '');
    }
}
