<?php

namespace Kodmob\Social;

use App\Core\Content\MediaPayload;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;
use Kodmob\Members\MemberBlocks;
use Kodmob\Members\MemberNotifications;
use Kodmob\Members\MemberProfile;

/**
 * Sosyal (araç `social`): üyenin gönderisi (düz metin + en çok 4 görsel), beğeni, yorum. Takip yok (K8): herkes aynı
 * akışı görür (yeniden eskiye, `before` ile sayfalı). Okumak herkese açık; yazmak doğrulanmış e-posta ister.
 *
 * - Sınırlar: üye başına saatte 10 gönderi, 60 yorum; gönderi 2000, yorum 1000 karakter. Görseller üyenin kendi
 *   yüklediği (Hesabım'daki kota).
 * - Engel (Members\MemberBlocks): engelleşenler birbirinin gönderisine yorum yapamaz, beğenemez.
 * - Bildirim: yorumda gönderinin sahibine; beğenide gönderi başına saatte bir.
 * - Moderasyon: şikâyet (MemberReports `post`, `comment`) ya da panel (İçerik › Gönderiler): `removed` olur, akıştan
 *   kalkar; geri alınabilir.
 */
final class Posts
{
    public const MAX_LENGTH = 2000;

    public const COMMENT_LENGTH = 1000;

    public const MAX_IMAGES = 4;

    public const HOURLY = 10;

    public const COMMENTS_HOURLY = 60;

    public const PAGE = 20;

    /**
     * Akış: yayındaki gönderiler (yeniden eskiye); `member` yalnızca o üyenin.
     *
     * @return array{items:list<array<string,mixed>>,more:bool}
     */
    public static function feed(?int $viewer, int $before = 0, string $username = '', ?string $locale = null): array
    {
        $query = DB::table('social_posts as p')->join('members as m', 'm.id', '=', 'p.member_id')
            ->where('p.status', 'publish')->where('m.status', 'active');
        if ($before > 0) {
            $query->where('p.id', '<', $before);
        }
        if ($username !== '') {
            $query->where('m.username', mb_strtolower(ltrim($username, '@')));
        }
        $rows = $query->orderByDesc('p.id')->limit(self::PAGE + 1)->get(['p.*']);
        $more = $rows->count() > self::PAGE;

        return ['items' => self::present($rows->take(self::PAGE)->all(), $viewer, $locale), 'more' => $more];
    }

    /**
     * Profilin "Gönderileri" bölümü (MemberProfile::section): son gönderiler, akışa bağlantıyla.
     *
     * @return list<array{type:string,id:int,title:string,url:string,image:?array<string,mixed>}>
     */
    public static function profileItems(int $memberId, string $locale, string $feedUrl): array
    {
        $rows = DB::table('social_posts')->where('member_id', $memberId)->where('status', 'publish')->orderByDesc('id')->limit(12)->get(['id', 'body', 'images']);
        $username = (string) DB::table('members')->where('id', $memberId)->value('username');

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

    /** @return array<string,mixed> yeni gönderi */
    public static function create(array $member, string $body, array $images): array
    {
        self::guard($member, 'social_posts', self::HOURLY);
        $body = self::clean($body, self::MAX_LENGTH, 'body');
        $images = array_values(array_unique(array_map('intval', array_slice($images, 0, self::MAX_IMAGES))));
        if ($images !== [] && DB::table('media')->whereIn('id', $images)->where('member_id', $member['id'])->count() !== count($images)) {
            throw ValidationException::field('images', 'Yalnızca kendi yüklediğiniz görseller eklenebilir.');
        }
        if ($body === '' && $images === []) {
            throw ValidationException::field('body', 'Bir şey yazın ya da görsel ekleyin.');
        }
        $now = Clock::now();
        $id = (int) DB::table('social_posts')->insertGetId([
            'member_id' => $member['id'], 'body' => $body, 'images' => $images ? json_encode($images) : null,
            'likes' => 0, 'comments' => 0, 'status' => 'publish', 'created_at' => $now, 'updated_at' => $now,
        ]);

        return self::present([DB::table('social_posts')->where('id', $id)->first()], (int) $member['id'])[0];
    }

    /** Sahibi siler (beğeni ve yorumlarıyla). */
    public static function delete(int $memberId, int $id): void
    {
        $deleted = DB::table('social_posts')->where('id', $id)->where('member_id', $memberId)->delete();
        if ($deleted === 0) {
            throw new DomainException('km_post_not_found', 'Gönderi bulunamadı.', 404);
        }
    }

    /** Beğen / beğeniyi geri al. @return array{liked:bool,likes:int} */
    public static function like(array $member, int $id): array
    {
        $post = self::visible($id);
        $memberId = (int) $member['id'];
        if (MemberBlocks::between($memberId, (int) $post->member_id)) {
            throw new DomainException('km_social_blocked', 'Bu gönderiyle etkileşemiyorsunuz.', 422);
        }
        $liked = DB::table('social_likes')->where('post_id', $id)->where('member_id', $memberId)->exists();
        if ($liked) {
            DB::table('social_likes')->where('post_id', $id)->where('member_id', $memberId)->delete();
        } else {
            DB::table('social_likes')->insertOrIgnore(['post_id' => $id, 'member_id' => $memberId, 'created_at' => Clock::now()]);
            self::notifyOnce((int) $post->member_id, $memberId, $id, 'social.like', sprintf('%s gönderinizi beğendi', $member['name']), '');
        }
        $likes = DB::table('social_likes')->where('post_id', $id)->count();
        DB::table('social_posts')->where('id', $id)->update(['likes' => $likes]);

        return ['liked' => ! $liked, 'likes' => $likes];
    }

    /** @return list<array<string,mixed>> gönderinin yorumları (eskiden yeniye, en çok 200) */
    public static function comments(?int $viewer, int $id): array
    {
        $post = self::visible($id);
        $rows = DB::table('social_comments as c')->join('members as m', 'm.id', '=', 'c.member_id')
            ->where('c.post_id', $id)->where('c.status', 'publish')->where('m.status', 'active')
            ->orderBy('c.id')->limit(200)->get(['c.id', 'c.member_id', 'c.body', 'c.created_at']);
        $cards = MemberProfile::cards($rows->pluck('member_id')->all());

        return $rows->map(static fn ($c) => [
            'id' => (int) $c->id,
            'author' => $cards[(int) $c->member_id] ?? null,
            'body' => (string) $c->body,
            'mine' => $viewer === (int) $c->member_id,
            // Yorumu yazan ya da gönderinin sahibi siler.
            'removable' => $viewer !== null && ($viewer === (int) $c->member_id || $viewer === (int) $post->member_id),
            'at' => Clock::atom((string) $c->created_at),
        ])->all();
    }

    /** @return array{comment:array<string,mixed>,comments:int} */
    public static function comment(array $member, int $id, string $body): array
    {
        $post = self::visible($id);
        $memberId = (int) $member['id'];
        if (MemberBlocks::between($memberId, (int) $post->member_id)) {
            throw new DomainException('km_social_blocked', 'Bu gönderiyle etkileşemiyorsunuz.', 422);
        }
        self::guard($member, 'social_comments', self::COMMENTS_HOURLY);
        $body = self::clean($body, self::COMMENT_LENGTH, 'body');
        if ($body === '') {
            throw ValidationException::field('body', 'Yorumunuzu yazın.');
        }
        $now = Clock::now();
        $commentId = (int) DB::table('social_comments')->insertGetId(['post_id' => $id, 'member_id' => $memberId, 'body' => $body, 'status' => 'publish', 'created_at' => $now]);
        $count = self::recount($id);
        if ((int) $post->member_id !== $memberId) {
            MemberNotifications::notify((int) $post->member_id, 'social.comment', sprintf('%s gönderinize yorum yaptı', $member['name']), mb_substr($body, 0, 120));
        }

        return [
            'comment' => ['id' => $commentId, 'author' => MemberProfile::cards([$memberId])[$memberId] ?? null, 'body' => $body, 'mine' => true, 'removable' => true, 'at' => Clock::atom($now)],
            'comments' => $count,
        ];
    }

    /** Yorumu yazan ya da gönderinin sahibi siler. */
    public static function deleteComment(int $memberId, int $commentId): void
    {
        $row = DB::table('social_comments as c')->join('social_posts as p', 'p.id', '=', 'c.post_id')
            ->where('c.id', $commentId)->first(['c.member_id', 'c.post_id', 'p.member_id as owner']);
        if (! $row || ((int) $row->member_id !== $memberId && (int) $row->owner !== $memberId)) {
            throw new DomainException('km_comment_not_found', 'Yorum bulunamadı.', 404);
        }
        DB::table('social_comments')->where('id', $commentId)->delete();
        self::recount((int) $row->post_id);
    }

    // ------------------------------------------------------------ moderasyon (MemberReports, panel)

    /** @return array{excerpt:string,target:?int}|null */
    public static function reportablePost(int $id, int $reporter): ?array
    {
        $row = DB::table('social_posts')->where('id', $id)->where('status', 'publish')->first(['member_id', 'body', 'images']);

        return $row ? ['excerpt' => trim((string) $row->body.(self::imageIds($row->images) ? ' [görsel: '.count(self::imageIds($row->images)).']' : '')), 'target' => (int) $row->member_id] : null;
    }

    /** @return array{excerpt:string,target:?int}|null */
    public static function reportableComment(int $id, int $reporter): ?array
    {
        $row = DB::table('social_comments')->where('id', $id)->where('status', 'publish')->first(['member_id', 'body']);

        return $row ? ['excerpt' => (string) $row->body, 'target' => (int) $row->member_id] : null;
    }

    public static function setStatus(int $id, string $status): void
    {
        DB::table('social_posts')->where('id', $id)->update(['status' => $status, 'updated_at' => Clock::now()]);
    }

    public static function removeComment(int $id): void
    {
        $post = (int) DB::table('social_comments')->where('id', $id)->value('post_id');
        DB::table('social_comments')->where('id', $id)->update(['status' => 'removed']);
        if ($post > 0) {
            self::recount($post);
        }
    }

    /** @return list<array<string,mixed>> panel (İçerik › Gönderiler): en yeni 500, kaldırılanlar da */
    public static function adminList(): array
    {
        $rows = DB::table('social_posts')->orderByDesc('id')->limit(500)->get();
        $cards = MemberProfile::cards($rows->pluck('member_id')->all());

        return $rows->map(static fn ($p) => [
            'id' => (int) $p->id,
            'body' => (string) $p->body,
            'images' => count(self::imageIds($p->images)),
            'author' => isset($cards[(int) $p->member_id]) ? $cards[(int) $p->member_id]['name'].' (@'.$cards[(int) $p->member_id]['username'].')' : 'Kapalı hesap',
            'likes' => (int) $p->likes,
            'comments' => (int) $p->comments,
            'status' => (string) $p->status,
            'created_at' => Clock::atom((string) $p->created_at),
        ])->all();
    }

    /** @return list<int> gönderilerdeki görseller (Medya'da "kullanılıyor") */
    public static function usedImages(): array
    {
        $out = [];
        foreach (DB::table('social_posts')->whereNotNull('images')->pluck('images') as $json) {
            array_push($out, ...self::imageIds($json));
        }

        return $out;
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
        $cards = MemberProfile::cards(array_map(static fn ($r) => (int) $r->member_id, $rows), $locale);
        $liked = $viewer ? array_flip(DB::table('social_likes')->where('member_id', $viewer)->whereIn('post_id', $ids)->pluck('post_id')->map('intval')->all()) : [];

        return array_map(static fn ($r) => [
            'id' => (int) $r->id,
            'author' => $cards[(int) $r->member_id] ?? null,
            'body' => (string) $r->body,
            'images' => array_values(array_filter(array_map(static fn (int $id) => MediaPayload::image($id, 'medium_large', $locale), self::imageIds($r->images)))),
            'likes' => (int) $r->likes,
            'comments' => (int) $r->comments,
            'liked' => isset($liked[(int) $r->id]),
            'mine' => $viewer === (int) $r->member_id,
            'at' => Clock::atom((string) $r->created_at),
        ], $rows);
    }

    /** @return list<int> */
    private static function imageIds(mixed $json): array
    {
        $ids = is_string($json) ? json_decode($json, true) : null;

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    private static function visible(int $id): object
    {
        return DB::table('social_posts as p')->join('members as m', 'm.id', '=', 'p.member_id')
            ->where('p.id', $id)->where('p.status', 'publish')->where('m.status', 'active')->first(['p.id', 'p.member_id'])
            ?? throw new DomainException('km_post_not_found', 'Gönderi bulunamadı.', 404);
    }

    private static function guard(array $member, string $table, int $hourly): void
    {
        if (empty($member['verified'])) {
            throw new DomainException('km_social_unverified', 'Paylaşmak için önce e-posta adresinizi doğrulayın.', 403);
        }
        if (DB::table($table)->where('member_id', $member['id'])->where('created_at', '>=', Clock::later('-1 hour'))->count() >= $hourly) {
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
        $count = DB::table('social_comments')->where('post_id', $postId)->where('status', 'publish')->count();
        DB::table('social_posts')->where('id', $postId)->update(['comments' => $count]);

        return $count;
    }

    /** Beğeni bildirimi gönderi başına saatte bir (kendi gönderisinde yok). */
    private static function notifyOnce(int $owner, int $actor, int $postId, string $type, string $title, string $body): void
    {
        if ($owner === $actor) {
            return;
        }
        $key = 'social-like:'.$postId;
        if (cache()->has($key)) {
            return;
        }
        cache()->put($key, true, 3600);
        MemberNotifications::notify($owner, $type, $title, $body);
    }
}
