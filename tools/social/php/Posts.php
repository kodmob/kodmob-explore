<?php

namespace Kodmob\Social;

use App\Core\Content\MediaPayload;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\CursorQuery;
use App\Core\Http\CursorResult;
use App\Core\Http\ListQuery;
use App\Core\Http\ListResult;
use App\Core\Http\Translatable;
use App\Core\Modules;
use App\Core\Support\Clock;
use App\Modules\Account\PublicProfile;
use App\Modules\Auth\Models\User;
use App\Modules\Media\MediaLibrary;
use App\Modules\Notifications\NotificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Kodmob\Safety\Blocks;

/**
 * Sosyal (araç `social`, 6.0'dan kişiye): kişinin gönderisi (düz metin + en çok 4 görsel), beğeni, yorum. Takip yok
 * (K8): herkes aynı akışı görür (yeniden eskiye, `before` ile sayfalı). Okumak herkese açık; yazmak doğrulanmış e-posta
 * ya da telefon ister.
 *
 * - Sınırlar: kişi başına saatte 10 gönderi, 60 yorum, 30 görsel (toplam 200); gönderi 2000, yorum 1000 karakter.
 *   Görseller kişinin bu paketle yüklediği (`POST /social/images`).
 * - Engel (Engelleme ve şikâyet paketi kuruluysa): engelleşenler birbirinin gönderisine yorum yapamaz, beğenemez.
 * - Bildirim (app'in zili): yorumda gönderinin sahibine; beğenide gönderi başına saatte bir.
 * - Moderasyon: şikâyet (`post`, `comment`; Engelleme ve şikâyet) ya da yönetim (İçerik › Gönderiler): `removed` olur,
 *   akıştan kalkar; geri alınabilir.
 */
final class Posts
{
    public const MAX_LENGTH = 2000;

    public const COMMENT_LENGTH = 1000;

    public const MAX_IMAGES = 4;

    public const HOURLY = 10;

    public const COMMENTS_HOURLY = 60;

    public const IMAGES_HOURLY = 30;

    public const IMAGES_TOTAL = 200;

    public const PAGE = 20;

    /**
     * Akış: yayındaki gönderiler, yeniden eskiye, imleçle (CursorResult); `username` verilirse yalnızca o kişinin.
     *
     * @return array{items:list<array<string,mixed>>,next:?string}
     */
    public static function feed(?int $viewer, ?CursorQuery $cursor = null, string $username = '', ?string $locale = null): array
    {
        $query = DB::table('social_feed_posts as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.status', 'publish')->where('u.status', User::ACTIVE)->select('p.*');
        if ($username !== '') {
            $query->where('u.username', mb_strtolower(ltrim(trim($username), '@')));
        }
        $slice = CursorResult::fromQuery($query, $cursor ?? new CursorQuery(null, self::PAGE), ['p.id' => 'desc']);

        return ['items' => self::present($slice['items'], $viewer, $locale), 'next' => $slice['next']];
    }

    /**
     * Kişinin son gönderileri, akışa bağlantıyla (çekirdeğin herkese açık profilinde "Gönderileri" bölümü).
     *
     * @return list<array{type:string,id:int,title:string,url:string,image:?array<string,mixed>}>
     */
    public static function profileItems(int $userId, string $locale, string $feedUrl): array
    {
        $rows = DB::table('social_feed_posts')->where('user_id', $userId)->where('status', 'publish')->orderByDesc('id')->limit(12)->get(['id', 'body', 'images']);
        $username = (string) DB::table('users')->where('id', $userId)->value('username');

        return $rows->map(static function ($row) use ($locale, $feedUrl, $username) {
            $images = self::imageIds($row->images);

            return [
                'type' => 'social',
                'id' => (int) $row->id,
                'title' => mb_strimwidth(trim((string) $row->body) !== '' ? (string) $row->body : '…', 0, 80, '…'),
                'url' => $feedUrl.'?uye='.rawurlencode($username).'#gonderi-'.$row->id,
                'image' => $images ? MediaPayload::image($images[0], 'medium', $locale) : null,
            ];
        })->all();
    }

    /** Gönderinin görseli: kişinin kendi yüklemesi (Medya'da kaynağı `social`). @return array<string,mixed> */
    public static function upload(User $user, ?UploadedFile $file): array
    {
        self::guard($user, 'social_feed_posts', self::HOURLY, check: false);
        $mine = DB::table('media')->where('user_id', $user->id)->where('origin', 'social');
        if ((clone $mine)->count() >= self::IMAGES_TOTAL) {
            throw new DomainException('km_social_media_quota', sprintf('En çok %d görsel yükleyebilirsiniz. Eski gönderilerinizi silin.', self::IMAGES_TOTAL), 422);
        }
        if ($mine->where('created_at', '>=', Clock::later('-1 hour'))->count() >= self::IMAGES_HOURLY) {
            throw new DomainException('km_social_rate', 'Kısa sürede çok paylaşım yaptınız; biraz sonra yeniden deneyin.', 429);
        }
        $id = (new MediaLibrary)->storeUpload($file, 'social');
        DB::table('media')->where('id', $id)->update(['user_id' => $user->id]);
        MediaLibrary::forget($id);

        return MediaPayload::image($id, 'medium') ?? throw new DomainException('km_upload_failed', 'Dosya yüklenemedi. Tekrar deneyin.', 422);
    }

    /** @return array<string,mixed> yeni gönderi */
    public static function create(User $user, string $body, array $images): array
    {
        self::guard($user, 'social_feed_posts', self::HOURLY);
        $body = self::clean($body, self::MAX_LENGTH, 'body');
        $images = array_values(array_unique(array_map('intval', array_slice($images, 0, self::MAX_IMAGES))));
        if ($images !== [] && DB::table('media')->whereIn('id', $images)->where('user_id', $user->id)->count() !== count($images)) {
            throw ValidationException::field('images', 'Yalnızca kendi yüklediğiniz görseller eklenebilir.');
        }
        if ($body === '' && $images === []) {
            throw ValidationException::field('body', 'Bir şey yazın ya da görsel ekleyin.');
        }
        $now = Clock::now();
        $id = (int) DB::table('social_feed_posts')->insertGetId([
            'user_id' => $user->id, 'body' => $body, 'images' => $images ? json_encode($images) : null,
            'likes' => 0, 'comments' => 0, 'status' => 'publish', 'created_at' => $now, 'updated_at' => $now,
        ]);
        // Profilin "Gönderileri" bölümü tazelensin.
        PublicProfile::forget((int) $user->id);

        return self::present([DB::table('social_feed_posts')->where('id', $id)->first()], (int) $user->id)[0];
    }

    /** Sahibi siler (beğeni ve yorumlarıyla). */
    public static function delete(int $userId, int $id): void
    {
        $deleted = DB::table('social_feed_posts')->where('id', $id)->where('user_id', $userId)->delete();
        if ($deleted === 0) {
            throw new DomainException('km_post_not_found', 'Gönderi bulunamadı.', 404);
        }
        PublicProfile::forget($userId);
    }

    /** Beğen / beğeniyi geri al. @return array{liked:bool,likes:int} */
    public static function like(User $user, int $id): array
    {
        $post = self::visible($id);
        $userId = (int) $user->id;
        self::unblocked($userId, (int) $post->user_id);
        $liked = DB::table('social_feed_likes')->where('post_id', $id)->where('user_id', $userId)->exists();
        if ($liked) {
            DB::table('social_feed_likes')->where('post_id', $id)->where('user_id', $userId)->delete();
        } else {
            DB::table('social_feed_likes')->insertOrIgnore(['post_id' => $id, 'user_id' => $userId, 'created_at' => Clock::now()]);
            self::notifyLike((int) $post->user_id, $user, $id);
        }
        $likes = DB::table('social_feed_likes')->where('post_id', $id)->count();
        DB::table('social_feed_posts')->where('id', $id)->update(['likes' => $likes]);

        return ['liked' => ! $liked, 'likes' => $likes];
    }

    /**
     * Gönderinin yorumları, imleçle: ilk dilim en yeniler, `next` daha eskileri getirir ("Önceki yorumlar"); dilimin
     * içi eskiden yeniye.
     *
     * @return array{items:list<array<string,mixed>>,next:?string}
     */
    public static function comments(?int $viewer, int $id, ?CursorQuery $cursor = null): array
    {
        $post = self::visible($id);
        $query = DB::table('social_feed_comments as c')->join('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.post_id', $id)->where('c.status', 'publish')->where('u.status', User::ACTIVE)
            ->select(['c.id', 'c.user_id', 'c.body', 'c.created_at']);
        $slice = CursorResult::fromQuery($query, $cursor ?? new CursorQuery(null, 50), ['c.id' => 'desc']);
        $rows = collect(array_reverse($slice['items']));
        $cards = self::cards($rows->pluck('user_id')->all());

        return ['next' => $slice['next'], 'items' => $rows->map(static fn ($c) => [
            'id' => (int) $c->id,
            'author' => $cards[(int) $c->user_id] ?? null,
            'body' => (string) $c->body,
            'mine' => $viewer === (int) $c->user_id,
            // Yorumu yazan ya da gönderinin sahibi siler.
            'removable' => $viewer !== null && ($viewer === (int) $c->user_id || $viewer === (int) $post->user_id),
            'at' => Clock::atom((string) $c->created_at),
        ])->values()->all()];
    }

    /** @return array{comment:array<string,mixed>,comments:int} */
    public static function comment(User $user, int $id, string $body): array
    {
        $post = self::visible($id);
        $userId = (int) $user->id;
        self::unblocked($userId, (int) $post->user_id);
        self::guard($user, 'social_feed_comments', self::COMMENTS_HOURLY);
        $body = self::clean($body, self::COMMENT_LENGTH, 'body');
        if ($body === '') {
            throw ValidationException::field('body', 'Yorumunuzu yazın.');
        }
        $now = Clock::now();
        $commentId = (int) DB::table('social_feed_comments')->insertGetId(['post_id' => $id, 'user_id' => $userId, 'body' => $body, 'status' => 'publish', 'created_at' => $now]);
        $count = self::recount($id);
        if ((int) $post->user_id !== $userId) {
            (new NotificationService)->create((int) $post->user_id, 'social.comment', Translatable::of('{name} gönderinize yorum yaptı', ['name' => self::name($user)]),
                mb_substr($body, 0, 120), self::postUrl((int) $post->user_id, $id));
        }

        return [
            'comment' => ['id' => $commentId, 'author' => self::cards([$userId])[$userId] ?? null, 'body' => $body, 'mine' => true, 'removable' => true, 'at' => Clock::atom($now)],
            'comments' => $count,
        ];
    }

    /** Yorumu yazan ya da gönderinin sahibi siler. */
    public static function deleteComment(int $userId, int $commentId): void
    {
        $row = DB::table('social_feed_comments as c')->join('social_feed_posts as p', 'p.id', '=', 'c.post_id')
            ->where('c.id', $commentId)->first(['c.user_id', 'c.post_id', 'p.user_id as owner']);
        if (! $row || ((int) $row->user_id !== $userId && (int) $row->owner !== $userId)) {
            throw new DomainException('km_comment_not_found', 'Yorum bulunamadı.', 404);
        }
        DB::table('social_feed_comments')->where('id', $commentId)->delete();
        self::recount((int) $row->post_id);
    }

    /**
     * Hesap silinirken: gönderileri, yorumları, beğenileri ve gönderilerinin görselleri gider; başkasının gönderisindeki
     * sayılar düzelir. Görseller gönderilerden bulunur (Medya modülü yükleyeni bundan önce boşaltır); gönderiye
     * eklenmemiş yüklemeler Medya'nın kullanılmayan görselleriyle temizlenir.
     */
    public static function erase(int $userId): void
    {
        $touched = array_unique(array_merge(
            DB::table('social_feed_comments')->where('user_id', $userId)->pluck('post_id')->all(),
            DB::table('social_feed_likes')->where('user_id', $userId)->pluck('post_id')->all(),
        ));
        $images = [];
        foreach (DB::table('social_feed_posts')->where('user_id', $userId)->whereNotNull('images')->pluck('images') as $json) {
            array_push($images, ...self::imageIds($json));
        }
        DB::table('social_feed_comments')->where('user_id', $userId)->delete();
        DB::table('social_feed_likes')->where('user_id', $userId)->delete();
        DB::table('social_feed_posts')->where('user_id', $userId)->delete();
        foreach ($touched as $postId) {
            if (DB::table('social_feed_posts')->where('id', $postId)->exists()) {
                self::recount((int) $postId);
                DB::table('social_feed_posts')->where('id', $postId)->update(['likes' => DB::table('social_feed_likes')->where('post_id', $postId)->count()]);
            }
        }
        foreach ($images === [] ? [] : DB::table('media')->whereIn('id', array_unique($images))->where('origin', 'social')->pluck('id') as $mediaId) {
            MediaLibrary::delete((int) $mediaId);
        }
    }

    /**
     * Kişinin verisi: gönderileri ve yorumları.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    public static function personalData(int $userId): array
    {
        return [
            'posts' => DB::table('social_feed_posts')->where('user_id', $userId)->orderBy('id')->get(['id', 'body', 'images', 'likes', 'comments', 'status', 'created_at'])
                ->map(static fn ($p) => ['id' => (int) $p->id, 'body' => (string) $p->body, 'images' => count(self::imageIds($p->images)), 'likes' => (int) $p->likes,
                    'comments' => (int) $p->comments, 'status' => (string) $p->status, 'created_at' => Clock::atom((string) $p->created_at)])->all(),
            'comments' => DB::table('social_feed_comments')->where('user_id', $userId)->orderBy('id')->get(['post_id', 'body', 'status', 'created_at'])
                ->map(static fn ($c) => ['post' => (int) $c->post_id, 'body' => (string) $c->body, 'status' => (string) $c->status, 'created_at' => Clock::atom((string) $c->created_at)])->all(),
        ];
    }

    /** Engelleme ve şikâyet paketi kurulu ve açık mı (engel denetimi, şikâyet düğmesi). */
    public static function safety(): bool
    {
        return class_exists(Blocks::class) && Modules::enabled('safety');
    }

    // ------------------------------------------------------------ moderasyon (şikâyet, yönetim)

    /** @return array{excerpt:string,target:?int}|null */
    public static function reportablePost(int $id, int $reporter): ?array
    {
        $row = DB::table('social_feed_posts')->where('id', $id)->where('status', 'publish')->first(['user_id', 'body', 'images']);

        return $row ? ['excerpt' => trim((string) $row->body.(self::imageIds($row->images) ? ' [görsel: '.count(self::imageIds($row->images)).']' : '')), 'target' => (int) $row->user_id] : null;
    }

    /** @return array{excerpt:string,target:?int}|null */
    public static function reportableComment(int $id, int $reporter): ?array
    {
        $row = DB::table('social_feed_comments')->where('id', $id)->where('status', 'publish')->first(['user_id', 'body']);

        return $row ? ['excerpt' => (string) $row->body, 'target' => (int) $row->user_id] : null;
    }

    public static function setStatus(int $id, string $status): void
    {
        DB::table('social_feed_posts')->where('id', $id)->update(['status' => $status, 'updated_at' => Clock::now()]);
        PublicProfile::forget((int) DB::table('social_feed_posts')->where('id', $id)->value('user_id'));
    }

    public static function removeComment(int $id): void
    {
        $post = (int) DB::table('social_feed_comments')->where('id', $id)->value('post_id');
        DB::table('social_feed_comments')->where('id', $id)->update(['status' => 'removed']);
        if ($post > 0) {
            self::recount($post);
        }
    }

    /** @return list<array<string,mixed>> yönetim (İçerik › Gönderiler): en yeni 500, kaldırılanlar da */
    /** Yönetim listesi sayfa sayfa (`paged`): durum süzgeci ve sayıları, metinde ya da kişinin adında arama. */
    public static function adminPage(ListQuery $query): ListResult
    {
        $page = ListResult::fromQuery(
            static fn () => DB::table('social_feed_posts as p')->leftJoin('users as u', 'u.id', '=', 'p.user_id')->select('p.*'),
            $query,
            sorts: ['created_at' => 'p.id', 'likes' => 'p.likes', 'comments' => 'p.comments'],
            defaultSort: 'created_at',
            search: ['p.body', 'u.display_name', 'u.username'],
            facets: ['status' => 'p.status'],
            key: 'p.id',
        );
        $cards = self::cards(array_column($page->items, 'user_id'));

        return $page->map(static fn ($p) => [
            'id' => (int) $p->id,
            'body' => (string) $p->body,
            'images' => count(self::imageIds($p->images)),
            'author' => isset($cards[(int) $p->user_id]) ? $cards[(int) $p->user_id]['name'].' (@'.$cards[(int) $p->user_id]['username'].')' : 'Kapalı hesap',
            'likes' => (int) $p->likes,
            'comments' => (int) $p->comments,
            'status' => (string) $p->status,
            'created_at' => Clock::atom((string) $p->created_at),
        ]);
    }

    /** @return list<int> gönderilerdeki görseller (Medya'da "kullanılıyor") */
    public static function usedImages(): array
    {
        $out = [];
        foreach (DB::table('social_feed_posts')->whereNotNull('images')->pluck('images') as $json) {
            array_push($out, ...self::imageIds($json));
        }

        return $out;
    }

    /** Görselin kullanıldığı gönderiler (Medya'nın "nerede kullanılıyor"u). @return list<array<string,mixed>> */
    public static function imageUsage(int $mediaId): array
    {
        return DB::table('social_feed_posts')->where('images', 'like', '%'.$mediaId.'%')->limit(50)->get(['id', 'images'])
            ->filter(static fn ($p) => in_array($mediaId, self::imageIds($p->images), true))
            ->map(static fn ($p) => ['source' => 'Gönderi', 'title' => '#'.$p->id, 'url' => null])->values()->all();
    }

    // ------------------------------------------------------------ yardımcılar

    /**
     * @param  list<object>  $rows
     * @return list<array<string,mixed>>
     */
    private static function present(array $rows, ?int $viewer, ?string $locale = null): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn ($r) => (int) $r->id, $rows);
        $cards = self::cards(array_map(static fn ($r) => (int) $r->user_id, $rows), $locale);
        $liked = $viewer ? array_flip(DB::table('social_feed_likes')->where('user_id', $viewer)->whereIn('post_id', $ids)->pluck('post_id')->map('intval')->all()) : [];

        return array_map(static fn ($r) => [
            'id' => (int) $r->id,
            'author' => $cards[(int) $r->user_id] ?? null,
            'body' => (string) $r->body,
            'images' => array_values(array_filter(array_map(static fn (int $id) => MediaPayload::image($id, 'medium_large', $locale), self::imageIds($r->images)))),
            'likes' => (int) $r->likes,
            'comments' => (int) $r->comments,
            'liked' => isset($liked[(int) $r->id]),
            'mine' => $viewer === (int) $r->user_id,
            'at' => Clock::atom((string) $r->created_at),
        ], $rows);
    }

    /**
     * Kişinin kısa kartı: kullanıcı adı, görünen adı, fotoğrafı, profili açıksa adresi (çekirdeğin herkese açık profili;
     * e-posta ve telefon yok).
     *
     * @param  list<int>  $ids
     * @return array<int,array{id:int,name:string,username:string,avatar:?string,url:string}>
     */
    public static function cards(array $ids, ?string $locale = null): array
    {
        return PublicProfile::cards($ids, $locale);
    }

    /** @return list<int> */
    private static function imageIds(mixed $json): array
    {
        $ids = is_string($json) ? json_decode($json, true) : null;

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    private static function visible(int $id): object
    {
        return DB::table('social_feed_posts as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.id', $id)->where('p.status', 'publish')->where('u.status', User::ACTIVE)->first(['p.id', 'p.user_id'])
            ?? throw new DomainException('km_post_not_found', 'Gönderi bulunamadı.', 404);
    }

    private static function unblocked(int $userId, int $owner): void
    {
        if (self::safety() && Blocks::between($userId, $owner)) {
            throw new DomainException('km_social_blocked', 'Bu gönderiyle etkileşemiyorsunuz.', 422);
        }
    }

    /** Doğrulanmış e-posta ya da telefon; `check` ise saatlik sınır (tablonun `user_id`'siyle). */
    private static function guard(User $user, string $table, int $hourly, bool $check = true): void
    {
        if ($user->email_verified_at === null && $user->phone_verified_at === null) {
            throw new DomainException('km_social_unverified', 'Paylaşmak için önce e-posta adresinizi ya da telefonunuzu doğrulayın.', 403);
        }
        if ($check && DB::table($table)->where('user_id', $user->id)->where('created_at', '>=', Clock::later('-1 hour'))->count() >= $hourly) {
            throw new DomainException('km_social_rate', 'Kısa sürede çok paylaşım yaptınız; biraz sonra yeniden deneyin.', 429);
        }
    }

    private static function clean(string $body, int $max, string $field): string
    {
        $body = trim(preg_replace("/[^\\P{C}\n]+/u", '', str_replace("\r\n", "\n", $body)) ?? '');
        $body = preg_replace("/\n{3,}/", "\n\n", $body) ?? $body;
        if (mb_strlen($body) > $max) {
            throw ValidationException::field($field, sprintf('En çok %d karakter yazılabilir.', $max));
        }

        return $body;
    }

    private static function recount(int $postId): int
    {
        $count = DB::table('social_feed_comments')->where('post_id', $postId)->where('status', 'publish')->count();
        DB::table('social_feed_posts')->where('id', $postId)->update(['comments' => $count]);

        return $count;
    }

    private static function name(User $user): string
    {
        return (string) ($user->display_name ?: $user->username);
    }

    /** Gönderinin Akış'taki yeri, alıcının dilinde. */
    private static function postUrl(int $owner, int $postId): string
    {
        $locale = (string) DB::table('users')->where('id', $owner)->value('locale');

        return SocialModule::feedUrl($locale !== '' ? $locale : 'tr').'#gonderi-'.$postId;
    }

    /** Beğeni bildirimi gönderi başına saatte bir (kendi gönderisinde yok). */
    private static function notifyLike(int $owner, User $actor, int $postId): void
    {
        if ($owner === (int) $actor->id) {
            return;
        }
        $key = 'social-like:'.$postId;
        if (cache()->has($key)) {
            return;
        }
        cache()->put($key, true, 3600);
        (new NotificationService)->create($owner, 'social.like', Translatable::of('{name} gönderinizi beğendi', ['name' => self::name($actor)]), '', self::postUrl($owner, $postId));
    }
}
