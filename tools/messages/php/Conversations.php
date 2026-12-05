<?php

namespace Kodmob\Messages;

use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;
use Kodmob\Members\MemberBlocks;
use Kodmob\Members\MemberNotifications;
use Kodmob\Members\MemberProfile;
use Kodmob\Members\Members;

/**
 * Üyeler arası mesajlaşma (araç `messages`): iki kişilik konuşma, düz metin, okundu, "sohbeti sil" (yalnızca kendi
 * görünümünden), engelleme ve şikâyet (Members\MemberBlocks, MemberReports).
 *
 * - Yazmak için e-posta doğrulanmış olmalı; engellenen (hangi yönde olursa) yazamaz; kapalı ya da silinmiş üyeye yazılmaz.
 * - Sınırlar: üye başına saatte 30 mesaj, günde 10 yeni konuşma; mesaj en çok 2000 karakter, HTML yok.
 * - Gerçek zamanlıya yakın: site açık konuşmayı 15 sn, listeyi 60 sn'de bir sorar (`after` ile yalnızca yenileri);
 *   sorgular `conversation_members (member_id)` ve `messages (conversation_id, id)` indeksinde.
 * - Bildirim: alıcının o konuşmada okunmamışı yokken gelen ilk mesaj (sonrakiler okunana dek sessiz).
 * - Hesap silinince mesajları kalır, göndereni boşalır: karşı tarafta "silinmiş üye" (K9).
 */
final class Conversations
{
    public const MAX_LENGTH = 2000;

    public const HOURLY = 30;

    public const NEW_DAILY = 10;

    public const PAGE = 50;

    /**
     * Üyenin konuşmaları (son mesaja göre yeniden eskiye; sildiği ve yeni mesajı olmayanlar yok).
     *
     * @return list<array<string,mixed>>
     */
    public static function list(int $memberId, int $limit = 100): array
    {
        $rows = DB::table('conversation_members as me')
            ->join('conversations as c', 'c.id', '=', 'me.conversation_id')
            ->where('me.member_id', $memberId)
            ->whereColumn('c.last_message_id', '>', 'me.cleared_id')
            ->orderByDesc('c.last_message_id')
            ->limit($limit)
            ->get(['c.id', 'c.pair', 'c.last_message_id', 'c.last_message_at', 'me.last_read_id', 'me.cleared_id']);
        if ($rows->isEmpty()) {
            return [];
        }
        $peers = [];
        foreach ($rows as $row) {
            $peers[(int) $row->id] = self::peerOf((string) $row->pair, $memberId);
        }
        $cards = MemberProfile::cards(array_values($peers));
        $last = DB::table('messages')->whereIn('id', $rows->pluck('last_message_id')->all())->get(['id', 'member_id', 'body', 'removed'])->keyBy('id');
        // Okunmamış: son okunandan sonraki, başkasının mesajları (konuşma başına).
        $unread = DB::table('messages as m')
            ->join('conversation_members as me', static fn ($j) => $j->on('me.conversation_id', '=', 'm.conversation_id')->where('me.member_id', '=', $memberId))
            ->whereIn('m.conversation_id', $rows->pluck('id')->all())
            ->whereColumn('m.id', '>', 'me.last_read_id')
            ->where(static fn ($q) => $q->whereNull('m.member_id')->orWhere('m.member_id', '!=', $memberId))
            ->groupBy('m.conversation_id')
            ->selectRaw('m.conversation_id, count(*) as n')
            ->pluck('n', 'conversation_id');

        return $rows->map(static function ($row) use ($memberId, $peers, $cards, $last, $unread) {
            $message = $last[(int) $row->last_message_id] ?? null;

            return [
                'id' => (int) $row->id,
                'peer' => $cards[$peers[(int) $row->id]] ?? null,
                'last' => $message ? [
                    'body' => $message->removed ? '' : mb_substr((string) $message->body, 0, 120),
                    'removed' => (bool) $message->removed,
                    'mine' => (int) $message->member_id === $memberId,
                ] : null,
                'at' => Clock::atom((string) $row->last_message_at),
                'unread' => (int) ($unread[(int) $row->id] ?? 0),
            ];
        })->all();
    }

    /** Okunmamış mesajı olan konuşma sayısı (başlıktaki rozet). */
    public static function unreadCount(int $memberId): int
    {
        return DB::table('conversation_members as me')
            ->join('conversations as c', 'c.id', '=', 'me.conversation_id')
            ->where('me.member_id', $memberId)
            ->whereColumn('c.last_message_id', '>', 'me.last_read_id')
            ->whereColumn('c.last_message_id', '>', 'me.cleared_id')
            ->whereExists(static fn ($q) => $q->from('messages as m')->whereColumn('m.id', 'c.last_message_id')
                ->where(static fn ($w) => $w->whereNull('m.member_id')->orWhere('m.member_id', '!=', $memberId)))
            ->count();
    }

    /**
     * Konuşmanın mesajları: en yeni 50 (`before`: daha eskiler; `after`: yalnızca yeniler, yoklama). Okundu işaretlenir.
     *
     * @return array{conversation:array<string,mixed>,messages:list<array<string,mixed>>,more:bool}
     */
    public static function show(int $memberId, int $id, int $before = 0, int $after = 0): array
    {
        $me = self::membership($memberId, $id);
        $query = DB::table('messages')->where('conversation_id', $id)->where('id', '>', max((int) $me->cleared_id, $after));
        if ($before > 0) {
            $query->where('id', '<', $before);
        }
        $rows = $query->orderByDesc('id')->limit(self::PAGE + 1)->get(['id', 'member_id', 'body', 'removed', 'created_at']);
        $more = $after === 0 && $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE)->reverse()->values();
        $newest = (int) ($rows->last()->id ?? 0);
        if ($newest > (int) $me->last_read_id) {
            DB::table('conversation_members')->where('conversation_id', $id)->where('member_id', $memberId)->update(['last_read_id' => $newest]);
        }

        return [
            'conversation' => self::summary($memberId, $id),
            'messages' => $rows->map(static fn ($m) => self::present($m, $memberId))->all(),
            'more' => $more,
        ];
    }

    /** Kullanıcı adına yazar: aralarında konuşma yoksa açılır. @return array{conversation:int,message:array<string,mixed>} */
    public static function startWith(array $member, string $username, string $body): array
    {
        $memberId = (int) $member['id'];
        $peer = (int) DB::table('members')->where('username', mb_strtolower(trim(ltrim($username, '@'))))->where('status', 'active')->value('id');
        if ($peer <= 0) {
            throw new DomainException('km_member_not_found', 'Üye bulunamadı.', 404);
        }
        if ($peer === $memberId) {
            throw ValidationException::field('to', 'Kendinize mesaj yazamazsınız.');
        }
        $pair = min($memberId, $peer).':'.max($memberId, $peer);
        $id = (int) DB::table('conversations')->where('pair', $pair)->value('id');
        if ($id === 0) {
            self::guard($member, $peer, $body);
            if (DB::table('conversation_members as me')->join('conversations as c', 'c.id', '=', 'me.conversation_id')
                ->where('me.member_id', $memberId)->where('c.created_at', '>=', Clock::later('-1 day'))
                ->whereExists(static fn ($q) => $q->from('messages as m')->whereColumn('m.conversation_id', 'c.id')->where('m.member_id', $memberId))
                ->count() >= self::NEW_DAILY) {
                throw new DomainException('km_message_rate', 'Bugün çok yeni konuşma başlattınız; yarın yeniden deneyin.', 429);
            }
            $id = DB::transaction(static function () use ($pair, $memberId, $peer) {
                $id = (int) DB::table('conversations')->insertGetId(['pair' => $pair, 'last_message_id' => 0, 'created_at' => Clock::now()]);
                DB::table('conversation_members')->insert([['conversation_id' => $id, 'member_id' => $memberId], ['conversation_id' => $id, 'member_id' => $peer]]);

                return $id;
            });
        }

        return ['conversation' => $id, 'message' => self::send($member, $id, $body)];
    }

    /** Konuşmaya yazar. @return array<string,mixed> mesaj */
    public static function send(array $member, int $id, string $body): array
    {
        $memberId = (int) $member['id'];
        self::membership($memberId, $id);
        $pair = (string) DB::table('conversations')->where('id', $id)->value('pair');
        $peer = self::peerOf($pair, $memberId);
        $body = self::guard($member, $peer, $body);
        $now = Clock::now();
        $messageId = (int) DB::table('messages')->insertGetId(['conversation_id' => $id, 'member_id' => $memberId, 'body' => $body, 'removed' => false, 'created_at' => $now]);
        DB::table('conversations')->where('id', $id)->update(['last_message_id' => $messageId, 'last_message_at' => $now]);
        DB::table('conversation_members')->where('conversation_id', $id)->where('member_id', $memberId)->update(['last_read_id' => $messageId]);
        // Karşı tarafın okunmamışı yoksa bildirim (sonrakiler okunana dek sessiz).
        $peerRow = DB::table('conversation_members')->where('conversation_id', $id)->where('member_id', $peer)->first();
        $previous = (int) DB::table('messages')->where('conversation_id', $id)->where('id', '<', $messageId)->where('member_id', $memberId)->max('id');
        if ($peerRow && (int) $peerRow->last_read_id >= $previous) {
            $url = Members::pageUrl((string) DB::table('members')->where('id', $peer)->value('locale'), ['mesaj' => $id]);
            MemberNotifications::notify($peer, 'messages.new', sprintf('%s size mesaj yazdı', $member['name']), mb_substr($body, 0, 120),
                (string) parse_url($url, PHP_URL_PATH).'?'.(string) parse_url($url, PHP_URL_QUERY));
        }

        return self::present((object) ['id' => $messageId, 'member_id' => $memberId, 'body' => $body, 'removed' => false, 'created_at' => $now], $memberId);
    }

    /** "Sohbeti sil": yalnızca kendi görünümünden (karşı taraf görmeye devam eder); yeni mesaj gelince konuşma döner. */
    public static function clear(int $memberId, int $id): void
    {
        self::membership($memberId, $id);
        $last = (int) DB::table('conversations')->where('id', $id)->value('last_message_id');
        DB::table('conversation_members')->where('conversation_id', $id)->where('member_id', $memberId)->update(['cleared_id' => $last, 'last_read_id' => $last]);
        // İki taraf da sildiyse (ya da öteki hesabını sildiyse) konuşma tümden gider.
        $left = DB::table('conversation_members')->where('conversation_id', $id)->where('cleared_id', '<', $last)->exists();
        if (! $left) {
            DB::table('conversations')->where('id', $id)->delete();
        }
    }

    /** Şikâyet için: üyenin görebildiği, başkasının mesajı. @return array{excerpt:string,target:?int}|null */
    public static function reportable(int $messageId, int $memberId): ?array
    {
        $message = DB::table('messages as m')
            ->join('conversation_members as me', static fn ($j) => $j->on('me.conversation_id', '=', 'm.conversation_id')->where('me.member_id', '=', $memberId))
            ->where('m.id', $messageId)->first(['m.member_id', 'm.body', 'm.removed']);
        if (! $message || $message->removed) {
            return null;
        }

        return ['excerpt' => (string) $message->body, 'target' => $message->member_id !== null ? (int) $message->member_id : null];
    }

    /** Moderatör içeriği kaldırınca: mesaj "kaldırıldı" olur (yazışmanın sırası bozulmaz). */
    public static function remove(int $messageId): void
    {
        DB::table('messages')->where('id', $messageId)->update(['body' => '', 'removed' => true]);
    }

    // ------------------------------------------------------------ yardımcılar

    /** Yazma kuralları: doğrulanmış e-posta, engel, karşı tarafın hesabı, saatlik sınır, metin. */
    private static function guard(array $member, int $peer, string $body): string
    {
        if (empty($member['verified'])) {
            throw new DomainException('km_message_unverified', 'Mesaj yazmak için önce e-posta adresinizi doğrulayın.', 403);
        }
        if ($peer <= 0 || ! DB::table('members')->where('id', $peer)->where('status', 'active')->exists()) {
            throw new DomainException('km_message_closed', 'Bu üyeye artık mesaj yazılamıyor.', 422);
        }
        if (MemberBlocks::between((int) $member['id'], $peer)) {
            throw new DomainException('km_message_blocked', 'Bu üyeye mesaj yazamıyorsunuz.', 422);
        }
        if (DB::table('messages')->where('member_id', $member['id'])->where('created_at', '>=', Clock::later('-1 hour'))->count() >= self::HOURLY) {
            throw new DomainException('km_message_rate', 'Kısa sürede çok mesaj gönderdiniz; biraz sonra yeniden deneyin.', 429);
        }
        $body = trim(preg_replace("/[^\\P{C}\n]+/u", '', str_replace("\r\n", "\n", $body)) ?? '');
        $body = preg_replace("/\n{3,}/", "\n\n", $body) ?? $body;
        if ($body === '') {
            throw ValidationException::field('body', 'Mesajınızı yazın.');
        }
        if (mb_strlen($body) > self::MAX_LENGTH) {
            throw ValidationException::field('body', sprintf('Mesaj en çok %d karakter olabilir.', self::MAX_LENGTH));
        }

        return $body;
    }

    private static function membership(int $memberId, int $id): object
    {
        return DB::table('conversation_members')->where('conversation_id', $id)->where('member_id', $memberId)->first()
            ?? throw new DomainException('km_conversation_not_found', 'Konuşma bulunamadı.', 404);
    }

    /** Konuşmanın başı: karşı taraf (silinmişse null), engel durumu. @return array<string,mixed> */
    private static function summary(int $memberId, int $id): array
    {
        $peer = self::peerOf((string) DB::table('conversations')->where('id', $id)->value('pair'), $memberId);
        $card = MemberProfile::cards([$peer])[$peer] ?? null;

        return [
            'id' => $id,
            'peer' => $card,
            'blocked' => $card !== null && MemberBlocks::blocked($memberId, $peer),
            // Yazılabilir mi: karşı taraf var ve aralarında engel yok (engellenen nedenini görmez).
            'writable' => $card !== null && ! MemberBlocks::between($memberId, $peer),
        ];
    }

    private static function peerOf(string $pair, int $memberId): int
    {
        [$a, $b] = array_map('intval', explode(':', $pair) + [0, 0]);

        return $a === $memberId ? $b : $a;
    }

    /** @return array<string,mixed> */
    private static function present(object $m, int $memberId): array
    {
        return [
            'id' => (int) $m->id,
            'body' => $m->removed ? '' : (string) $m->body,
            'removed' => (bool) $m->removed,
            'mine' => $m->member_id !== null && (int) $m->member_id === $memberId,
            // Göndereni silinmiş (K9): "silinmiş üye".
            'deleted' => $m->member_id === null,
            'at' => Clock::atom((string) $m->created_at),
        ];
    }
}
