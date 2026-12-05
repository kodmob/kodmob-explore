<?php

namespace Kodmob\Social;

use App\Core\Content\Locales;
use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kodmob\Members\Members;

/**
 * Sosyal uçları (araç `social`; oturum `km_member` çerezinde, bu yüzden /members altında). Okumak herkese açık;
 * oturum varsa "beğendim" ve "benim" işaretlenir. Yanıtlar saklanmaz (no-store).
 *
 *   GET    /members/social/posts?before=&member=&locale=   akış { items, more }
 *   POST   /members/social/posts        { body, images[] }  paylaş → { post }
 *   DELETE /members/social/posts/{id}                       kendi gönderisini sil
 *   POST   /members/social/posts/{id}/like                  beğen / geri al → { liked, likes }
 *   GET    /members/social/posts/{id}/comments              { items }
 *   POST   /members/social/posts/{id}/comments  { body }    yorum → { comment, comments }
 *   DELETE /members/social/comments/{id}                    yorumu sil (yazan ya da gönderinin sahibi)
 */
final class SocialController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $viewer = Members::current($request);

        return $this->noStore(Posts::feed($viewer ? (int) $viewer['id'] : null, max(0, (int) $request->query('before', 0)), (string) $request->query('member', ''), Locales::normalize((string) $request->query('locale', ''))));
    }

    public function store(Request $request): JsonResponse
    {
        $input = self::postSchema()->validate($this->input($request));

        return $this->noStore(['post' => Posts::create($this->member($request), (string) $input['body'], (array) $input['images'])], 201);
    }

    public static function postSchema(): Schema
    {
        return Schema::object([
            'body' => Field::string()->optional()->multiline()->max(Posts::MAX_LENGTH + 200)->default('')->describe('Düz metin, en çok 2000 karakter.'),
            'images' => Field::integers()->optional()->default([])->describe('Üyenin yüklediği görsellerin kimlikleri (POST /members/media), en çok 4.'),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        Posts::delete((int) $this->member($request)['id'], $id);

        return $this->noStore(['ok' => true]);
    }

    public function like(Request $request, int $id): JsonResponse
    {
        return $this->noStore(Posts::like($this->member($request), $id));
    }

    public function comments(Request $request, int $id): JsonResponse
    {
        $viewer = Members::current($request);

        return $this->noStore(['items' => Posts::comments($viewer ? (int) $viewer['id'] : null, $id)]);
    }

    public function comment(Request $request, int $id): JsonResponse
    {
        $input = self::commentSchema()->validate($this->input($request));

        return $this->noStore(Posts::comment($this->member($request), $id, (string) $input['body']), 201);
    }

    public static function commentSchema(): Schema
    {
        return Schema::object(['body' => Field::string('Yorumunuzu yazın.')->multiline()->max(Posts::COMMENT_LENGTH + 100)->describe('Düz metin, en çok 1000 karakter.')]);
    }

    public function deleteComment(Request $request, int $id): JsonResponse
    {
        Posts::deleteComment((int) $this->member($request)['id'], $id);

        return $this->noStore(['ok' => true]);
    }

    /** @return array<string,mixed> */
    private function member(Request $request): array
    {
        return Members::current($request) ?? throw new DomainException('km_member_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401);
    }
}
