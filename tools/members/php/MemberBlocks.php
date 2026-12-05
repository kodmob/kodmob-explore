<?php

namespace Kodmob\Members;

use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * Üyenin engelledikleri (mesajlar, sosyal): engellenen ona mesaj yazamaz, gönderisine yorum yapamaz; engelleyen de
 * engellediğine yazamaz (önce kaldırır). Engellenen bunu öğrenmez: "yazamıyorsunuz" der, nedenini söylemez.
 */
final class MemberBlocks
{
    /** Kullanıcı adıyla engeller; kendini ve olmayan üyeyi engelleyemez. */
    public static function block(int $memberId, string $username): int
    {
        $target = self::target($username);
        if ($target === $memberId) {
            throw ValidationException::field('username', 'Kendinizi engelleyemezsiniz.');
        }
        if (! DB::table('member_blocks')->where('member_id', $memberId)->where('blocked_id', $target)->exists()) {
            DB::table('member_blocks')->insert(['member_id' => $memberId, 'blocked_id' => $target, 'created_at' => Clock::now()]);
        }

        return $target;
    }

    public static function unblock(int $memberId, string $username): void
    {
        DB::table('member_blocks')->where('member_id', $memberId)->where('blocked_id', self::target($username))->delete();
    }

    /** @return list<array{username:string,name:string,avatar:string,url:string}> engellediklerim */
    public static function list(int $memberId): array
    {
        $ids = DB::table('member_blocks')->where('member_id', $memberId)->orderByDesc('created_at')->pluck('blocked_id')->map('intval')->all();
        $cards = MemberProfile::cards($ids);

        return array_values(array_map(static fn (int $id) => $cards[$id], array_filter($ids, static fn (int $id) => isset($cards[$id]))));
    }

    /** İki üyeden biri ötekini engellemiş mi (hangi yönde olursa olsun). */
    public static function between(int $a, int $b): bool
    {
        return DB::table('member_blocks')
            ->where(static fn ($q) => $q->where('member_id', $a)->where('blocked_id', $b))
            ->orWhere(static fn ($q) => $q->where('member_id', $b)->where('blocked_id', $a))
            ->exists();
    }

    /** Ben onu engelledim mi. */
    public static function blocked(int $memberId, int $other): bool
    {
        return DB::table('member_blocks')->where('member_id', $memberId)->where('blocked_id', $other)->exists();
    }

    private static function target(string $username): int
    {
        $id = (int) DB::table('members')->where('username', mb_strtolower(trim(ltrim($username, '@'))))->value('id');

        return $id > 0 ? $id : throw new DomainException('km_member_not_found', 'Üye bulunamadı.', 404);
    }
}
