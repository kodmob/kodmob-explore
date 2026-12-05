<?php

namespace Kodmob\Members\Tests;

use App\Core\Content\ContentLifecycle;
use App\Core\Content\Types;
use App\Core\Settings\SettingsService;
use App\Core\Support\Clock;
use App\Modules\Content\Backup;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kodmob\Members\MemberContent;
use Tests\Support\Portfolio\ProjectType;
use Tests\Support\Portfolio\ReferenceType;
use Tests\Support\Portfolio\ServiceType;
use Tests\Support\Taxonomy\AdType;
use Tests\Support\Taxonomy\TagType;
use Tests\Support\Taxonomy\TopicType;
use Tests\TestCase;

/**
 * Üyenin içerik girmesi (memberEntry; Modules\Members\MemberContent): yalnızca kendi kaydı, onay kuyruğu, kota,
 * kapalı alanlar, görsel sahipliği, süre dolumu, hesabı silme, yedekte sahiplik.
 */
class MemberContentTest extends TestCase
{
    private const ENV = 'blog,briefs,members';

    protected const CONTENT_TYPES = [ProjectType::class, ServiceType::class, ReferenceType::class, TopicType::class, TagType::class, AdType::class];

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

    /** Üye ve oturumu; sonraki istekler bu üyenin çereziyle. */
    private function member(string $email, bool $verified = true): int
    {
        $now = Clock::now();
        $id = (int) DB::table('members')->insertGetId([
            'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => null, 'status' => 'active', 'locale' => 'tr',
            'email_verified_at' => $verified ? $now : null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->login($id);

        return $id;
    }

    private function login(int $id): void
    {
        $token = Str::random(48);
        DB::table('member_sessions')->insert(['member_id' => $id, 'token_hash' => hash('sha256', $token), 'created_at' => Clock::now(), 'expires_at' => Clock::later('+1 day')]);
        $this->withUnencryptedCookie('km_member', $token);
    }

    private function submit(array $values, string $status = 'publish', ?int $id = null): TestResponse
    {
        $body = ['status' => $status, 'values' => $values];

        return $id ? $this->putJson("/v1/members/content/ads/{$id}?locale=tr", $body) : $this->postJson('/v1/members/content/ads?locale=tr', $body);
    }

    private function upload(): TestResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'kmimg').'.png';
        $image = imagecreatetruecolor(40, 30);
        imagepng($image, $path);

        return $this->post('/v1/members/media', ['file' => new UploadedFile($path, 'tarla.png', 'image/png', null, true), 'alt' => ''], ['Accept' => 'application/json']);
    }

    public function test_member_submits_and_panel_reviews(): void
    {
        $admin = $this->admin();
        $this->getJson('/v1/members/content/ads')->assertStatus(401);
        $this->member('veli@ornek.test', verified: false);
        $this->submit(['title' => 'Elma'])->assertStatus(403)->assertJsonPath('code', 'km_member_unverified');

        $ayse = $this->member('ayse@ornek.test');
        $this->getJson('/v1/members/content?locale=tr')->assertOk()->assertJsonPath('types.0.type', 'ads')->assertJsonPath('types.0.limit', 2)
            ->assertJsonPath('types.0.review', true);
        $this->getJson('/v1/members/content/projects')->assertStatus(404);
        // Form: üyeye kapalı alanlar (öne çıkan, başka kayda bağ, adres) yok.
        $fields = array_column($this->getJson('/v1/members/content/ads?locale=tr')->assertOk()->json('schema.fields'), 'name');
        $this->assertSame(['cover', 'topics', 'price', 'title', 'body'], $fields);

        $id = $this->submit(['title' => 'Organik elma', 'price' => '150,50', 'body' => '<p>Taze</p><script>alert(1)</script>', 'featured' => true])
            ->assertOk()->assertJsonPath('item.status', 'pending')->assertJsonPath('item.url', null)->json('item.id');
        $record = Types::get('ads')->get($id);
        $this->assertTrue($record->ownedBy('member', $ayse));
        $this->assertFalse($record->data['featured'], 'üyeye kapalı alan yazılmaz');
        $this->assertStringNotContainsString('script', $record->data['i18n']['tr']['body']);
        $this->assertSame(15050, $record->data['price']);
        $this->assertSame(0, $record->position, 'üyenin kaydı panelin sırasına girmez');
        $this->assertSame([], Types::get('ads')->publicList('tr'), 'onaysız kayıt sitede yok');

        // Panel: bildirim, listede sahip, onay.
        $this->assertDatabaseHas('notifications', ['type' => 'members.content_pending', 'title' => 'Onay bekliyor: Organik elma']);
        $row = collect($this->getJson('/v1/admin/content/ads', $admin)->assertOk()->json('items'))->firstWhere('id', $id);
        $this->assertSame(['pending', 'Ayse'], [$row['status'], $row['owner']]);
        $this->getJson("/v1/admin/content/ads/{$id}", $admin)->assertJsonPath('owner.name', 'Ayse');
        $this->postJson('/v1/admin/content/projects/1/review', ['decision' => 'approve'], $admin)->assertStatus(404);
        $this->postJson("/v1/admin/content/ads/{$id}/review", ['decision' => 'reject', 'note' => 'Görsel ekleyin.'], $admin)->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertDatabaseHas('events', ['event_type' => 'content.reviewed', 'subject_id' => $id]);

        // Üye gerekçeyi görür; panel öne çıkan yapar, üye düzenleyince korunur, onay yenilenir.
        $this->getJson('/v1/members/content/ads?locale=tr')->assertJsonPath('items.0.note', 'Görsel ekleyin.');
        Types::get('ads')->save($id, ['status' => 'rejected', 'featured' => true] + Types::get('ads')->adminItem($id));
        $this->submit(['title' => 'Organik elma', 'price' => 160], 'publish', $id)->assertOk()->assertJsonPath('item.status', 'pending')->assertJsonPath('item.note', '');
        $this->assertTrue(Types::get('ads')->get($id)->data['featured']);
        $this->assertNull(Types::get('ads')->get($id)->reviewNote);

        $item = $this->postJson("/v1/admin/content/ads/{$id}/review", ['decision' => 'approve'], $admin)->assertOk()->assertJsonPath('status', 'publish')->json();
        $this->assertEqualsWithDelta(strtotime(Clock::later('+30 days')), strtotime($item['expires_at']), 120);
        $this->assertSame(['Organik elma'], array_column(Types::get('ads')->publicList('tr'), 'title'));

        // Yayındaki kaydı düzenlemek onayı yeniler; onay kapalıysa doğrudan yayında.
        $this->submit(['title' => 'Organik elma (indirim)'], 'publish', $id)->assertJsonPath('item.status', 'pending');
        SettingsService::instance()->set(MemberContent::REVIEW, false);
        $this->submit(['title' => 'Organik elma (indirim)'], 'publish', $id)->assertJsonPath('item.status', 'publish');
        $this->submit(['title' => 'Satıldı'], 'draft', $id)->assertJsonPath('item.status', 'draft');

        // Başkasının kaydı görünmez, değişmez, silinmez.
        $this->member('mehmet@ornek.test');
        $this->getJson("/v1/members/content/ads/{$id}?locale=tr")->assertStatus(404);
        $this->submit(['title' => 'Kapıldı'], 'publish', $id)->assertStatus(404);
        $this->deleteJson("/v1/members/content/ads/{$id}")->assertStatus(404);
        $this->getJson('/v1/members/content/ads?locale=tr')->assertJsonCount(0, 'items');
    }

    public function test_quota_images_and_panel_statuses(): void
    {
        $this->member('ayse@ornek.test');
        $this->submit(['title' => 'Bir'])->assertOk();
        $this->submit(['title' => 'İki'])->assertOk();
        $this->submit(['title' => 'Üç'])->assertStatus(422)->assertJsonPath('code', 'km_member_quota');
        $draft = $this->submit(['title' => 'Üç'], 'draft')->assertOk()->json('item.id');
        $this->submit(['title' => 'Üç'], 'publish', $draft)->assertStatus(422);

        // Görsel: kendi yüklediği kullanılır (alt metni başlıktan), başkasınınki kullanılamaz; kota.
        $own = $this->upload()->assertOk()->json('image.id');
        $this->submit(['title' => 'Üç', 'cover' => $own], 'draft', $draft)->assertOk();
        $this->assertSame('Üç', DB::table('media')->where('id', $own)->value('alts') ? json_decode(DB::table('media')->where('id', $own)->value('alts'), true)['tr'] : '');
        $this->member('mehmet@ornek.test');
        $this->submit(['title' => 'Çalıntı', 'cover' => $own], 'draft')->assertStatus(422)->assertJsonPath('details.fields.cover', 'Yalnızca kendi yüklediğiniz görselleri ekleyebilirsiniz.');
        SettingsService::instance()->set(MemberContent::MEDIA_LIMIT, 1);
        $this->upload()->assertOk();
        $this->upload()->assertStatus(422)->assertJsonPath('code', 'km_member_media_quota');

        // Panelin türünde üye durumları yok; üye türünde panel de durumu seçebilir.
        $project = Types::get('projects')->save(null, ['status' => 'pending', 'i18n' => ['tr' => ['title' => 'P']]]);
        $this->assertSame('draft', Types::get('projects')->get($project)->status);
        $this->assertSame('expired', Types::get('ads')->get(Types::get('ads')->save($draft, ['status' => 'expired'] + Types::get('ads')->adminItem($draft)))->status);
    }

    public function test_expiry_account_deletion_and_backup(): void
    {
        $ayse = $this->member('ayse@ornek.test');
        SettingsService::instance()->set(MemberContent::REVIEW, false);
        $id = $this->submit(['title' => 'Armut'])->assertJsonPath('item.status', 'publish')->json('item.id');
        $this->assertCount(1, Types::get('ads')->publicList('tr'));

        // Süre dolar: listeden düşer; üye düzenleyip yeniden gönderince süre yeniden başlar.
        DB::table('contents')->where('id', $id)->update(['expires_at' => Clock::later('-1 minute')]);
        $this->assertSame(1, ContentLifecycle::expire());
        $this->assertSame('expired', Types::get('ads')->get($id)->status);
        $this->assertSame([], Types::get('ads')->publicList('tr'));
        $this->submit(['title' => 'Armut'], 'publish', $id)->assertJsonPath('item.status', 'publish');
        $this->assertGreaterThan(time() + 29 * 86400, strtotime((string) Types::get('ads')->get($id)->expiresAt));

        // Yedek: sahip e-postasının özetiyle taşınır; üye bu sitede varsa ona, yoksa sahipsiz.
        $backup = json_decode((string) json_encode((new Backup)->export()), true);
        $this->assertSame('member', $backup['content']['ads'][0]['owner']['type']);
        $this->assertArrayNotHasKey('id', $backup['content']['ads'][0]['owner']);
        (new Backup)->import($backup);
        $restored = Types::get('ads')->records(false)[0];
        $this->assertTrue($restored->ownedBy('member', $ayse));
        DB::table('members')->where('id', $ayse)->update(['email' => 'baska@ornek.test']);
        (new Backup)->import($backup);
        $this->assertNull(Types::get('ads')->records(false)[0]->ownerType);

        // Hesabı silinen üyenin kayıtları çöpe.
        DB::table('members')->where('id', $ayse)->update(['email' => 'ayse@ornek.test']);
        DB::table('contents')->where('id', Types::get('ads')->records(false)[0]->id)->update(['owner_type' => 'member', 'owner_id' => $ayse]);
        $spare = $this->upload()->assertOk()->json('image.id');
        $this->postJson('/v1/members/delete', ['confirm' => 'SİL'])->assertOk();
        $this->assertSame([], Types::get('ads')->records(false));
        // Kullanılmayan yüklemesi hemen silinir.
        $this->assertFalse(DB::table('media')->where('id', $spare)->exists());

        // Günlük görev: üyelerin iki günden eski, hiçbir kayda bağlanmamış yüklemeleri; kayıttaki ve yeni olan kalır.
        $this->member('mehmet@ornek.test');
        $used = $this->upload()->json('image.id');
        $this->submit(['title' => 'Elma', 'cover' => $used], 'draft')->assertOk();
        $old = $this->upload()->json('image.id');
        $fresh = $this->upload()->json('image.id');
        DB::table('media')->whereIn('id', [$used, $old])->update(['created_at' => Clock::later('-3 days')]);
        $this->assertSame(1, MemberContent::orphans());
        $this->assertSame([$used, $fresh], DB::table('media')->whereIn('id', [$used, $old, $fresh])->orderBy('id')->pluck('id')->map('intval')->all());
    }
}
