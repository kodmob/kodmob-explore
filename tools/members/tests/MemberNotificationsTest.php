<?php

namespace Kodmob\Members\Tests;

use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kodmob\Members\MemberNotifications;
use Tests\TestCase;

/** Üyenin bildirimleri (Faz 3.3, MemberNotifications): liste, okunmadı sayısı, okundu say; yalnızca kendi bildirimi. */
class MemberNotificationsTest extends TestCase
{
    private const ENV = 'blog,briefs,members';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
        $this->withCredentials();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    private function member(string $email): int
    {
        $now = Clock::now();
        $id = (int) DB::table('members')->insertGetId(['name' => 'Üye', 'email' => $email, 'username' => Str::before($email, '@'), 'status' => 'active', 'locale' => 'tr', 'created_at' => $now, 'updated_at' => $now]);
        $token = Str::random(48);
        DB::table('member_sessions')->insert(['member_id' => $id, 'token_hash' => hash('sha256', $token), 'created_at' => $now, 'expires_at' => Clock::later('+1 day')]);
        $this->withUnencryptedCookie('km_member', $token);

        return $id;
    }

    public function test_list_unread_and_mark_read(): void
    {
        $other = $this->member('mehmet@ornek.test');
        $ayse = $this->member('ayse@ornek.test');
        MemberNotifications::notify($ayse, 'content.approved', 'Kaydınız yayında', 'Kuru incir', '/hesap/');
        MemberNotifications::notify($ayse, 'social.comment', 'Yeni yorum', 'Ali: güzel', 'https://kotu.example/');
        MemberNotifications::notify($other, 'social.like', 'Beğeni', '');

        $this->getJson('/v1/members/me')->assertJsonPath('unread', 2);
        $list = $this->getJson('/v1/members/notifications')->assertOk()->assertJsonPath('unread', 2)->json('items');
        $this->assertSame(['Yeni yorum', 'Kaydınız yayında'], array_column($list, 'title'));
        $this->assertSame('', $list[0]['url'], 'site dışı adres yazılmaz');

        // Başkasının bildirimi okundu sayılamaz; tek tek ve hepsi.
        $foreign = (int) DB::table('member_notifications')->where('member_id', $other)->value('id');
        $this->postJson('/v1/members/notifications/read', ['id' => $foreign])->assertOk()->assertJsonPath('unread', 2);
        $this->assertNull(DB::table('member_notifications')->where('id', $foreign)->value('read_at'));
        $this->postJson('/v1/members/notifications/read', ['id' => $list[1]['id']])->assertOk()->assertJsonPath('unread', 1);
        $this->postJson('/v1/members/notifications/read')->assertOk()->assertJsonPath('unread', 0);

        // Okunanlar 90 günde silinir; okunmayan kalır.
        DB::table('member_notifications')->update(['created_at' => Clock::later('-100 days')]);
        MemberNotifications::prune();
        $this->assertSame([$other], DB::table('member_notifications')->pluck('member_id')->map('intval')->all());

        // Hesap silinince bildirimleri de gider.
        DB::table('members')->where('id', $other)->delete();
        $this->assertSame(0, DB::table('member_notifications')->count());
    }
}
