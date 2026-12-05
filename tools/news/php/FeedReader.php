<?php

namespace Kodmob\News;

use App\Core\Exceptions\DomainException;

/**
 * Kaynağın haber listesi: RSS 2.0 / Atom (başlık, bağlantı, içerik — `content:encoded` varsa o —, özet, görsel —
 * enclosure, media:content / thumbnail ya da içerikteki ilk görsel —, kategoriler, tarih) ya da RSS'i olmayan sitenin
 * liste sayfası (seçicilerle). Haberin kendi sayfasından gövde ve görsel de seçiciyle okunur.
 *
 * Bir haber: `['title', 'link', 'html', 'image', 'categories' => list<string>, 'date' => ?'Y-m-d H:i:s']`.
 */
final class FeedReader
{
    private const MONTHS = ['ocak' => 1, 'şubat' => 2, 'mart' => 3, 'nisan' => 4, 'mayıs' => 5, 'haziran' => 6,
        'temmuz' => 7, 'ağustos' => 8, 'eylül' => 9, 'ekim' => 10, 'kasım' => 11, 'aralık' => 12];

    /** @return list<array<string,mixed>> */
    public static function feed(string $xml, string $baseUrl): array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string(ltrim($xml), 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        // Geçerli XML olan bir HTML sayfası da yüklenir: kök RSS / Atom değilse aynı uyarı.
        if ($doc === false || ! in_array($doc->getName(), ['rss', 'feed', 'RDF'], true)) {
            throw new DomainException('news_parse', 'Kaynak RSS / Atom değil (ya da bozuk). Adres bir haber sayfasıysa türü "Sayfadan oku" seçin.');
        }
        $items = [];
        if ($doc->getName() === 'RDF') {
            // RSS 1.0: haberler kökün altında, kendi ad alanında.
            foreach ($doc->children('http://purl.org/rss/1.0/')->item as $item) {
                $dc = $item->children('http://purl.org/dc/elements/1.1/');
                $content = $item->children('http://purl.org/rss/1.0/modules/content/');
                $items[] = self::item((string) $item->title, (string) $item->link, (string) ($content->encoded ?? '') ?: (string) $item->description, '', [(string) $dc->subject], (string) $dc->date, $baseUrl);
            }

            return $items;
        }
        if ($doc->getName() === 'feed') {
            foreach ($doc->entry as $entry) {
                $link = '';
                foreach ($entry->link as $l) {
                    $rel = (string) ($l['rel'] ?? 'alternate');
                    if ($rel === 'alternate' || $link === '') {
                        $link = (string) $l['href'];
                    }
                }
                $html = (string) ($entry->content ?? '') ?: (string) ($entry->summary ?? '');
                $categories = [];
                foreach ($entry->category as $c) {
                    $categories[] = (string) ($c['term'] ?? $c);
                }
                $items[] = self::item((string) $entry->title, $link, $html, self::mediaImage($entry), $categories, (string) ($entry->published ?: $entry->updated), $baseUrl);
            }

            return $items;
        }
        $channel = $doc->channel ?? $doc;
        foreach ($channel->item as $item) {
            $content = $item->children('http://purl.org/rss/1.0/modules/content/');
            $html = (string) ($content->encoded ?? '') ?: (string) $item->description;
            $image = '';
            foreach ($item->enclosure as $enclosure) {
                if (str_starts_with((string) $enclosure['type'], 'image') || preg_match('/\.(jpe?g|png|webp|gif)(\?|$)/i', (string) $enclosure['url'])) {
                    $image = (string) $enclosure['url'];
                    break;
                }
            }
            $categories = [];
            foreach ($item->category as $c) {
                $categories[] = (string) $c;
            }
            $items[] = self::item((string) $item->title, (string) ($item->link ?: $item->guid), $html, $image ?: self::mediaImage($item), $categories, (string) $item->pubDate, $baseUrl);
        }

        return $items;
    }

    /**
     * Liste sayfası: `item` her haberin kutusu; içinde `link` (bağlantı, başlık da ondan), isteğe bağlı `title`,
     * `image`, `date` (birden çok seçicinin metni birleşir: gün, ay, yıl ayrı yazılmış olabilir).
     *
     * @param  array<string,string>  $sel
     * @return list<array<string,mixed>>
     */
    public static function listPage(string $html, string $baseUrl, array $sel): array
    {
        [$dom, $xp] = self::dom($html);
        $items = [];
        foreach ($xp->query(Selector::toXPath($sel['item'] ?? '')) ?: [] as $box) {
            // Kutunun kendisi bağlantıysa (kart düzeni: <a class="kart">…</a>) o; değilse içindeki bağlantı.
            $a = $box instanceof \DOMElement && strtolower($box->nodeName) === 'a' && $box->hasAttribute('href') ? $box : self::first($xp, $sel['link'] ?? 'a', $box);
            if (! $a instanceof \DOMElement) {
                continue;
            }
            $title = trim(($sel['title'] ?? '') !== '' ? (string) self::first($xp, $sel['title'], $box)?->textContent : $a->textContent);
            $img = ($sel['image'] ?? '') !== '' ? self::first($xp, $sel['image'], $box) : null;
            $date = '';
            if (($sel['date'] ?? '') !== '') {
                foreach (explode(',', $sel['date']) as $part) {
                    $date .= ' '.trim((string) self::first($xp, trim($part), $box)?->textContent);
                }
            }
            $items[] = self::item($title, $a->getAttribute('href'), '', $img instanceof \DOMElement ? self::src($img) : '', [], $date, $baseUrl);
        }

        return $items;
    }

    /**
     * Haberin kendi sayfası: `body` seçicisinin bütün eşleşmeleri sırayla (ör. `.itemBody > p`), görsel `detail_image`
     * ya da sayfanın og:image'ı.
     *
     * @param  array<string,string>  $sel
     * @return array{html:string,image:string}
     */
    public static function detail(string $html, string $baseUrl, array $sel): array
    {
        [$dom, $xp] = self::dom($html);
        $out = '';
        if (($sel['body'] ?? '') !== '') {
            foreach ($xp->query(Selector::toXPath($sel['body'])) ?: [] as $node) {
                $out .= $dom->saveHTML($node);
            }
        }
        $image = '';
        if (($sel['detail_image'] ?? '') !== '' && ($img = self::first($xp, $sel['detail_image'])) instanceof \DOMElement) {
            $image = self::src($img);
        }
        if ($image === '') {
            $metas = $xp->query('//meta[@property="og:image" or @name="og:image" or @name="twitter:image"]');
            $og = $metas ? $metas->item(0) : null;
            $image = $og instanceof \DOMElement ? $og->getAttribute('content') : '';
        }

        return ['html' => $out, 'image' => $image !== '' ? NewsHttp::absolute($baseUrl, $image) : ''];
    }

    /** Tarih: ISO, RFC 2822 (RSS), 21.11.2026, "21 Kasım 2026" → 'Y-m-d H:i:s'; anlaşılmazsa null. */
    public static function date(string $text): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})(?:\s+(\d{1,2}):(\d{2}))?/', $text, $m)) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? sprintf('%04d-%02d-%02d %02d:%02d:00', $m[3], $m[2], $m[1], $m[4] ?? 0, $m[5] ?? 0) : null;
        }
        if (preg_match('/^(\d{1,2})\s+(\p{L}+)\s+(\d{4})/u', $text, $m) && ($month = self::MONTHS[mb_strtolower($m[2], 'UTF-8')] ?? null)) {
            return checkdate($month, (int) $m[1], (int) $m[3]) ? sprintf('%04d-%02d-%02d 00:00:00', $m[3], $month, $m[1]) : null;
        }
        $time = strtotime($text);

        return $time ? date('Y-m-d H:i:s', $time) : null;
    }

    /** @param list<string> $categories */
    private static function item(string $title, string $link, string $html, string $image, array $categories, string $date, string $baseUrl): array
    {
        $html = trim($html);
        if ($image === '' && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $html, $m)) {
            $image = $m[1];
        }

        return [
            'title' => self::text($title),
            'link' => trim($link) !== '' ? NewsHttp::absolute($baseUrl, $link) : '',
            'html' => $html,
            'image' => $image !== '' ? NewsHttp::absolute($baseUrl, $image) : '',
            'categories' => array_values(array_filter(array_map(self::text(...), $categories))),
            'date' => self::date($date),
        ];
    }

    /** Düz metin: etiketsiz, iki kez kodlanmış varlıklar da çözülmüş (`&amp;#8217;` → ’), boşluklar sade. */
    public static function text(string $value): string
    {
        $value = strip_tags($value);
        for ($i = 0; $i < 2; $i++) {
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    private static function mediaImage(\SimpleXMLElement $node): string
    {
        $media = $node->children('http://search.yahoo.com/mrss/');
        foreach ([$media->content, $media->thumbnail, $media->group?->content] as $list) {
            foreach ($list ?? [] as $m) {
                $url = (string) $m->attributes()['url'];
                $medium = (string) $m->attributes()['medium'];
                if ($url !== '' && ($medium === '' || $medium === 'image')) {
                    return $url;
                }
            }
        }

        return '';
    }

    /** @return array{0:\DOMDocument,1:\DOMXPath} */
    private static function dom(string $html): array
    {
        $dom = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return [$dom, new \DOMXPath($dom)];
    }

    private static function first(\DOMXPath $xp, string $css, ?\DOMNode $context = null): ?\DOMNode
    {
        $list = $xp->query(Selector::toXPath($css), $context);

        return $list ? $list->item(0) : null;
    }

    private static function src(\DOMElement $img): string
    {
        foreach (['data-src', 'data-lazy-src', 'src'] as $attr) {
            if (($v = trim($img->getAttribute($attr))) !== '' && ! str_starts_with($v, 'data:')) {
                return $v;
            }
        }

        return '';
    }
}
