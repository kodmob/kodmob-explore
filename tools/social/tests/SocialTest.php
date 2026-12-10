<?php

namespace Kodmob\Social\Tests;

use App\Core\Security\Roles;
use App\Core\Support\Clock;
use App\Modules\Account\AccountErasure;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\TokenService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kodmob\Social\Posts;
use Tests\TestCase;

/**
 * Sosyal (araç `social`; 6.0 aşama 3g4b'den kişiye) ve Engelleme ve şikâyet paketiyle birlikteliği: paylaşma (görsel
 * dahil), akış (herkese açık; jetonla "beğendim" ve okuyan), beğeni, yorum, bildirim (app'in zili), engel, sınırlar,
 * şikâyet ve yönetimde kaldırma, kişinin verisi ve hesap silme, Sosyal 2.x'in gönderilerinin kopyalanması.
 */
class SocialTest extends TestCase
{
    private const ENV = 'blog,briefs,safety,social';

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

    public function test_post_feed_like_comment_block_and_erase(): void
    {
        [$ayse, $a] = $this->person('ayse');
        [$mehmet, $m] = $this->person('mehmet');
        [, $u] = $this->person('yeni', false);

        // Doğrulanmamış paylaşamaz; boş gönderi olmaz; başkasının görseli eklenmez.
        $this->postJson('/v1/social/posts', ['body' => 'Merhaba'], $u)->assertStatus(403)->assertJsonPath('code', 'km_social_unverified');
        $this->postJson('/v1/social/posts', ['body' => 'Merhaba'])->assertUnauthorized();
        $this->postJson('/v1/social/posts', ['body' => '  '], $a)->assertStatus(422);
        $foreign = (int) $this->post('/v1/social/images', ['file' => UploadedFile::fake()->image('tarla.jpg', 40, 30)], $m)->assertCreated()->json('image.id');
        $this->postJson('/v1/social/posts', ['body' => 'Görselli', 'images' => [$foreign]], $a)->assertStatus(422);
        $mine = (int) $this->post('/v1/social/images', ['file' => UploadedFile::fake()->image('hasat.jpg', 40, 30)], $a)->assertCreated()->json('image.id');
        $this->assertSame('social', DB::table('media')->where('id', $mine)->value('origin'));

        // Paylaşım: kontrol karakteri atılır; akış herkese açık, jetonla okuyan ve "beğendim".
        $post = (int) $this->postJson('/v1/social/posts', ['body' => "İlk hasat\u{0007}", 'images' => [$mine]], $a)->assertCreated()
            ->assertJsonPath('post.mine', true)->assertJsonPath('post.author.name', 'Ayse')->assertJsonCount(1, 'post.images')->json('post.id');
        $this->assertSame('İlk hasat', (string) DB::table('social_feed_posts')->where('id', $post)->value('body'));
        $this->getJson('/v1/social/posts')->assertOk()->assertJsonPath('items.0.id', $post)->assertJsonPath('items.0.liked', false)
            ->assertJsonPath('viewer', null)->assertJsonPath('safety', true);
        $this->getJson('/v1/social/posts', ['Authorization' => 'Bearer bozuk'])->assertOk()->assertJsonPath('viewer', null);
        $this->getJson('/v1/social/posts', $u)->assertJsonPath('viewer.username', 'yeni')->assertJsonPath('viewer.verified', false);
        $this->postJson("/v1/social/posts/{$post}/like", [], $m)->assertOk()->assertJsonPath('liked', true)->assertJsonPath('likes', 1);
        $this->getJson('/v1/social/posts', $m)->assertJsonPath('items.0.liked', true)->assertJsonPath('viewer.name', 'Mehmet');
        $this->postJson("/v1/social/posts/{$post}/like", [], $m)->assertJsonPath('liked', false)->assertJsonPath('likes', 0);
        $this->postJson("/v1/social/posts/{$post}/like", [], $m)->assertJsonPath('likes', 1);
        $this->assertSame(1, DB::table('notifications')->where('user_id', $ayse->id)->where('type', 'social.like')->where('surface', 'app')->count(), 'beğeni bildirimi saatte bir');

        // Yorum: sahibine bildirim; yazan ya da gönderinin sahibi siler, başkası silemez.
        $comment = $this->postJson("/v1/social/posts/{$post}/comments", ['body' => 'Hayırlı olsun'], $m)->assertCreated()->assertJsonPath('comments', 1)->json('comment.id');
        $note = DB::table('notifications')->where('user_id', $ayse->id)->where('type', 'social.comment')->first();
        $this->assertSame('Mehmet gönderinize yorum yaptı', $note->title);
        $this->assertStringEndsWith('#gonderi-'.$post, (string) $note->url);
        $this->getJson("/v1/social/posts/{$post}/comments")->assertJsonPath('items.0.body', 'Hayırlı olsun')->assertJsonPath('items.0.removable', false);
        $this->getJson("/v1/social/posts/{$post}/comments", $a)->assertJsonPath('items.0.removable', true);
        [, $o] = $this->person('oteki');
        $this->deleteJson("/v1/social/comments/{$comment}", [], $o)->assertNotFound();
        $this->deleteJson("/v1/social/comments/{$comment}", [], $a)->assertOk();
        $this->assertSame(0, (int) DB::table('social_feed_posts')->where('id', $post)->value('comments'));

        // Engel (Engelleme ve şikâyet): engelleşenler yorum yapamaz, beğenemez.
        $this->postJson('/v1/blocks', ['username' => 'mehmet'], $a)->assertOk();
        $this->postJson("/v1/social/posts/{$post}/comments", ['body' => 'Hey'], $m)->assertStatus(422)->assertJsonPath('code', 'km_social_blocked');
        $this->postJson("/v1/social/posts/{$post}/like", [], $m)->assertStatus(422);
        $this->deleteJson('/v1/blocks/mehmet', [], $a)->assertOk();

        // Kişinin gönderileri (profildeki bağlantı); sahibi siler, başkası silemez.
        $this->getJson('/v1/social/posts?user=mehmet')->assertJsonCount(0, 'items');
        $this->getJson('/v1/social/posts?user=@ayse')->assertJsonCount(1, 'items');
        $this->assertStringContainsString('?uye=ayse#gonderi-'.$post, Posts::profileItems((int) $ayse->id, 'tr', '/akis/')[0]['url']);
        $second = (int) $this->postJson('/v1/social/posts', ['body' => 'İkinci'], $a)->json('post.id');
        $this->deleteJson("/v1/social/posts/{$second}", [], $m)->assertNotFound();
        $this->deleteJson("/v1/social/posts/{$second}", [], $a)->assertOk();

        // Kişinin verisi; hesabı silinince gönderileri, yorumları, beğenileri ve görselleri gider, sayılar düzelir.
        $this->assertSame('İlk hasat', $this->getJson('/v1/me/export', $a)->assertOk()->json('modules.posts.0.body'));
        $mehmetPost = (int) $this->postJson('/v1/social/posts', ['body' => 'Mehmet yazdı'], $m)->json('post.id');
        $this->postJson("/v1/social/posts/{$mehmetPost}/comments", ['body' => 'Ayşe yorumu'], $a)->assertCreated();
        $this->postJson("/v1/social/posts/{$mehmetPost}/like", [], $a)->assertOk();
        AccountErasure::purge($ayse);
        $this->assertSame(0, DB::table('social_feed_posts')->where('user_id', $ayse->id)->count());
        $this->assertSame([0, 0], array_values((array) DB::table('social_feed_posts')->where('id', $mehmetPost)->first(['likes', 'comments'])));
        $this->assertFalse(DB::table('media')->where('id', $mine)->exists());
        unset($mehmet);
    }

    public function test_limits_reports_and_moderation(): void
    {
        [$ayse, $a] = $this->person('ayse');
        [, $m] = $this->person('mehmet');
        $admin = $this->admin();
        $post = (int) $this->postJson('/v1/social/posts', ['body' => 'Kaba bir gönderi'], $a)->json('post.id');
        $comment = (int) $this->postJson("/v1/social/posts/{$post}/comments", ['body' => 'Kaba bir yorum'], $m)->json('comment.id');

        // Saatlik sınır.
        DB::table('social_feed_posts')->insert(array_fill(0, Posts::HOURLY, ['user_id' => $ayse->id, 'body' => 'x', 'status' => 'removed', 'created_at' => Clock::now(), 'updated_at' => Clock::now()]));
        $this->postJson('/v1/social/posts', ['body' => 'bir tane daha'], $a)->assertStatus(429)->assertJsonPath('code', 'km_social_rate');

        // Şikâyet (Engelleme ve şikâyet): gönderi ve yorum; yönetimde içeriği kaldır.
        $postReport = (int) $this->postJson('/v1/reports', ['type' => 'post', 'id' => $post, 'reason' => 'spam'], $m)->assertCreated()->json('id');
        $commentReport = (int) $this->postJson('/v1/reports', ['type' => 'comment', 'id' => $comment, 'reason' => 'abuse'], $a)->assertCreated()->json('id');
        $this->postJson('/v1/reports', ['type' => 'post', 'id' => $post, 'reason' => 'spam'], $a)->assertStatus(422);
        $this->postJson("/v1/admin/reports/{$commentReport}", ['action' => 'remove'], $admin)->assertOk();
        $this->assertSame(0, (int) DB::table('social_feed_posts')->where('id', $post)->value('comments'));
        $this->postJson("/v1/admin/reports/{$postReport}", ['action' => 'remove'], $admin)->assertOk();
        $this->getJson('/v1/social/posts')->assertJsonMissing(['id' => $post]);
        $this->getJson("/v1/social/posts/{$post}/comments")->assertNotFound();

        // Yönetim: İçerik › Gönderiler; geri al.
        $row = collect($this->getJson('/v1/admin/social/posts', $admin)->assertOk()->json('items'))->firstWhere('id', $post);
        $this->assertSame(['removed', 'Ayse (@ayse)'], [$row['status'], $row['author']]);
        $this->postJson("/v1/admin/social/posts/{$post}", ['status' => 'publish'], $admin)->assertOk();
        $this->assertSame('publish', DB::table('social_feed_posts')->where('id', $post)->value('status'));
        $this->assertTrue(DB::table('events')->where('event_type', 'social.post_updated')->exists());
        $this->getJson('/v1/admin/social/posts', $m)->assertForbidden();
    }

    public function test_copy_from_site_membership(): void
    {
        if (! Schema::hasTable('member_moves')) {
            $this->markTestSkipped('Kişiye taşıma tablosu yok');
        }
        [$ayse] = $this->person('ayse');
        [$ali] = $this->person('ali');
        Schema::create('social_posts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('member_id');
            $table->text('body');
            $table->text('images')->nullable();
            $table->unsignedInteger('likes')->default(0);
            $table->unsignedInteger('comments')->default(0);
            $table->string('status', 12)->default('publish');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
        Schema::create('social_likes', function (Blueprint $table) {
            $table->unsignedBigInteger('post_id');
            $table->unsignedBigInteger('member_id');
            $table->dateTime('created_at');
        });
        Schema::create('social_comments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('post_id');
            $table->unsignedBigInteger('member_id');
            $table->text('body');
            $table->string('status', 12)->default('publish');
            $table->dateTime('created_at');
        });
        $now = Clock::now();
        DB::table('member_moves')->insert([
            ['member_id' => 11, 'user_id' => $ayse->id, 'how' => 'merged', 'created_at' => $now],
            ['member_id' => 12, 'user_id' => $ali->id, 'how' => 'created', 'created_at' => $now],
        ]);
        $post = ['body' => 'metin', 'images' => null, 'likes' => 9, 'comments' => 9, 'status' => 'publish', 'created_at' => $now, 'updated_at' => $now];
        DB::table('social_posts')->insert([['id' => 7, 'member_id' => 11] + $post, ['id' => 8, 'member_id' => 13] + $post, ['id' => 9, 'member_id' => 12, 'status' => 'removed'] + $post]);
        DB::table('social_likes')->insert([
            ['post_id' => 7, 'member_id' => 12, 'created_at' => $now], ['post_id' => 7, 'member_id' => 13, 'created_at' => $now], ['post_id' => 8, 'member_id' => 11, 'created_at' => $now],
        ]);
        DB::table('social_comments')->insert([
            ['id' => 31, 'post_id' => 7, 'member_id' => 12, 'body' => 'Ali yorumu', 'status' => 'publish', 'created_at' => $now],
            ['id' => 32, 'post_id' => 7, 'member_id' => 13, 'body' => 'Taşınmamış', 'status' => 'publish', 'created_at' => $now],
            ['id' => 33, 'post_id' => 7, 'member_id' => 11, 'body' => 'Kaldırılmış', 'status' => 'removed', 'created_at' => $now],
        ]);
        $migration = require dirname(__DIR__).'/database/migrations/2026_12_10_000700_create_social_feed_tables.php';
        $migration->down();
        $migration->up();

        // Kimlikler korunur; taşınmamış üyenin gönderisi, yorumu ve beğenisi kopyalanmaz; sayılar kopyalananlarla.
        $this->assertSame([7 => $ayse->id, 9 => $ali->id], DB::table('social_feed_posts')->orderBy('id')->pluck('user_id', 'id')->map(static fn ($id) => (int) $id)->all());
        $this->assertSame([1, 1, 'removed'], [(int) DB::table('social_feed_posts')->where('id', 7)->value('likes'), (int) DB::table('social_feed_posts')->where('id', 7)->value('comments'),
            DB::table('social_feed_posts')->where('id', 9)->value('status')]);
        $this->assertSame([31, 33], DB::table('social_feed_comments')->orderBy('id')->pluck('id')->map(static fn ($id) => (int) $id)->all());
        $this->assertGreaterThan(9, (int) DB::table('social_feed_posts')->insertGetId(['user_id' => $ali->id, 'body' => 'yeni', 'status' => 'publish', 'created_at' => $now, 'updated_at' => $now]));
        Schema::drop('social_comments');
        Schema::drop('social_likes');
        Schema::drop('social_posts');
    }
}
