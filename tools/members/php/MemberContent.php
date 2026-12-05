<?php

namespace Kodmob\Members;

use App\Core\Content\ContentIndex;
use App\Core\Content\ContentRepository;
use App\Core\Content\ContentType;
use App\Core\Content\Fields;
use App\Core\Content\Locales;
use App\Core\Content\MediaPayload;
use App\Core\Content\Record;
use App\Core\Content\Types;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Settings\SettingsService;
use App\Core\Support\Clock;
use App\Core\Support\PanelUrl;
use App\Core\Support\Paths;
use App\Core\Support\SiteManifest;
use App\Core\Support\Text;
use App\Modules\Media\MediaLibrary;
use App\Modules\Media\MediaUsage;
use App\Modules\Notifications\NotificationService;
use App\Modules\Site\Render\Router;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Üyenin içerik girmesi ("Kayıtlarım"): içerik türü `memberEntry()` ile açar (ilan, gönderi, envanter). Üye yalnızca
 * kendi kaydını görür ve değiştirir; formu türün alanlarından (`member: false` olanlar ve `post` / `slug` hariç), tek
 * dilde (sitenin o anki dili). Gönderilen kayıt panel onayına düşer (`pending`; Üyelik › "Üye kayıtları onaydan geçsin"
 * ya da türün `review`'i), onaysız türde doğrudan yayına girer. Yayındaki kaydı düzenlemek onayı yeniler (yayından
 * kalkar, onaydan sonra döner). Süresi dolan kayıt (`expired`) düzenlenip yeniden gönderilerek yenilenir.
 *
 * Sınırlar: e-postası doğrulanmış üye; tür başına yayında + bekleyen kayıt `limit`'i; görsel kotası (Üyelik ›
 * "Üye başına görsel"); görsel alanında yalnızca üyenin kendi yüklediği görseller. Üye işlemleri İşlem Geçmişi'ne
 * girmez (K9); panel bildirimi türün yetkisi olanlara.
 */
final class MemberContent
{
    public const REVIEW = 'members.review';

    public const MEDIA_LIMIT = 'members.media_limit';

    /** Üyeye kapalı alan türleri: başka kayda bağ (taslak kaydı da seçtirir), adres (başlıktan üretilir), panelin tablo ve ikon seçicisi. */
    private const CLOSED = ['post', 'slug', 'rows', 'icon'];

    /** Üyenin tür başına varsayılan kayıt sınırı (türün `limit`'i yoksa). */
    private const LIMIT = 20;

    /** @return array<string,ContentType> API adı → üyenin girebildiği tür */
    public static function types(): array
    {
        return array_filter(Types::all(), static fn (ContentType $type) => $type->memberEntry() !== null);
    }

    public static function type(string $name): ContentType
    {
        return self::types()[$name] ?? throw NotFoundException::message('Bu türde kayıt eklenemez.');
    }

    /**
     * Üyenin form alanları.
     *
     * @return array{shared:array<string,array>,localized:array<string,array>}
     */
    public static function fields(ContentType $type): array
    {
        $open = static fn (array $field) => ($field['member'] ?? true) !== false && ! in_array($field['type'], self::CLOSED, true);

        return ['shared' => array_filter($type->shared(), $open), 'localized' => array_filter($type->localized(), $open)];
    }

    /** Türün üye formu: alanlar (kategori seçenekleri o dilde), sınır, süre, onay. */
    public static function schema(array $member, ContentType $type, string $locale): array
    {
        $fields = self::fields($type);
        $schema = [];
        foreach ([...Fields::schema($fields['shared']), ...Fields::schema($fields['localized'])] as $field) {
            if ($field['type'] === 'terms') {
                $field['options'] = array_map(static fn (array $e) => ['value' => (string) $e['id'], 'label' => $e['title']],
                    ContentIndex::entries((string) ($field['postType'] ?? ''), $locale, 500));
            }
            $schema[] = array_diff_key($field, array_flip(['filter', 'member', 'postType', 'section', 'width']))
                + ['width' => $field['width'] ?? 'full'];
        }
        $entry = (array) $type->memberEntry();

        return [
            'type' => $type->name(),
            'labels' => ['plural' => $type->labels()[0], 'singular' => $type->labels()[1]],
            'fields' => $schema,
            'limit' => self::limit($type),
            'active' => ContentRepository::ownedActive($type->postType(), 'member', $member['id']),
            'days' => isset($entry['days']) ? (int) $entry['days'] : null,
            'review' => self::reviewed($type),
            'verified' => (bool) $member['verified'],
        ];
    }

    /** @return list<array> üyenin bu türdeki kayıtları (yeniden eskiye) */
    public static function list(array $member, ContentType $type, string $locale): array
    {
        $records = ContentRepository::owned($type->postType(), 'member', $member['id']);
        MediaLibrary::prime(array_merge(...array_map(static fn (Record $r) => $type->imagesOf($r->data), $records ?: [])));

        return array_map(static fn (Record $record) => self::row($type, $record, $locale), $records);
    }

    /** Düzenleme formu: üyenin alanlarının değerleri (dil alanları o dilde). */
    public static function item(array $member, ContentType $type, int $id, string $locale): array
    {
        $record = self::own($member, $type, $id);
        $fields = self::fields($type);
        $values = [];
        foreach ($fields['shared'] as $name => $field) {
            $values[$name] = self::expand($field, $record->data[$name] ?? Fields::blank($field));
        }
        foreach ($fields['localized'] as $name => $field) {
            $values[$name] = $record->data['i18n'][$locale][$name] ?? Fields::blank($field);
        }

        return self::row($type, $record, $locale) + ['values' => $values];
    }

    /**
     * Kaydeder (yeni ya da üyenin kaydı). `$input`: ['values' => [alan => değer], 'status' => 'publish' | 'draft'].
     * `publish` gönderir (onaylı türde `pending`), `draft` yayından kaldırır / taslakta tutar.
     */
    public static function save(array $member, ContentType $type, ?int $id, array $input, string $locale): array
    {
        if (! $member['verified']) {
            throw new DomainException('km_member_unverified', 'Kayıt eklemek için önce e-posta adresinizi doğrulayın.', 403);
        }
        $record = $id ? self::own($member, $type, $id) : null;
        $submit = ($input['status'] ?? 'publish') !== 'draft';
        $status = $submit ? (self::reviewed($type) ? 'pending' : 'publish') : 'draft';
        $wasActive = $record !== null && in_array($record->status, ['publish', 'pending'], true);
        if ($submit && ! $wasActive && ContentRepository::ownedActive($type->postType(), 'member', $member['id']) >= self::limit($type)) {
            throw new DomainException('km_member_quota', sprintf('En çok %d kaydınız yayında ya da onay bekliyor olabilir. Eskilerden birini yayından kaldırın.', self::limit($type)), 422);
        }

        $values = (array) ($input['values'] ?? []);
        $fields = self::fields($type);
        $old = $record->data ?? [];
        // Üyenin göremediği alanlar ve öteki dillerin metinleri olduğu gibi kalır.
        $data = ['status' => $status, 'i18n' => (array) ($old['i18n'] ?? [])];
        foreach ($type->shared() as $name => $field) {
            $data[$name] = isset($fields['shared'][$name]) && array_key_exists($name, $values) ? $values[$name] : ($old[$name] ?? Fields::blank($field));
        }
        foreach ($fields['localized'] as $name => $field) {
            $data['i18n'][$locale][$name] = $values[$name] ?? Fields::blank($field);
        }
        $languages = $record ? $type->adminLocales($old) : [];
        $data['locales'] = array_map(static fn (array $l) => ['status' => $l['status']], $languages);
        $data['locales'][$locale] = ['status' => 'publish', 'current' => true];

        self::ownImages($member, $type, $fields['shared'], $data, $old);
        $title = Text::stripTags((string) ($data['i18n'][$locale]['title'] ?? ''));
        self::fillAlts($member, $type, $fields['shared'], $data, $title);

        $id = $type->save($record?->id, $data, $record ? null : ['member', $member['id']]);
        if ($record?->reviewNote !== null) {
            ContentRepository::update($id, $type->postType(), ['review_note' => null]);
        }
        if ($status === 'pending') {
            NotificationService::notifyCapable($type->capability(), 'members.content_pending',
                sprintf('Onay bekliyor: %s', $title !== '' ? $title : $type->labels()[1]),
                sprintf('%s · %s', $type->labels()[1], $member['name']),
                PanelUrl::to('editor', ['type' => $type->name(), 'id' => $id]), 'warning', ['content_id' => $id]);
        }

        return self::row($type, $type->get($id), $locale);
    }

    /** Üyenin kaydı çöpe (panel Silinenler'den geri alabilir; çöp boşalınca kalıcı silinir). */
    public static function delete(array $member, ContentType $type, int $id): void
    {
        self::own($member, $type, $id);
        $type->delete($id);
    }

    /** Üyenin görseli: kitaplığa (kotayla), alt metni verilen metin. */
    public static function upload(array $member, ?UploadedFile $file, string $alt): array
    {
        if (! $member['verified']) {
            throw new DomainException('km_member_unverified', 'Görsel yüklemek için önce e-posta adresinizi doğrulayın.', 403);
        }
        $limit = max(0, SettingsService::instance()->int(self::MEDIA_LIMIT));
        if (DB::table('media')->where('member_id', $member['id'])->count() >= $limit) {
            throw new DomainException('km_member_media_quota', sprintf('En çok %d görsel yükleyebilirsiniz. Kullanmadığınız kayıtları silin.', $limit), 422);
        }
        $id = (new MediaLibrary)->storeUpload($file, 'member');
        DB::table('media')->where('id', $id)->update(['member_id' => $member['id']]);
        $alt = mb_substr(Text::field($alt), 0, 200);
        if ($alt !== '') {
            MediaLibrary::saveAlts($id, array_fill_keys(Locales::all(), $alt));
        }
        MediaLibrary::forget($id);

        return MediaPayload::image($id, 'medium') ?? throw new DomainException('km_upload_failed', 'Dosya yüklenemedi. Tekrar deneyin.', 422);
    }

    /** Hesabı silinen üyenin kayıtları çöpe (KVKK; görselleri kayıtlarla birlikte panelden temizlenir). */
    public static function purge(int $memberId): void
    {
        foreach (self::types() as $type) {
            foreach (ContentRepository::owned($type->postType(), 'member', $memberId, PHP_INT_MAX) as $record) {
                $type->delete($record->id);
            }
        }
        // Hiçbir yerde kullanılmayan yüklemeleri hemen; çöpteki kayıtlarınkiler çöp boşalınca (günlük görev, orphans()).
        MediaUsage::purge(PHP_INT_MAX, static fn ($q) => $q->where('member_id', $memberId), '+1 minute');
    }

    /** Üyelerin iki günden eski, hiçbir kayda bağlanmamış yüklemeleri (vazgeçilen form, boşalan çöp; kotayı tutmasın). */
    public static function orphans(): int
    {
        return MediaUsage::purge(1000, static fn ($q) => $q->whereNotNull('member_id'), '-2 days')['deleted'];
    }

    /** Görsel alanlarında yalnızca üyenin yüklediği (ya da kayıtta zaten olan) görseller. */
    private static function ownImages(array $member, ContentType $type, array $fields, array $data, array $old): void
    {
        $errors = [];
        foreach ($fields as $name => $field) {
            if (! in_array($field['type'], ['image', 'gallery'], true)) {
                continue;
            }
            $ids = array_filter(array_map(Fields::imageId(...), $field['type'] === 'image' ? [$data[$name]] : (array) $data[$name]));
            $known = array_map('intval', $field['type'] === 'image' ? [$old[$name] ?? 0] : (array) ($old[$name] ?? []));
            $foreign = array_diff($ids, $known);
            if ($foreign && DB::table('media')->whereIn('id', $foreign)->where('member_id', $member['id'])->count() !== count(array_unique($foreign))) {
                $errors[$name] = 'Yalnızca kendi yüklediğiniz görselleri ekleyebilirsiniz.';
            }
        }
        if ($errors) {
            throw ValidationException::fields($errors);
        }
    }

    /** Üyenin alt metni boş görsellerine kaydın başlığı (görselsiz alt metin panelde kaydı durdurur). */
    private static function fillAlts(array $member, ContentType $type, array $fields, array $data, string $title): void
    {
        if ($title === '') {
            return;
        }
        foreach ($fields as $name => $field) {
            if (! in_array($field['type'], ['image', 'gallery'], true)) {
                continue;
            }
            foreach (array_filter(array_map(Fields::imageId(...), $field['type'] === 'image' ? [$data[$name]] : (array) $data[$name])) as $id) {
                if (! MediaPayload::hasAlt($id) && DB::table('media')->where('id', $id)->where('member_id', $member['id'])->exists()) {
                    MediaLibrary::saveAlts($id, array_fill_keys(Locales::all(), mb_substr($title, 0, 200)));
                }
            }
        }
    }

    private static function own(array $member, ContentType $type, int $id): Record
    {
        $record = $type->find($id);
        if ($record === null || ! $record->ownedBy('member', $member['id'])) {
            throw NotFoundException::message($type->labels()[1].' bulunamadı. Silinmiş olabilir.');
        }

        return $record;
    }

    /** Listedeki satır: durum, başlık, görsel, sitedeki adresi (yayındaysa), tarihler, ret gerekçesi. */
    private static function row(ContentType $type, Record $record, string $locale): array
    {
        $l = (array) ($record->data['i18n'][$locale] ?? []);
        $title = Text::stripTags((string) ($l['title'] ?? ''));
        if ($title === '') {
            foreach ((array) ($record->data['i18n'] ?? []) as $other) {
                $title = Text::stripTags((string) ($other['title'] ?? ''));
                if ($title !== '') {
                    break;
                }
            }
        }
        $image = $type->imagesOf($record->data)[0] ?? 0;

        return [
            'id' => $record->id,
            'status' => $record->status,
            'title' => $title,
            'image' => MediaPayload::shown((int) $image, 'medium', $locale),
            'url' => $record->status === 'publish' && $type->visibleIn($record->data, $locale) ? self::url($type, $locale, (string) ($l['slug'] ?? '')) : null,
            'created_at' => Clock::atom($record->createdAt),
            'published_at' => Clock::atom($record->publishedAt),
            'expires_at' => Clock::atom($record->expiresAt),
            'modified' => Clock::atom($record->updatedAt),
            'note' => $record->status === 'rejected' ? (string) $record->reviewNote : '',
        ];
    }

    /** Görsel alanı formda önizlemeli; öteki alanlar olduğu gibi. */
    private static function expand(array $field, mixed $value): mixed
    {
        return match ($field['type']) {
            'image' => $value ? MediaPayload::image((int) $value, 'medium') : null,
            'gallery' => array_values(array_filter(array_map(static fn ($id) => MediaPayload::image((int) $id, 'medium'), (array) $value))),
            default => $value,
        };
    }

    private static function url(ContentType $type, string $locale, string $slug): ?string
    {
        $route = SiteManifest::pageRoutes()[$type->recordKind()] ?? null;
        if ($route === null || $slug === '') {
            return null;
        }
        try {
            return Router::load(Paths::siteRoot())?->url($route, $locale, $slug);
        } catch (Throwable) {
            return null;
        }
    }

    private static function limit(ContentType $type): int
    {
        return max(1, (int) ($type->memberEntry()['limit'] ?? self::LIMIT));
    }

    private static function reviewed(ContentType $type): bool
    {
        return (bool) ($type->memberEntry()['review'] ?? SettingsService::instance()->bool(self::REVIEW));
    }
}
