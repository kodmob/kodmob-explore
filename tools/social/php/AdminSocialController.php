<?php

namespace Kodmob\Social;

use App\Core\Activity\Activity;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\ListQuery;
use App\Core\Http\Schema;
use Illuminate\Http\Request;

/**
 * Panel › İçerik › Gönderiler (`km_moderate_social`; Posts):
 *
 *   GET  /admin/social/posts               { items }  en yeni 500 (kaldırılanlar da; tablo bellekte süzer)
 *   POST /admin/social/posts/{id}  { status: publish | removed }   kaldır / geri al
 */
final class AdminSocialController extends Controller
{
    public function index(Request $request): array
    {
        return Posts::adminPage(ListQuery::fromRequest($request))->toArray();
    }

    public function update(Request $request, int $id): array
    {
        $status = (string) self::statusSchema()->validate($this->input($request))['status'];
        Posts::setStatus($id, $status);
        Activity::subject('social_post', $id, '#'.$id);
        Activity::with(['status' => $status]);

        return ['ok' => true, 'status' => $status];
    }

    public static function statusSchema(): Schema
    {
        return Schema::object(['status' => Field::enum(static fn () => ['publish', 'removed'], 'Geçersiz durum.')->describe('publish: yayında, removed: kaldırıldı')]);
    }
}
