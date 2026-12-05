<?php

namespace Kodmob\Social\Tests;

use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Kodmob\Members\MemberProfile;
use Kodmob\Social\Posts;
use Tests\TestCase;

/**
 * Sosyal (araç `social`, Modules\Social): paylaşma, akış (herkese açık; oturumla "beğendim"), beğeni, yorum, engel,
 * sınırlar, şikâyet ve panelde kaldırma, profilin "Gönderileri" bölümü, hesabı silinen üyenin gönderileri (K9).
 */
class SocialTest extends TestCase
{
    private const ENV = 'blog,briefs,members,social';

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

    /** @return array{0:int,1:string} */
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

    private function asMember(?string $cookie): self
    {
        $this->flushHeaders();
        $this->withUnencryptedCookie('km_member', (string) $cookie);

        return $this;
    }

    public function test_post_feed_like_comment_block_and_profile(): void
    {
        [$ayse, $a] = $this->member('Ayşe', 'ayse@ornek.test');
        [$mehmet, $m] = $this->member('Mehmet', 'mehmet@ornek.test');
        [, $u] = $this->member('Yeni', 'yeni@ornek.test', false);

        // Doğrulanmamış paylaşamaz; boş gönderi olmaz; başkasının görseli eklenemez.
        $this->asMember($u)->postJson('/v1/members/social/posts', ['body' => 'Merhaba'])->assertStatus(403);
        $this->asMember($a)->postJson('/v1/members/social/posts', ['body' => '  '])->assertStatus(422);
        $foreign = (int) DB::table('media')->insertGetId(['file' => 'x.png', 'path' => '', 'mime' => 'image/png', 'sizes' => '[]', 'alts' => '{}', 'member_id' => $mehmet, 'created_at' => Clock::now()]);
        $this->asMember($a)->postJson('/v1/members/social/posts', ['body' => 'Görselli', 'images' => [$foreign]])->assertStatus(422);

        $post = (int) $this->asMember($a)->postJson('/v1/members/social/posts', ['body' => "İlk hasat\n<b>bol</b>"])->assertCreated()
            ->assertJsonPath('post.mine', true)->assertJsonPath('post.author.name', 'Ayşe')->json('post.id');
        $this->assertStringNotContainsString('<b>', (string) DB::table('social_posts')->where('id', $post)->value('body'));

        // Akış herkese açık; oturumla "beğendim".
        $this->asMember(null)->getJson('/v1/members/social/posts')->assertOk()->assertJsonPath('items.0.id', $post)->assertJsonPath('items.0.liked', false);
        $this->asMember($m)->postJson("/v1/members/social/posts/{$post}/like")->assertOk()->assertJsonPath('liked', true)->assertJsonPath('likes', 1);
        $this->asMember($m)->getJson('/v1/members/social/posts')->assertJsonPath('items.0.liked', true);
        $this->asMember($m)->postJson("/v1/members/social/posts/{$post}/like")->assertJsonPath('liked', false)->assertJsonPath('likes', 0);
        $this->asMember($m)->postJson("/v1/members/social/posts/{$post}/like")->assertJsonPath('likes', 1);
        $this->assertSame(1, DB::table('member_notifications')->where('member_id', $ayse)->where('type', 'social.like')->count(), 'beğeni bildirimi saatte bir');

        // Yorum: sahibine bildirim; yazan ya da gönderinin sahibi siler.
        $comment = $this->asMember($m)->postJson("/v1/members/social/posts/{$post}/comments", ['body' => 'Hayırlı olsun'])->assertCreated()->assertJsonPath('comments', 1)->json('comment.id');
        $this->assertSame(1, DB::table('member_notifications')->where('member_id', $ayse)->where('type', 'social.comment')->count());
        $this->asMember(null)->getJson("/v1/members/social/posts/{$post}/comments")->assertJsonPath('items.0.body', 'Hayırlı olsun')->assertJsonPath('items.0.removable', false);
        $this->asMember($a)->getJson("/v1/members/social/posts/{$post}/comments")->assertJsonPath('items.0.removable', true);
        [, $o] = $this->member('Öteki', 'oteki@ornek.test');
        $this->asMember($o)->deleteJson("/v1/members/social/comments/{$comment}")->assertStatus(404);
        $this->asMember($a)->deleteJson("/v1/members/social/comments/{$comment}")->assertOk();
        $this->assertSame(0, (int) DB::table('social_posts')->where('id', $post)->value('comments'));

        // Engel: engelleşenler yorum yapamaz, beğenemez.
        $mehmetName = (string) DB::table('members')->where('id', $mehmet)->value('username');
        $this->asMember($a)->postJson('/v1/members/blocks', ['username' => $mehmetName])->assertOk();
        $this->asMember($m)->postJson("/v1/members/social/posts/{$post}/comments", ['body' => 'Hey'])->assertStatus(422)->assertJsonPath('code', 'km_social_blocked');
        $this->asMember($m)->postJson("/v1/members/social/posts/{$post}/like")->assertStatus(422);

        // Profil: "Gönderileri" bölümü; üyenin akışı.
        $ayseName = (string) DB::table('members')->where('id', $ayse)->value('username');
        $page = MemberProfile::page($ayseName, 'tr');
        $section = collect($page['memberSections'])->firstWhere('key', 'social');
        $this->assertNotNull($section);
        $this->assertStringContainsString('?uye='.$ayseName, $section['items'][0]['url']);
        $this->asMember(null)->getJson('/v1/members/social/posts?member='.$mehmetName)->assertJsonCount(0, 'items');

        // Sahibi siler; hesabı silinenin gönderileri gider (K9).
        $second = (int) $this->asMember($a)->postJson('/v1/members/social/posts', ['body' => 'İkinci'])->json('post.id');
        $this->asMember($m)->deleteJson("/v1/members/social/posts/{$second}")->assertStatus(404);
        $this->asMember($a)->deleteJson("/v1/members/social/posts/{$second}")->assertOk();
        $this->asMember($a)->postJson('/v1/members/delete', ['password' => 'Guclu-sifre-2026', 'confirm' => 'SİL'])->assertOk();
        $this->assertSame(0, DB::table('social_posts')->count());
        $this->assertSame(0, DB::table('social_likes')->count());
    }

    public function test_limits_reports_and_panel(): void
    {
        [$ayse, $a] = $this->member('Ayşe', 'ayse@ornek.test');
        [, $m] = $this->member('Mehmet', 'mehmet@ornek.test');
        $post = (int) $this->asMember($a)->postJson('/v1/members/social/posts', ['body' => 'Reklam reklam'])->json('post.id');
        $comment = (int) $this->asMember($m)->postJson("/v1/members/social/posts/{$post}/comments", ['body' => 'Kaba yorum'])->json('comment.id');

        // Saatlik sınır.
        DB::table('social_posts')->insert(array_fill(0, Posts::HOURLY, ['member_id' => $ayse, 'body' => 'x', 'likes' => 0, 'comments' => 0, 'status' => 'publish', 'created_at' => Clock::now(), 'updated_at' => Clock::now()]));
        $this->asMember($a)->postJson('/v1/members/social/posts', ['body' => 'bir tane daha'])->assertStatus(429)->assertJsonPath('code', 'km_social_rate');

        // Şikâyet: gönderi ve yorum; kaldırılınca akıştan ve sayıdan düşer.
        $postReport = (int) $this->asMember($m)->postJson('/v1/members/reports', ['type' => 'post', 'id' => $post, 'reason' => 'spam'])->assertCreated()->json('id');
        $commentReport = (int) $this->asMember($a)->postJson('/v1/members/reports', ['type' => 'comment', 'id' => $comment, 'reason' => 'abuse'])->assertCreated()->json('id');
        $this->flushHeaders();
        $h = $this->admin();
        $this->postJson("/v1/admin/member-reports/{$commentReport}", ['action' => 'remove'], $h)->assertOk();
        $this->assertSame(0, (int) DB::table('social_posts')->where('id', $post)->value('comments'));
        $this->postJson("/v1/admin/member-reports/{$postReport}", ['action' => 'remove'], $h)->assertOk();
        $this->asMember(null)->getJson('/v1/members/social/posts')->assertJsonMissing(['id' => $post]);

        // Panel: İçerik › Gönderiler; geri al.
        $this->flushHeaders();
        $list = $this->getJson('/v1/admin/social/posts', $h)->assertOk()->json('items');
        $this->assertSame('removed', collect($list)->firstWhere('id', $post)['status']);
        $this->postJson("/v1/admin/social/posts/{$post}", ['status' => 'publish'], $h)->assertOk();
        $this->assertSame('publish', DB::table('social_posts')->where('id', $post)->value('status'));
        $this->assertTrue(DB::table('events')->where('event_type', 'social.post_updated')->exists());
    }
}
