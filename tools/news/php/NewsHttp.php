<?php

namespace Kodmob\News;

use App\Core\Exceptions\DomainException;
use Illuminate\Support\Facades\Http;

/**
 * Kaynaktan güvenli okuma: yalnızca http(s), iç ağ adresine (ve oraya yönlenmeye) gidilmez, boyut ve süre sınırlı.
 * Testte alan adı çözücüsü değiştirilebilir (`$resolve`); istekler Http::fake ile taklit edilir.
 */
final class NewsHttp
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const IMAGE_BYTES = 10 * 1024 * 1024;

    /** @var (\Closure(string):list<string>)|null alan adı → IP'ler (null: gerçek DNS) */
    public static ?\Closure $resolve = null;

    /** Adresin içeriği (metin ya da görsel baytları). */
    public static function get(string $url, int $max = self::MAX_BYTES): string
    {
        self::assertPublic($url);
        try {
            $response = Http::withHeaders(['User-Agent' => 'Kodmob/1.0 haber okuyucu (+'.config('app.url').')', 'Accept' => '*/*'])
                ->timeout(20)->connectTimeout(10)
                ->withOptions(['allow_redirects' => ['max' => 3, 'on_redirect' => static fn ($request, $response, $uri) => self::assertPublic((string) $uri)]])
                ->get($url);
        } catch (DomainException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new DomainException('news_fetch', 'Kaynağa ulaşılamadı: '.mb_substr($e->getMessage(), 0, 160));
        }
        if (! $response->successful()) {
            throw new DomainException('news_fetch', 'Kaynak yanıt vermedi (HTTP '.$response->status().').');
        }
        $body = $response->body();
        if (strlen($body) > $max) {
            throw new DomainException('news_too_large', 'Kaynak çok büyük ('.round(strlen($body) / 1048576, 1).' MB).');
        }

        return $body;
    }

    public static function assertPublic(string $url): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new DomainException('news_url', 'Geçerli bir adres yazın (https://…).');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (self::$resolve ? (self::$resolve)($host) : (gethostbynamel($host) ?: []));
        if (! $ips) {
            throw new DomainException('news_url', 'Adres çözümlenemedi: '.$host);
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new DomainException('news_url', 'İç ağ adreslerinden haber çekilmez.');
            }
        }
    }

    /** Sayfadaki göreli adresi tam adrese çevirir (`/haber/1`, `../a`, `//cdn…`). */
    public static function absolute(string $base, string $href): string
    {
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($href === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return $href;
        }
        $p = parse_url($base);
        $root = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');
        if (str_starts_with($href, '//')) {
            return ($p['scheme'] ?? 'https').':'.$href;
        }
        if (str_starts_with($href, '/')) {
            return $root.$href;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/') ?: '/';
        $parts = [];
        foreach (explode('/', $dir.$href) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '.') {
                $parts[] = $seg;
            }
        }

        return $root.'/'.ltrim(implode('/', $parts), '/');
    }
}
