<?php

namespace Kodmob\Safety;

use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * Kişinin engelledikleri (mesajlar, sosyal; `safety_blocks`): engellenen ona yazamaz, gönderisine yorum yapamaz;
 * engelleyen de engellediğine yazamaz (önce kaldırır). Engellenen bunu öğrenmez: araç "yazamıyorsunuz" der, nedenini
 * söylemez. Araçlar `Blocks::between()` ile sorar (paket kapalıysa sormaz).
 */
final class Blocks
{
    /** Kullanıcı adıyla engeller; kendini ve olmayan kişiyi engelleyemez. Engellenenin kimliği. */
    public static function block(int $userId, string $username): int
    {
        $target = self::target($username);
        if ($target === $userId) {
            throw ValidationException::field('username', 'Kendinizi engelleyemezsiniz.');
        }
        if (! DB::table('safety_blocks')->where('user_id', $userId)->where('blocked_id', $target)->exists()) {
            DB::table('safety_blocks')->insert(['user_id' => $userId, 'blocked_id' => $target, 'created_at' => Clock::now()]);
        }

        return $target;
    }

    public static function unblock(int $userId, string $username): void
    {
        DB::table('safety_blocks')->where('user_id', $userId)->where('blocked_id', self::target($username))->delete();
    }

    /** @return list<array{username:string,name:string,avatar:?string,created_at:string}> engellediklerim, en yeni önce */
    public static function list(int $userId): array
    {
        $rows = DB::table('safety_blocks')->where('user_id', $userId)->orderByDesc('created_at')->get(['blocked_id', 'created_at']);
        $cards = People::cards($rows->pluck('blocked_id')->map('intval')->all());

        return array_values(array_filter($rows->map(static fn ($r) => isset($cards[(int) $r->blocked_id])
            ? $cards[(int) $r->blocked_id] + ['created_at' => Clock::atom((string) $r->created_at)]
            : null)->all()));
    }

    /** İki kişiden biri ötekini engellemiş mi (hangi yönde olursa olsun). */
    public static function between(int $a, int $b): bool
    {
        return DB::table('safety_blocks')
            ->where(static fn ($q) => $q->where('user_id', $a)->where('blocked_id', $b))
            ->orWhere(static fn ($q) => $q->where('user_id', $b)->where('blocked_id', $a))
            ->exists();
    }

    /** Ben onu engelledim mi. */
    public static function blocked(int $userId, int $other): bool
    {
        return DB::table('safety_blocks')->where('user_id', $userId)->where('blocked_id', $other)->exists();
    }

    private static function target(string $username): int
    {
        $id = (int) DB::table('users')->where('username', mb_strtolower(trim(ltrim(trim($username), '@'))))->value('id');

        return $id > 0 ? $id : throw new DomainException('km_user_not_found', 'Kişi bulunamadı.', 404);
    }
}
