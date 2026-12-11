<?php

namespace Kodmob\Safety;

use App\Core\Content\MediaPayload;
use Illuminate\Support\Facades\DB;

/**
 * Kişinin kısa kartı (engellediklerim, şikâyetlerin listesi): kullanıcı adı, görünen adı, fotoğrafı. E-posta ve telefon
 * girmez. Kapalı ya da silinmiş hesap listede yoktur.
 */
final class People
{
    /**
     * @param  list<int>  $ids
     * @return array<int,array{id:int,username:string,name:string,avatar:?string,active:bool}>
     */
    public static function cards(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        $cards = [];
        foreach (DB::table('users')->whereIn('id', $ids)->get(['id', 'username', 'display_name', 'avatar_id', 'status']) as $row) {
            $avatar = $row->avatar_id ? MediaPayload::image((int) $row->avatar_id, 'thumbnail') : null;
            $cards[(int) $row->id] = [
                'id' => (int) $row->id,
                'username' => (string) $row->username,
                'name' => (string) ($row->display_name ?: $row->username),
                'avatar' => $avatar['src'] ?? null,
                'active' => (string) $row->status === 'active',
            ];
        }

        return $cards;
    }
}
