<?php

namespace Kodmob\News\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Kodmob\News\FeedReader;
use Kodmob\News\NewsHttp;
use Kodmob\News\Selector;
use Kodmob\News\Sources;
use Tests\TestCase;

/**
 * Haber kaynakları (paket `news`): RSS'ten ve sayfadan (Tarım Orman hazır ayarı) bloga haber, kara liste,
 * kopya denetimi, temizlik (betik, gömülü tanıtım, dış görsel), kapak görseli, özet kipi ve taslak, iç ağ koruması,
 * önizleme, kaynağın yazılarını silme, yetki. Ağ Http::fake ile; alan adları sahte genel IP'ye çözülür.
 */
class NewsTest extends TestCase
{
    private const ENV = 'blog,briefs,news';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
        NewsHttp::$resolve = static fn (string $host) => $host === 'ic.example' ? ['10.0.0.5'] : ['93.184.216.34'];
    }

    protected function tearDown(): void
    {
        NewsHttp::$resolve = null;
        parent::tearDown();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
    }

    private static function png(): string
    {
        $img = imagecreatetruecolor(40, 30);
        imagefill($img, 0, 0, imagecolorallocate($img, 40, 140, 60));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private static function rss(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">
<channel><title>Tarım Haber</title>
  <item>
    <title>Çiftçi&amp;#8217;ye destek ödemesi başladı</title>
    <link>https://haber.example/destek</link>
    <pubDate>Thu, 19 Nov 2026 09:30:00 +0300</pubDate>
    <category>Tarım</category><category>Ekonomi</category>
    <enclosure url="https://haber.example/img/destek.png" type="image/png" length="100"/>
    <content:encoded><![CDATA[<p>Destek ödemeleri hesaplara yatıyor.</p><p>Bu köşe yazısını da okuyabilirsiniz: <a href="/x">X</a></p><script>alert(1)</script><p><img src="https://cdn.example/a.jpg"> İkinci paragraf.</p>]]></content:encoded>
  </item>
  <item>
    <title>Borsa günü yükselişle kapattı</title>
    <link>https://haber.example/borsa</link>
    <pubDate>Thu, 19 Nov 2026 08:00:00 +0300</pubDate>
    <category>Ekonomi</category>
    <description>Piyasalar.</description>
  </item>
  <item>
    <title>Buğday hasadı rekor</title>
    <link>https://haber.example/bugday</link>
    <pubDate>Wed, 18 Nov 2026 10:00:00 +0300</pubDate>
    <description><![CDATA[<p>Hasat bu yıl rekor seviyede.</p>]]></description>
  </item>
</channel></rss>
XML;
    }

    private function source(array $h, array $over = []): array
    {
        return $this->postJson('/v1/admin/news/sources', $over + [
            'name' => 'Tarım Haber', 'url' => 'https://haber.example/rss', 'type' => 'rss', 'content' => 'full', 'publish' => true,
            'per_run' => 5, 'blacklist' => 'Ekonomi', 'remove' => 'Bu köşe yazısını da okuyabilirsiniz',
        ], $h)->assertCreated()->json();
    }

    public function test_rss_source_creates_clean_posts_skips_blacklist_and_duplicates(): void
    {
        Http::fake([
            'haber.example/rss' => Http::response(self::rss(), 200, ['Content-Type' => 'application/rss+xml']),
            'haber.example/img/*' => Http::response(self::png(), 200, ['Content-Type' => 'image/png']),
        ]);
        $h = $this->admin();
        $source = $this->source($h);

        $result = $this->postJson("/v1/admin/news/sources/{$source['id']}/fetch", [], $h)->assertOk()->json();
        $this->assertSame(2, $result['created']);
        $this->assertSame(['blacklisted' => 1], $result['reasons']);

        $post = DB::table('posts')->where('title', 'Çiftçi’ye destek ödemesi başladı')->first();
        $this->assertNotNull($post, 'başlıktaki iki kez kodlanmış varlık çözülür');
        $this->assertSame('publish', $post->status);
        $this->assertStringContainsString('Destek ödemeleri hesaplara yatıyor.', $post->html);
        $this->assertStringContainsString('İkinci paragraf.', $post->html);
        $this->assertStringNotContainsString('<script', $post->html);
        $this->assertStringNotContainsString('köşe yazısını', $post->html, 'gömülü tanıtım paragrafı silinir');
        $this->assertStringNotContainsString('<img', $post->html, 'dış görsel gövdeden çıkar');
        $this->assertStringContainsString('Haber kaynağı:</strong> <a href="https://haber.example/destek"', $post->html);
        $this->assertGreaterThan(0, (int) $post->cover_id, 'kapak görseli Medya\'ya indi');
        $this->assertSame('Çiftçi’ye destek ödemesi başladı', json_decode((string) DB::table('media')->where('id', $post->cover_id)->value('alts'), true)['tr']);
        $this->assertStringStartsWith('2026-11-19', (string) $post->published_at);
        $this->assertDatabaseMissing('posts', ['title' => 'Borsa günü yükselişle kapattı']);
        $this->assertDatabaseHas('posts', ['title' => 'Buğday hasadı rekor', 'cover_id' => 0]);

        // İkinci çekim: hepsi zaten alınmış.
        $again = $this->postJson("/v1/admin/news/sources/{$source['id']}/fetch", [], $h)->assertOk()->json();
        $this->assertSame(0, $again['created']);
        $this->assertSame(['duplicate' => 3], $again['reasons']);
        $this->assertSame(2, DB::table('posts')->count());

        $list = $this->getJson('/v1/admin/news/sources', $h)->assertOk()->json();
        $this->assertSame(2, $list['items'][0]['posts']);
        $this->assertSame('0 yeni, 3 atlandı', $list['items'][0]['last_result']);
        $this->assertCount(2, $list['runs']);
        $this->assertDatabaseHas('events', ['event_type' => 'news.fetched', 'subject_label' => 'Tarım Haber']);

        // Kaynağın yazılarını sil: çöpe gider, kaynak kalır.
        $this->postJson("/v1/admin/news/sources/{$source['id']}/delete-posts", [], $h)->assertOk()->assertJsonPath('deleted', 2);
        $this->assertSame(0, DB::table('posts')->whereNull('deleted_at')->count());
        $this->assertDatabaseHas('news_sources', ['id' => $source['id']]);
    }

    public function test_per_run_limit_takes_newest_first(): void
    {
        Http::fake(['haber.example/rss' => Http::response(self::rss()), 'haber.example/img/*' => Http::response(self::png())]);
        $h = $this->admin();
        $source = $this->source($h, ['per_run' => 1, 'blacklist' => '']);
        $this->postJson("/v1/admin/news/sources/{$source['id']}/fetch", [], $h)->assertOk()->assertJsonPath('created', 1);
        $this->assertSame(['Çiftçi’ye destek ödemesi başladı'], DB::table('posts')->pluck('title')->all());
        $this->postJson("/v1/admin/news/sources/{$source['id']}/fetch", [], $h)->assertOk()->assertJsonPath('created', 1);
        $this->assertDatabaseHas('posts', ['title' => 'Borsa günü yükselişle kapattı']);
    }

    public function test_page_source_with_tarimorman_preset_reads_list_and_detail_as_draft_excerpt(): void
    {
        $list = '<html><body>'
            .'<div class="col arsivdt-container"><img class="card-img-top" src="/Haber/foto1.png"><a class="ellipsis-3-line" href="/Haber/101/Sut-Uretimi">Süt üretimi arttı</a>'
            .'<span class="arsivTarihGun">17</span><span class="arsivTarihAy">Kasım</span><span class="arsivTarihYil">2026</span></div>'
            .'<div class="col arsivdt-container"><a class="ellipsis-3-line" href="/Haber/102/Fidan">Fidan dağıtımı</a>'
            .'<span class="arsivTarihGun">15</span><span class="arsivTarihAy">Kasım</span><span class="arsivTarihYil">2026</span></div>'
            .'</body></html>';
        $detail = fn (string $text) => '<html><head><meta property="og:image" content="/og.png"></head><body><div class="itemBody"><p>'.$text.'</p><p>Bakanlık açıklama yaptı ve üreticilere yeni destekler duyurdu.</p><div class="reklam"><p>Reklam</p></div></div></body></html>';
        Http::fake([
            'www.tarimorman.gov.tr/haberarsivi' => Http::response($list),
            'www.tarimorman.gov.tr/Haber/101/*' => Http::response($detail('Süt üretimi yüzde 5 arttı.')),
            'www.tarimorman.gov.tr/Haber/102/*' => Http::response($detail('Fidanlar dağıtıldı.')),
            'www.tarimorman.gov.tr/*.png' => Http::response(self::png()),
        ]);
        $h = $this->admin();
        $preset = Sources::PRESETS['tarimorman'];

        // Önizleme: kaydetmez.
        $preview = $this->postJson('/v1/admin/news/test', ['name' => $preset['name'], 'url' => $preset['url'], 'type' => 'page', 'selectors' => json_encode($preset['selectors'])], $h)->assertOk()->json();
        $this->assertSame(['Süt üretimi arttı', 'Fidan dağıtımı'], array_column($preview['items'], 'title'));
        $this->assertSame('https://www.tarimorman.gov.tr/Haber/101/Sut-Uretimi', $preview['items'][0]['link']);
        $this->assertSame('2026-11-17 00:00:00', $preview['items'][0]['date']);
        $this->assertStringContainsString('Süt üretimi yüzde 5 arttı.', $preview['sample']['html']);
        $this->assertSame(0, DB::table('news_sources')->count() + DB::table('posts')->count());

        $source = $this->postJson('/v1/admin/news/sources', ['name' => $preset['name'], 'url' => $preset['url'], 'type' => 'page', 'content' => 'excerpt', 'publish' => false,
            'selectors' => json_encode($preset['selectors'])], $h)->assertCreated()->json();
        // "Her çekimde en çok" boş bırakıldı: varsayılan 5.
        $this->postJson("/v1/admin/news/sources/{$source['id']}/fetch", [], $h)->assertOk()->assertJsonPath('created', 2);

        $post = DB::table('posts')->where('title', 'Süt üretimi arttı')->first();
        $this->assertSame('draft', $post->status, 'yayınla kapalı: taslak');
        $this->assertStringContainsString('Süt üretimi yüzde 5 arttı.', $post->html);
        $this->assertStringContainsString('Haberin devamı:</strong> <a href="https://www.tarimorman.gov.tr/Haber/101/Sut-Uretimi"', $post->html);
        $this->assertStringNotContainsString('Reklam', $post->html, 'gövde seçicisi yalnızca .itemBody > p');
        $this->assertGreaterThan(0, (int) $post->cover_id, 'listedeki görsel');
        $this->assertGreaterThan(0, (int) DB::table('posts')->where('title', 'Fidan dağıtımı')->value('cover_id'), 'listede yoksa og:image');
    }

    public function test_guards_internal_addresses_bad_selectors_and_rights(): void
    {
        $h = $this->admin();
        $this->postJson('/v1/admin/news/test', ['name' => 'İç', 'url' => 'https://ic.example/rss', 'type' => 'rss'], $h)->assertStatus(422)->assertJsonPath('code', 'news_url');
        $this->postJson('/v1/admin/news/test', ['name' => 'İç', 'url' => 'http://127.0.0.1/rss', 'type' => 'rss'], $h)->assertStatus(422)->assertJsonPath('code', 'news_url');
        $this->postJson('/v1/admin/news/sources', ['name' => 'Kötü', 'url' => 'file:///etc/passwd', 'type' => 'rss'], $h)->assertStatus(422);
        $this->postJson('/v1/admin/news/sources', ['name' => 'Seçici', 'url' => 'https://haber.example/', 'type' => 'page', 'selectors' => json_encode(['item' => 'div:nth-child(2)', 'link' => 'a'])], $h)
            ->assertStatus(422)->assertJsonPath('code', 'news_selector');
        $this->postJson('/v1/admin/news/sources', ['name' => 'Eksik', 'url' => 'https://haber.example/', 'type' => 'page'], $h)->assertStatus(422)->assertJsonPath('code', 'news_selectors');

        Http::fake(['haber.example/sayfa' => Http::response('<html><body>RSS değil</body></html>')]);
        $this->postJson('/v1/admin/news/test', ['name' => 'Sayfa', 'url' => 'https://haber.example/sayfa', 'type' => 'rss'], $h)->assertStatus(422)->assertJsonPath('code', 'news_parse');

        $author = $this->as('author', 'yazar');
        $this->getJson('/v1/admin/news/sources', $author)->assertForbidden();
    }

    public function test_selector_and_date_parsing(): void
    {
        $this->assertSame('.//div[contains(concat(" ", normalize-space(@class), " "), " arsivdt-container ")]', Selector::toXPath('div.arsivdt-container'));
        $this->assertSame('.//*[contains(concat(" ", normalize-space(@class), " "), " itemBody ")]/p', Selector::toXPath('.itemBody > p'));
        $this->assertSame('.//img[@itemprop="image"] | .//*[@id="ana"]//a', Selector::toXPath('img[itemprop=image], #ana a'));
        $this->assertSame('2026-11-21 00:00:00', FeedReader::date(' 21 Kasım 2026 '));
        $this->assertSame('2026-11-21 14:05:00', FeedReader::date('21.11.2026 14:05'));
        $this->assertNull(FeedReader::date('31 Şubat 2026'));
        $this->assertSame('https://site.example/haber/1', NewsHttp::absolute('https://site.example/arsiv/liste', '../haber/1'));
        $this->assertSame('https://site.example/a.png', NewsHttp::absolute('https://site.example/x/y', '/a.png'));
        $this->assertSame('https://cdn.example/a.png', NewsHttp::absolute('https://site.example/', '//cdn.example/a.png'));
    }

    /** Kart düzeni: haber kutusunun kendisi bağlantı (<a class="kart">başlık, tarih, görsel</a>). */
    public function test_page_list_where_the_box_is_the_link(): void
    {
        $html = '<div class="grid"><a class="group block" href="/haberler/bir"><h3><strong>Birinci haber</strong></h3><p class="tarih">09 Kasım 2026</p><img src="/m/1.jpg"></a>'
            .'<a class="group block" href="/haberler/iki"><h3>İkinci haber</h3><p class="tarih">08 Kasım 2026</p></a></div>';
        $items = FeedReader::listPage($html, 'https://kurum.example/haberler', ['item' => 'a.group', 'link' => 'a', 'title' => 'h3', 'image' => 'img', 'date' => 'p.tarih']);
        $this->assertSame(['Birinci haber', 'İkinci haber'], array_column($items, 'title'));
        $this->assertSame('https://kurum.example/haberler/bir', $items[0]['link']);
        $this->assertSame('https://kurum.example/m/1.jpg', $items[0]['image']);
    }
}
