<?php

namespace Kodmob\Members;

use App\Core\Push\SendPush;
use App\Core\Support\Clock;
use App\Core\Support\Text;
use Illuminate\Support\Facades\DB;

/**
 * Site üyesinin bildirimleri (Faz 3.3): Hesabım › Bildirimler, başlıktaki üye bağlantısında okunmadı sayısı. Her
 * bildirim üyenin anlık bildirimi açık cihazlarına da gider (SendPush). Araçlar (mesajlar, sosyal) aynı yoldan:
 *
 *   MemberNotifications::notify($memberId, 'social.comment', 'Gönderinize yorum', 'Ayşe: Çok güzel!', '/sosyal/12/');
 *
 * Okunanlar 90 günde, üye başına en eski 500'ün ötesi hemen silinir.
 */
final class MemberNotifications
{
    public const KEEP_DAYS = 90;

    private const MAX = 500;

    public static function notify(int $memberId, string $type, string $title, string $body = '', string $url = '', bool $push = true): void
    {
        if (! DB::table('members')->where('id', $memberId)->where('status', 'active')->exists()) {
            return;
        }
        $title = mb_substr(Text::field($title), 0, 190);
        $body = mb_substr(Text::field($body), 0, 500);
        $url = str_starts_with($url, '/') && ! str_starts_with($url, '//') ? mb_substr($url, 0, 500) : '';
        DB::table('member_notifications')->insert([
            'member_id' => $memberId, 'type' => mb_substr($type, 0, 40), 'title' => $title, 'body' => $body, 'url' => $url, 'created_at' => Clock::now(),
        ]);
        $old = DB::table('member_notifications')->where('member_id', $memberId)->orderByDesc('id')->skip(self::MAX)->take(1)->value('id');
        if ($old !== null) {
            DB::table('member_notifications')->where('member_id', $memberId)->where('id', '<=', $old)->delete();
        }
        if ($push) {
            SendPush::to('member', $memberId, ['title' => $title, 'body' => mb_substr($body, 0, 120), 'url' => $url ?: '/', 'tag' => $type]);
        }
    }

    public static function unread(int $memberId): int
    {
        return DB::table('member_notifications')->where('member_id', $memberId)->whereNull('read_at')->count();
    }

    /** @return array{items:list<array<string,mixed>>,unread:int} en yeni 50 */
    public static function list(int $memberId, int $limit = 50): array
    {
        $items = DB::table('member_notifications')->where('member_id', $memberId)->orderByDesc('id')->limit($limit)->get()
            ->map(static fn ($n) => [
                'id' => (int) $n->id, 'type' => (string) $n->type, 'title' => (string) $n->title, 'body' => (string) $n->body,
                'url' => (string) $n->url, 'read' => $n->read_at !== null, 'date' => Clock::atom((string) $n->created_at),
            ])->all();

        return ['items' => $items, 'unread' => self::unread($memberId)];
    }

    /** @param list<int>|null $ids null: hepsi */
    public static function markRead(int $memberId, ?array $ids = null): int
    {
        $query = DB::table('member_notifications')->where('member_id', $memberId)->whereNull('read_at');
        if ($ids !== null) {
            $query->whereIn('id', array_slice(array_map('intval', $ids), 0, 200));
        }

        return $query->update(['read_at' => Clock::now()]);
    }

    public static function prune(): void
    {
        DB::table('member_notifications')->whereNotNull('read_at')->where('created_at', '<', Clock::later('-'.self::KEEP_DAYS.' days'))->delete();
    }
}
