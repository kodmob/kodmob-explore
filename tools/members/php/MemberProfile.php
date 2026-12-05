<?php

namespace Kodmob\Members;

use App\Core\Content\ContentRepository;
use App\Core\Content\Fields;
use App\Core\Content\Locales;
use App\Core\Content\MediaPayload;
use App\Core\Content\PageCache;
use App\Core\Content\Types;
use App\Core\Exceptions\ValidationException;
use App\Core\Modules;
use App\Core\Settings\SettingsService;
use App\Core\Support\Clock;
use App\Core\Support\Paths;
use App\Core\Support\SiteManifest;
use App\Core\Support\Text;
use App\Modules\Site\Render\Router;
use Illuminate\Support\Facades\DB;

/**
 * Üye profili: kullanıcı adı, telefon, avatar, "hakkında" ve projenin alanları
 * (`config/project.php` → `member_fields`; alan tanımı içerik türleriyle aynı biçim), alan başına herkese açıklık.
 *
 * - Kullanıcı adı kayıtta addan üretilir (ayse-yilmaz, çakışırsa ayse-yilmaz-2); üye değiştirebilir, eski ad
 *   `member_usernames`'te kalır ve eski profil adresi yenisine 301 ile gider.
 * - Herkese açık profil (`/uye/<kullanıcı-adı>/`, rota `member`): ad, kullanıcı adı, avatar, üyelik ayı her zaman;
 *   telefon, "hakkında" ve projenin alanları yalnızca üye açarsa. E-posta hiçbir zaman.
 * - Bölümler (K7): üyenin paylaştıkları. Üyenin girdiği içerik türleri çatıda (her tür bir bölüm; Üyelik › "Profilde
 *   kayıtları göster"); başka modül kendi bölümünü `section()` ile ekler (Sosyal: gönderiler), görünürlüğü kendi bool
 *   ayarıyla (sistem yöneticisinin takdiri). Bölümü olmayan profil arama motoruna kapalı (noindex).
 */
final class MemberProfile
{
    /** Telefon zorunlu mu (K1; varsayılan hayır). */
    public const PHONE_REQUIRED = 'members.phone_required';

    /** Profilde üyenin kayıtları (üyenin girdiği içerik türleri) görünsün mü. */
    public const SHOW_CONTENT = 'members.profile_content';

    /** Bölümün en çok öğesi. */
    public const SECTION_MAX = 60;

    /** @var array<string,array{label:string,items:\Closure,setting:?string,module:?string}> modüllerin bölümleri */
    private static array $sections = [];

    /**
     * Profile bölüm ekler (modülün boot()'unda). `$items($memberId, $locale)` üyenin bu dilde herkese açık paylaştıkları:
     * `title`, `url`, isteğe bağlı `image` (MediaPayload::image), `date`, `text` (kısa); yeniden eskiye. `$setting`: bölümün
     * görünürlüğü (bool ayar; kapalıysa bölüm hiç sorulmaz). `$module`: bölümü veren araç (kapalıyken bölüm yok).
     *
     * @param  \Closure(int,string):list<array<string,mixed>>  $items
     */
    public static function section(string $key, string $label, \Closure $items, ?string $setting = null, ?string $module = null): void
    {
        self::$sections[$key] = ['label' => $label, 'items' => $items, 'setting' => $setting, 'module' => $module];
    }

    /** Profilde olabilecek alan türleri (üyenin formu; içerik türlerinin üye formu gibi). */
    public const TYPES = ['text', 'textarea', 'url', 'int', 'select', 'multiselect', 'bool', 'date'];

    /** Kullanıcı adı olamayacak sözcükler (adres ve kimlik karışıklığı). */
    private const RESERVED = ['admin', 'yonetici', 'panel', 'api', 'kodmob', 'destek', 'support', 'root', 'sistem', 'system', 'hesap', 'account', 'uye', 'member', 'yeni', 'new'];

    private const USERNAME = '/^[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])$/';

    /**
     * Profil alanları: çatının "hakkında"sı ve projenin alanları. `public`: üye seçmeden önceki herkese açıklık.
     *
     * @return array<string,array>
     */
    public static function fields(): array
    {
        $fields = ['about' => ['type' => 'textarea', 'label' => 'Hakkında', 'max' => 1000, 'public' => true]];
        foreach ((array) config('project.member_fields', []) as $name => $field) {
            if (is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name) && is_array($field) && in_array($field['type'] ?? '', self::TYPES, true)) {
                $fields[$name] = $field + ['label' => $name, 'public' => false];
            }
        }

        return $fields;
    }

    /** Kayıtta kullanıcı adı: addan (yoksa e-postanın başından), boşsa `uye`; alınmışsa sonuna sayı. */
    public static function freeUsername(string $name, string $email = '', ?int $except = null): string
    {
        $base = substr(trim(Text::slug($name), '-'), 0, 30);
        if (strlen($base) < 3) {
            $base = substr(trim(Text::slug((string) strstr($email, '@', true)), '-'), 0, 30);
        }
        if (strlen($base) < 3 || in_array($base, self::RESERVED, true)) {
            $base = 'uye'.($base !== '' ? '-'.$base : '');
        }
        $candidate = $base;
        for ($n = 2; self::taken($candidate, $except); $n++) {
            $candidate = $base.'-'.$n;
        }

        return $candidate;
    }

    /** Hesabım için: düzenlenebilir profil ve alanların şeması. */
    public static function of(array $member): array
    {
        $row = DB::table('members')->where('id', $member['id'])->first();
        $values = self::decode($row->profile ?? null);
        $privacy = self::privacy($row);

        return [
            'username' => (string) ($row->username ?? ''),
            'phone' => (string) ($row->phone ?? ''),
            'phone_verified' => ($row->phone_verified_at ?? null) !== null,
            // SMS ile doğrulama sitede var mı (araç `sms` ayarlı; MemberPhone).
            'sms' => MemberPhone::available(),
            'phone_required' => SettingsService::instance()->bool(self::PHONE_REQUIRED),
            'avatar' => ! empty($row->avatar_id) ? MediaPayload::image((int) $row->avatar_id, 'thumbnail') : null,
            'values' => array_intersect_key($values + array_map(static fn (array $f) => Fields::blank($f), self::fields()), self::fields()),
            'privacy' => $privacy,
            'fields' => Fields::schema(self::fields()),
            'url' => self::url((string) ($row->username ?? '')),
        ];
    }

    /**
     * Profili kaydeder: kullanıcı adı, telefon, avatar (üyenin kendi yüklediği görsel), alanlar, gizlilik.
     *
     * @param  array<string,mixed>  $input
     */
    public static function save(array $member, array $input): void
    {
        $row = DB::table('members')->where('id', $member['id'])->first();
        $errors = [];
        $update = [];

        if (array_key_exists('username', $input)) {
            $username = mb_strtolower(trim((string) $input['username']));
            if ($username !== (string) $row->username) {
                if (! preg_match(self::USERNAME, $username) || in_array($username, self::RESERVED, true)) {
                    $errors['username'] = 'Kullanıcı adı 3–40 karakter olsun: küçük harf, rakam ve tire (başta ve sonda tire olmaz).';
                } elseif (self::taken($username, (int) $row->id)) {
                    $errors['username'] = 'Bu kullanıcı adı alınmış.';
                } else {
                    $update['username'] = $username;
                }
            }
        }
        if (array_key_exists('phone', $input)) {
            $phone = self::normalizePhone((string) $input['phone']);
            if ($phone === null) {
                $errors['phone'] = 'Telefonu ülke koduyla yazın, ör. +90 532 000 00 00.';
            } elseif ((string) ($row->email ?? '') === '' && $phone !== (string) $row->phone) {
                // E-postası olmayan üyede (telefonla üyelik) doğrulanmış numara tek giriş kimliği: değişirse giremez.
                $errors['phone'] = 'Telefon numarası giriş kimliğiniz; bu hesapta değiştirilemez.';
            } elseif ($phone === '' && SettingsService::instance()->bool(self::PHONE_REQUIRED)) {
                $errors['phone'] = 'Telefon numaranızı yazın.';
            } elseif ($phone !== '' && DB::table('members')->where('phone', $phone)->where('id', '<>', $row->id)->exists()) {
                $errors['phone'] = 'Bu telefon başka bir hesapta kayıtlı.';
            } elseif ($phone !== (string) $row->phone) {
                // Numara değişince doğrulaması düşer (SMS ile doğrulama Faz 3.3).
                $update += ['phone' => $phone !== '' ? $phone : null, 'phone_verified_at' => null];
            }
        }
        if (array_key_exists('avatar', $input)) {
            $avatar = Fields::imageId($input['avatar']);
            if ($avatar > 0 && $avatar !== (int) $row->avatar_id && ! DB::table('media')->where('id', $avatar)->where('member_id', $row->id)->exists()) {
                $errors['avatar'] = 'Yalnızca kendi yüklediğiniz görseli seçebilirsiniz.';
            } else {
                $update['avatar_id'] = $avatar > 0 ? $avatar : null;
            }
        }
        if (is_array($input['values'] ?? null)) {
            $values = self::decode($row->profile);
            foreach (self::fields() as $name => $field) {
                if (array_key_exists($name, $input['values'])) {
                    $values[$name] = Fields::clean($field, $input['values'][$name]);
                }
                if (! empty($field['required']) && Fields::isEmpty($values[$name] ?? null)) {
                    $errors['values.'.$name] = sprintf('%s gerekli.', $field['label']);
                }
            }
            $update['profile'] = Text::json((object) $values);
        }
        if (is_array($input['privacy'] ?? null)) {
            $privacy = self::privacy($row);
            foreach (array_keys($privacy) as $name) {
                if (array_key_exists($name, $input['privacy'])) {
                    $privacy[$name] = filter_var($input['privacy'][$name], FILTER_VALIDATE_BOOLEAN);
                }
            }
            $update['privacy'] = Text::json((object) $privacy);
        }
        if ($errors) {
            throw ValidationException::fields($errors);
        }
        if (! $update) {
            return;
        }
        DB::transaction(static function () use ($row, $update) {
            if (isset($update['username'])) {
                // Eski ad bu üyede kalır (eski adres yönlensin); yeni ad başkasının eski adıysa o kayıt bırakılır.
                DB::table('member_usernames')->where('username', $update['username'])->delete();
                if ((string) $row->username !== '') {
                    DB::table('member_usernames')->insert(['username' => (string) $row->username, 'member_id' => $row->id, 'created_at' => Clock::now()]);
                }
            }
            DB::table('members')->where('id', $row->id)->update($update + ['updated_at' => Clock::now()]);
        });
        PageCache::forget(['member.'.$row->id]);
    }

    /**
     * Herkese açık profil sayfasının verisi (Content\PageData::provide; rota `member`). Eski kullanıcı adı yeni adrese
     * yönlenir; olmayan ya da kapalı üye bulunamadı.
     *
     * @return array<string,mixed>|null
     */
    public static function page(string $username, string $locale): ?array
    {
        $username = mb_strtolower($username);
        $row = DB::table('members')->where('username', $username)->where('status', 'active')->first();
        if (! $row) {
            $moved = DB::table('member_usernames')->join('members', 'members.id', '=', 'member_usernames.member_id')
                ->where('member_usernames.username', $username)->where('members.status', 'active')->value('members.username');

            return $moved ? ['_redirect' => self::url((string) $moved, $locale)] : null;
        }
        $privacy = self::privacy($row);
        $values = self::decode($row->profile);
        $public = [];
        foreach (self::fields() as $name => $field) {
            if (! empty($privacy[$name]) && ! Fields::isEmpty($values[$name] ?? null)) {
                $public[] = ['name' => $name, 'label' => (string) $field['label'], 'value' => Fields::present($field, $values[$name], $locale)];
            }
        }
        $sections = self::sections((int) $row->id, $locale);
        $avatar = ! empty($row->avatar_id) ? MediaPayload::image((int) $row->avatar_id, 'medium', $locale) : null;
        $about = ! empty($privacy['about']) ? (string) ($values['about'] ?? '') : '';
        $since = substr((string) $row->created_at, 0, 7);

        return [
            'member' => [
                'name' => (string) $row->name,
                'username' => (string) $row->username,
                'avatar' => $avatar,
                'since' => $since,
                'about' => $about,
                'phone' => ! empty($privacy['phone']) ? (string) ($row->phone ?? '') : '',
                'fields' => array_values(array_filter($public, static fn ($f) => $f['name'] !== 'about')),
            ],
            // Bölümler (başlık + öğeler) ve hepsinin düz listesi (sunucuda bağlantılar: ListSsr iç içe listeyi yazmaz).
            'memberSections' => $sections,
            'memberItems' => array_merge(...array_map(static fn (array $s) => $s['items'], $sections ?: [['items' => []]])),
            '_tags' => ['member.'.$row->id],
            '_ssr' => 'member',
            '_head' => [
                'title' => (string) $row->name,
                'description' => $about !== '' ? mb_substr(Text::stripTags($about, true), 0, 160) : sprintf('%s (@%s)', $row->name, $row->username),
                'canonical' => self::url((string) $row->username, $locale),
                'image' => (string) ($avatar['src'] ?? ''),
                'noindex' => $sections === [],
                'type' => 'profile',
                'schema' => ['@type' => 'Person', 'name' => (string) $row->name, 'alternateName' => '@'.$row->username],
            ],
        ];
    }

    /**
     * Üyelerin kısa kartı (mesaj listesi, yorum, gönderi): adı, kullanıcı adı, küçük fotoğrafı, profil adresi. Silinmiş
     * ya da kapatılmış üye listede yoktur (çağıran "silinmiş üye" yazar).
     *
     * @param  list<int>  $ids
     * @return array<int,array{name:string,username:string,avatar:string,url:string}>
     */
    public static function cards(array $ids, ?string $locale = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('members')->whereIn('id', $ids)->where('status', 'active')->get(['id', 'name', 'username', 'avatar_id']) as $row) {
            $out[(int) $row->id] = [
                'name' => (string) $row->name,
                'username' => (string) $row->username,
                'avatar' => ! empty($row->avatar_id) ? (string) (MediaPayload::image((int) $row->avatar_id, 'thumbnail')['src'] ?? '') : '',
                'url' => self::url((string) $row->username, $locale),
            ];
        }

        return $out;
    }

    /** Profil adresi (kök göreli; derleme yoksa varsayılan). */
    public static function url(string $username, ?string $locale = null): string
    {
        if ($username === '') {
            return '';
        }
        try {
            $url = Router::load(Paths::siteRoot())?->url('member', $locale ?? Locales::default(), $username);
        } catch (\Throwable) {
            $url = null;
        }

        return $url ?? '/uye/'.rawurlencode($username).'/';
    }

    /**
     * Profilin dolu bölümleri: üyenin girdiği içerik türleri (ayar açıksa), sonra modüllerin bölümleri.
     *
     * @return list<array{key:string,label:string,items:list<array<string,mixed>>}>
     */
    private static function sections(int $memberId, string $locale): array
    {
        $settings = SettingsService::instance();
        $out = [];
        if ($settings->bool(self::SHOW_CONTENT)) {
            foreach (self::items($memberId, $locale) as $name => $items) {
                $out[] = ['key' => 'content:'.$name, 'label' => (string) (Types::get($name)?->labels()[0] ?? $name), 'items' => $items];
            }
        }
        foreach (self::$sections as $key => $section) {
            if ($section['module'] !== null && ! Modules::enabled($section['module'])) {
                continue;
            }
            if ($section['setting'] !== null && ! $settings->bool($section['setting'])) {
                continue;
            }
            $items = array_slice(array_values(($section['items'])($memberId, $locale)), 0, self::SECTION_MAX);
            if ($items !== []) {
                $out[] = ['key' => $key, 'label' => $section['label'], 'items' => $items];
            }
        }

        return $out;
    }

    /**
     * Üyenin bu dilde sitede görünen kayıtları, türe göre (yeniden eskiye, tür başına en çok 60): başlık, adres, görsel.
     *
     * @return array<string,list<array{type:string,id:int,title:string,url:string,image:?array}>>
     */
    private static function items(int $memberId, string $locale): array
    {
        $out = [];
        $router = null;
        try {
            $router = Router::load(Paths::siteRoot());
        } catch (\Throwable) {
            // Derleme yok: adressiz.
        }
        foreach (MemberContent::types() as $type) {
            $route = SiteManifest::pageRoutes()[$type->recordKind()] ?? null;
            foreach (ContentRepository::owned($type->postType(), 'member', $memberId, 60) as $record) {
                if ($record->status !== 'publish' || ! $type->visibleIn($record->data, $locale)) {
                    continue;
                }
                $item = $type->localize($record, $locale);
                $out[$type->name()][] = [
                    'type' => $type->name(),
                    'id' => $record->id,
                    'title' => (string) ($item['title'] ?? ''),
                    'url' => $router && is_string($route) && ($item['slug'] ?? '') !== '' ? (string) $router->url($route, $locale, (string) $item['slug']) : '',
                    'image' => $item['cover'] ?? $item['image'] ?? null,
                ];
            }
        }

        return array_map(static fn (array $items) => array_slice($items, 0, self::SECTION_MAX), $out);
    }

    /** @return array<string,bool> alan → herkese açık mı (telefon dahil; e-posta hiç) */
    private static function privacy(object $row): array
    {
        $saved = self::decode($row->privacy ?? null);
        $out = ['phone' => (bool) ($saved['phone'] ?? false)];
        foreach (self::fields() as $name => $field) {
            $out[$name] = (bool) ($saved[$name] ?? $field['public']);
        }

        return $out;
    }

    /** Telefon: + ve rakamlar (10–15 hane); boş ''; geçersiz null. */
    public static function normalizePhone(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        } elseif (! str_starts_with($raw, '+') && str_starts_with($digits, '0') && strlen($digits) === 11) {
            // Türkiye'nin yurt içi yazımı (0532…): ülke kodu eklenir.
            $digits = '90'.substr($digits, 1);
        }

        return strlen($digits) >= 10 && strlen($digits) <= 15 ? '+'.$digits : null;
    }

    private static function taken(string $username, ?int $except): bool
    {
        return in_array($username, self::RESERVED, true)
            || DB::table('members')->where('username', $username)->when($except !== null, static fn ($q) => $q->where('id', '<>', $except))->exists()
            || DB::table('member_usernames')->where('username', $username)->when($except !== null, static fn ($q) => $q->where('member_id', '<>', $except))->exists();
    }

    /** @return array<string,mixed> */
    private static function decode(mixed $json): array
    {
        $value = is_string($json) ? json_decode($json, true) : null;

        return is_array($value) ? $value : [];
    }
}
