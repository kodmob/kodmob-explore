<?php

namespace Kodmob\Messages;

use App\Core\Content\MediaPayload;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\Translatable;
use App\Core\Http\UiLanguage;
use App\Core\Modules;
use App\Core\Support\Clock;
use App\Modules\Account\AppUrl;
use App\Modules\Auth\Models\User;
use App\Modules\Notifications\NotificationService;
use Illuminate\Support\Facades\DB;
use Kodmob\Safety\Blocks;

/**
 * Kişiler arası mesajlaşma (araç `messages`, 6.0'dan kişiye): iki kişilik konuşma, düz metin, okundu, "sohbeti sil"
 * (yalnızca kendi görünümünden). Engel ve şikâyet Engelleme ve şikâyet paketinden (`safety`), kuruluysa: engellenen
 * (hangi yönde olursa) yazamaz; mesaj şikâyet edilebilir (MessagesModule::boot).
 *
 * - Yazmak için e-posta ya da telefon doğrulanmış olmalı; kapalı ya da silinmiş hesaba yazılmaz.
 * - Sınırlar: kişi başına saatte 30 mesaj, günde 10 yeni konuşma; mesaj en çok 2000 karakter, HTML yok.
 * - Gerçek zamanlıya yakın: app açık konuşmayı 15 sn, listeyi 60 sn'de bir sorar (`after` ile yalnızca yenileri);
 *   sorgular `message_participants (user_id)` ve `message_entries (conversation_id, id)` indeksinde.
 * - Bildirim (app'in zili): alıcının o konuşmada okunmamışı yokken gelen ilk mesaj (sonrakiler okunana dek sessiz).
 * - Hesap silinince mesajları kalır, göndereni boşalır: karşı tarafta "silinmiş kişi" (K9).
 */
final class Conversations
{
    public const MAX_LENGTH = 2000;

    public const HOURLY = 30;

    public const NEW_DAILY = 10;

    public const PAGE = 50;

    /**
     * Kişinin konuşmaları (son mesaja göre yeniden eskiye; sildiği ve yeni mesajı olmayanlar yok).
     *
     * @return list<array<string,mixed>>
     */
    public static function list(int $userId, int $limit = 100): array
    {
        $rows = DB::table('message_participants as me')
            ->join('message_conversations as c', 'c.id', '=', 'me.conversation_id')
            ->where('me.user_id', $userId)
            ->whereColumn('c.last_message_id', '>', 'me.cleared_id')
            ->orderByDesc('c.last_message_id')
            ->limit($limit)
            ->get(['c.id', 'c.pair', 'c.last_message_id', 'c.last_message_at', 'me.last_read_id', 'me.cleared_id']);
        if ($rows->isEmpty()) {
            return [];
        }
        $peers = [];
        foreach ($rows as $row) {
            $peers[(int) $row->id] = self::peerOf((string) $row->pair, $userId);
        }
        $cards = self::cards(array_values($peers));
        $last = DB::table('message_entries')->whereIn('id', $rows->pluck('last_message_id')->all())->get(['id', 'user_id', 'body', 'removed'])->keyBy('id');
        // Okunmamış: son okunandan sonraki, başkasının mesajları (konuşma başına).
        $unread = DB::table('message_entries as m')
            ->join('message_participants as me', static fn ($j) => $j->on('me.conversation_id', '=', 'm.conversation_id')->where('me.user_id', '=', $userId))
            ->whereIn('m.conversation_id', $rows->pluck('id')->all())
            ->whereColumn('m.id', '>', 'me.last_read_id')
            ->where(static fn ($q) => $q->whereNull('m.user_id')->orWhere('m.user_id', '!=', $userId))
            ->groupBy('m.conversation_id')
            ->selectRaw('m.conversation_id, count(*) as n')
            ->pluck('n', 'conversation_id');

        return $rows->map(static function ($row) use ($userId, $peers, $cards, $last, $unread) {
            $message = $last[(int) $row->last_message_id] ?? null;

            return [
                'id' => (int) $row->id,
                'peer' => $cards[$peers[(int) $row->id]] ?? null,
                'last' => $message ? [
                    'body' => $message->removed ? '' : mb_substr((string) $message->body, 0, 120),
                    'removed' => (bool) $message->removed,
                    'mine' => (int) $message->user_id === $userId,
                ] : null,
                'at' => Clock::atom((string) $row->last_message_at),
                'unread' => (int) ($unread[(int) $row->id] ?? 0),
            ];
        })->values()->all();
    }

    /** Okunmamış mesajı olan konuşma sayısı. */
    public static function unreadCount(int $userId): int
    {
        return DB::table('message_participants as me')
            ->join('message_conversations as c', 'c.id', '=', 'me.conversation_id')
            ->where('me.user_id', $userId)
            ->whereColumn('c.last_message_id', '>', 'me.last_read_id')
            ->whereColumn('c.last_message_id', '>', 'me.cleared_id')
            ->whereExists(static fn ($q) => $q->from('message_entries as m')->whereColumn('m.id', 'c.last_message_id')
                ->where(static fn ($w) => $w->whereNull('m.user_id')->orWhere('m.user_id', '!=', $userId)))
            ->count();
    }

    /**
     * Konuşmanın mesajları: en yeni 50 (`before`: daha eskiler; `after`: yalnızca yeniler, yoklama). Okundu işaretlenir.
     *
     * @return array{conversation:array<string,mixed>,messages:list<array<string,mixed>>,more:bool}
     */
    public static function show(int $userId, int $id, int $before = 0, int $after = 0): array
    {
        $me = self::membership($userId, $id);
        $query = DB::table('message_entries')->where('conversation_id', $id)->where('id', '>', max((int) $me->cleared_id, $after));
        if ($before > 0) {
            $query->where('id', '<', $before);
        }
        $rows = $query->orderByDesc('id')->limit(self::PAGE + 1)->get(['id', 'user_id', 'body', 'removed', 'created_at']);
        $more = $after === 0 && $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE)->reverse()->values();
        $newest = (int) ($rows->last()->id ?? 0);
        if ($newest > (int) $me->last_read_id) {
            DB::table('message_participants')->where('conversation_id', $id)->where('user_id', $userId)->update(['last_read_id' => $newest]);
        }

        return [
            'conversation' => self::summary($userId, $id),
            'messages' => $rows->map(static fn ($m) => self::present($m, $userId))->all(),
            'more' => $more,
        ];
    }

    /** Kullanıcı adına yazar: aralarında konuşma yoksa açılır. @return array{conversation:int,message:array<string,mixed>} */
    public static function startWith(User $user, string $username, string $body): array
    {
        $userId = (int) $user->id;
        $peer = (int) DB::table('users')->where('username', mb_strtolower(trim(ltrim(trim($username), '@'))))->where('status', User::ACTIVE)->value('id');
        if ($peer <= 0) {
            throw new DomainException('km_user_not_found', 'Kişi bulunamadı.', 404);
        }
        if ($peer === $userId) {
            throw ValidationException::field('to', 'Kendinize mesaj yazamazsınız.');
        }
        $pair = min($userId, $peer).':'.max($userId, $peer);
        $id = (int) DB::table('message_conversations')->where('pair', $pair)->value('id');
        if ($id === 0) {
            self::guard($user, $peer, $body);
            if (DB::table('message_participants as me')->join('message_conversations as c', 'c.id', '=', 'me.conversation_id')
                ->where('me.user_id', $userId)->where('c.created_at', '>=', Clock::later('-1 day'))
                ->whereExists(static fn ($q) => $q->from('message_entries as m')->whereColumn('m.conversation_id', 'c.id')->where('m.user_id', $userId))
                ->count() >= self::NEW_DAILY) {
                throw new DomainException('km_message_rate', 'Bugün çok yeni konuşma başlattınız; yarın yeniden deneyin.', 429);
            }
            $id = DB::transaction(static function () use ($pair, $userId, $peer) {
                $id = (int) DB::table('message_conversations')->insertGetId(['pair' => $pair, 'last_message_id' => 0, 'created_at' => Clock::now()]);
                DB::table('message_participants')->insert([['conversation_id' => $id, 'user_id' => $userId], ['conversation_id' => $id, 'user_id' => $peer]]);

                return $id;
            });
        }

        return ['conversation' => $id, 'message' => self::send($user, $id, $body)];
    }

    /** Konuşmaya yazar. @return array<string,mixed> mesaj */
    public static function send(User $user, int $id, string $body): array
    {
        $userId = (int) $user->id;
        self::membership($userId, $id);
        $pair = (string) DB::table('message_conversations')->where('id', $id)->value('pair');
        $peer = self::peerOf($pair, $userId);
        $body = self::guard($user, $peer, $body);
        $now = Clock::now();
        $messageId = (int) DB::table('message_entries')->insertGetId(['conversation_id' => $id, 'user_id' => $userId, 'body' => $body, 'removed' => false, 'created_at' => $now]);
        DB::table('message_conversations')->where('id', $id)->update(['last_message_id' => $messageId, 'last_message_at' => $now]);
        DB::table('message_participants')->where('conversation_id', $id)->where('user_id', $userId)->update(['last_read_id' => $messageId]);
        // Karşı tarafın okunmamışı yoksa bildirim (sonrakiler okunana dek sessiz).
        $peerRow = DB::table('message_participants')->where('conversation_id', $id)->where('user_id', $peer)->first();
        $previous = (int) DB::table('message_entries')->where('conversation_id', $id)->where('id', '<', $messageId)->where('user_id', $userId)->max('id');
        if ($peerRow && (int) $peerRow->last_read_id >= $previous) {
            (new NotificationService)->create($peer, 'messages.new', Translatable::of('{name} size mesaj yazdı', ['name' => self::name($user)]),
                mb_substr($body, 0, 120), AppUrl::to('messages', UiLanguage::of($peer), ['konusma' => $id]));
        }

        return self::present((object) ['id' => $messageId, 'user_id' => $userId, 'body' => $body, 'removed' => false, 'created_at' => $now], $userId);
    }

    /** "Sohbeti sil": yalnızca kendi görünümünden (karşı taraf görmeye devam eder); yeni mesaj gelince konuşma döner. */
    public static function clear(int $userId, int $id): void
    {
        self::membership($userId, $id);
        $last = (int) DB::table('message_conversations')->where('id', $id)->value('last_message_id');
        DB::table('message_participants')->where('conversation_id', $id)->where('user_id', $userId)->update(['cleared_id' => $last, 'last_read_id' => $last]);
        self::dropIfEmpty($id);
    }

    /** Şikâyet için: kişinin görebildiği, başkasının mesajı. @return array{excerpt:string,target:?int}|null */
    public static function reportable(int $messageId, int $userId): ?array
    {
        $message = DB::table('message_entries as m')
            ->join('message_participants as me', static fn ($j) => $j->on('me.conversation_id', '=', 'm.conversation_id')->where('me.user_id', '=', $userId))
            ->where('m.id', $messageId)->first(['m.user_id', 'm.body', 'm.removed']);
        if (! $message || $message->removed) {
            return null;
        }

        return ['excerpt' => (string) $message->body, 'target' => $message->user_id !== null ? (int) $message->user_id : null];
    }

    /** Moderatör içeriği kaldırınca: mesaj "kaldırıldı" olur (yazışmanın sırası bozulmaz). */
    public static function remove(int $messageId): void
    {
        DB::table('message_entries')->where('id', $messageId)->update(['body' => '', 'removed' => true]);
    }

    /** Hesap silinirken: mesajları kalır, göndereni boşalır (K9); konuşmalardaki yeri gider. */
    public static function erase(int $userId): void
    {
        DB::table('message_entries')->where('user_id', $userId)->update(['user_id' => null]);
        $ids = DB::table('message_participants')->where('user_id', $userId)->pluck('conversation_id')->all();
        DB::table('message_participants')->where('user_id', $userId)->delete();
        foreach ($ids as $id) {
            self::dropIfEmpty((int) $id);
        }
    }

    /** Engelleme ve şikâyet paketi kurulu ve açık mı (engel düğmesi, şikâyet). */
    public static function safety(): bool
    {
        return class_exists(Blocks::class) && Modules::enabled('safety');
    }

    // ------------------------------------------------------------ yardımcılar

    /** Yazma kuralları: doğrulanmış e-posta ya da telefon, karşı tarafın hesabı, engel, saatlik sınır, metin. */
    private static function guard(User $user, int $peer, string $body): string
    {
        if ($user->email_verified_at === null && $user->phone_verified_at === null) {
            throw new DomainException('km_message_unverified', 'Mesaj yazmak için önce e-posta adresinizi ya da telefonunuzu doğrulayın.', 403);
        }
        if ($peer <= 0 || ! DB::table('users')->where('id', $peer)->where('status', User::ACTIVE)->exists()) {
            throw new DomainException('km_message_closed', 'Bu kişiye artık mesaj yazılamıyor.', 422);
        }
        if (self::safety() && Blocks::between((int) $user->id, $peer)) {
            throw new DomainException('km_message_blocked', 'Bu kişiye mesaj yazamıyorsunuz.', 422);
        }
        if (DB::table('message_entries')->where('user_id', $user->id)->where('created_at', '>=', Clock::later('-1 hour'))->count() >= self::HOURLY) {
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

    private static function membership(int $userId, int $id): object
    {
        return DB::table('message_participants')->where('conversation_id', $id)->where('user_id', $userId)->first()
            ?? throw new DomainException('km_conversation_not_found', 'Konuşma bulunamadı.', 404);
    }

    /** İki taraf da sildiyse (ya da öteki hesabını sildiyse) konuşma tümden gider. */
    private static function dropIfEmpty(int $id): void
    {
        $last = (int) DB::table('message_conversations')->where('id', $id)->value('last_message_id');
        if (! DB::table('message_participants')->where('conversation_id', $id)->where('cleared_id', '<', $last)->exists()) {
            DB::table('message_conversations')->where('id', $id)->delete();
        }
    }

    /** Konuşmanın başı: karşı taraf (silinmişse null), engel durumu. @return array<string,mixed> */
    private static function summary(int $userId, int $id): array
    {
        $peer = self::peerOf((string) DB::table('message_conversations')->where('id', $id)->value('pair'), $userId);
        $card = self::cards([$peer])[$peer] ?? null;
        $safety = self::safety();

        return [
            'id' => $id,
            'peer' => $card,
            'blocked' => $card !== null && $safety && Blocks::blocked($userId, $peer),
            // Yazılabilir mi: karşı taraf var, hesabı açık ve aralarında engel yok (engellenen nedenini görmez).
            'writable' => $card !== null && $card['active'] && ! ($safety && Blocks::between($userId, $peer)),
        ];
    }

    /**
     * Karşı tarafın kısa kartı: kullanıcı adı, görünen adı, fotoğrafı (e-posta ve telefon yok). Silinmiş hesap yok.
     *
     * @param  list<int>  $ids
     * @return array<int,array{id:int,username:string,name:string,avatar:?string,active:bool}>
     */
    private static function cards(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn ($id) => $id > 0)));
        $cards = [];
        foreach ($ids === [] ? [] : DB::table('users')->whereIn('id', $ids)->get(['id', 'username', 'display_name', 'avatar_id', 'status']) as $row) {
            $cards[(int) $row->id] = [
                'id' => (int) $row->id,
                'username' => (string) $row->username,
                'name' => (string) ($row->display_name ?: $row->username),
                'avatar' => $row->avatar_id ? (MediaPayload::image((int) $row->avatar_id, 'thumbnail')['src'] ?? null) : null,
                'active' => (string) $row->status === User::ACTIVE,
            ];
        }

        return $cards;
    }

    private static function name(User $user): string
    {
        return (string) ($user->display_name ?: $user->username);
    }

    /** Karşı taraf; kopyalanmış konuşmada taşınmamış taraf `x<eski konuşma>`: 0 (silinmiş kişi). */
    private static function peerOf(string $pair, int $userId): int
    {
        [$a, $b] = array_map('intval', explode(':', $pair) + [0, 0]);

        return $a === $userId ? $b : $a;
    }

    /** @return array<string,mixed> */
    private static function present(object $m, int $userId): array
    {
        return [
            'id' => (int) $m->id,
            'body' => $m->removed ? '' : (string) $m->body,
            'removed' => (bool) $m->removed,
            'mine' => $m->user_id !== null && (int) $m->user_id === $userId,
            // Göndereni silinmiş (K9): "silinmiş kişi".
            'deleted' => $m->user_id === null,
            'at' => Clock::atom((string) $m->created_at),
        ];
    }
}
