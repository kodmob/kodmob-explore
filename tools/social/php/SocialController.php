<?php

namespace Kodmob\Social;

use App\Core\Content\Locales;
use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Http\CursorQuery;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\TokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Sosyal uçları (araç `social`; oturumu olan herkes, Üye de). Okumak herkese açık; oturum jetonu gelirse "beğendim" ve
 * "benim" işaretlenir, yanıtta okuyan (`viewer`). Yanıtlar saklanmaz (no-store).
 *
 *   GET    /social/posts?cursor=&user=&locale=   akış { items, next, viewer, safety } (imleçle; "Daha fazla" `next`)
 *   POST   /social/posts        { body, images[] }  paylaş → { post }
 *   POST   /social/images       file               gönderinin görseli → { image }
 *   DELETE /social/posts/{id}                       kendi gönderisini sil
 *   POST   /social/posts/{id}/like                  beğen / geri al → { liked, likes }
 *   GET    /social/posts/{id}/comments              { items, next } (en yeni 50, `next` öncekiler; dilim eskiden yeniye)
 *   POST   /social/posts/{id}/comments  { body }    yorum → { comment, comments }
 *   DELETE /social/comments/{id}                    yorumu sil (yazan ya da gönderinin sahibi)
 *
 * `viewer`: { username, name, avatar, verified } ya da null; `safety`: Engelleme ve şikâyet açık mı (şikâyet düğmesi).
 */
final class SocialController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $feed = Posts::feed($viewer ? (int) $viewer->id : null, CursorQuery::fromRequest($request, Posts::PAGE), (string) $request->query('user', ''),
            Locales::normalize((string) $request->query('locale', '')));

        return $this->noStore($feed + [
            'viewer' => $viewer ? [
                'username' => (string) $viewer->username, 'name' => (string) ($viewer->display_name ?: $viewer->username),
                'avatar' => Posts::cards([(int) $viewer->id])[(int) $viewer->id]['avatar'] ?? null,
                'verified' => $viewer->email_verified_at !== null || $viewer->phone_verified_at !== null,
            ] : null,
            'safety' => Posts::safety(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = self::postSchema()->validate($this->input($request));

        return $this->noStore(['post' => Posts::create($this->user($request), (string) $input['body'], (array) $input['images'])], 201);
    }

    public static function postSchema(): Schema
    {
        return Schema::object([
            'body' => Field::string()->optional()->multiline()->max(Posts::MAX_LENGTH + 200)->default('')->describe('Düz metin, en çok 2000 karakter.'),
            'images' => Field::integers()->optional()->default([])->describe('Kişinin yüklediği görsellerin kimlikleri (POST /social/images), en çok 4.'),
        ]);
    }

    public function upload(Request $request): JsonResponse
    {
        $file = $request->file('file');

        return $this->noStore(['image' => Posts::upload($this->user($request), $file instanceof UploadedFile ? $file : null)], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        Posts::delete((int) $this->user($request)->id, $id);

        return $this->noStore(['ok' => true]);
    }

    public function like(Request $request, int $id): JsonResponse
    {
        return $this->noStore(Posts::like($this->user($request), $id));
    }

    public function comments(Request $request, int $id): JsonResponse
    {
        $viewer = $this->viewer($request);

        return $this->noStore(Posts::comments($viewer ? (int) $viewer->id : null, $id, CursorQuery::fromRequest($request, 50)));
    }

    public function comment(Request $request, int $id): JsonResponse
    {
        $input = self::commentSchema()->validate($this->input($request));

        return $this->noStore(Posts::comment($this->user($request), $id, (string) $input['body']), 201);
    }

    public static function commentSchema(): Schema
    {
        return Schema::object(['body' => Field::string('Yorumunuzu yazın.')->multiline()->max(Posts::COMMENT_LENGTH + 100)->describe('Düz metin, en çok 1000 karakter.')]);
    }

    public function deleteComment(Request $request, int $id): JsonResponse
    {
        Posts::deleteComment((int) $this->user($request)->id, $id);

        return $this->noStore(['ok' => true]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new DomainException('km_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401);
    }

    /** Herkese açık okumada isteğe bağlı oturum: geçerli jeton varsa kişi, yoksa (ya da geçersizse) ziyaretçi. */
    private function viewer(Request $request): ?User
    {
        $token = $request->bearerToken();
        if (! $token) {
            return null;
        }
        try {
            [$user] = app(TokenService::class)->authenticate($token);
        } catch (DomainException) {
            return null;
        }

        return $user->status === User::ACTIVE ? $user : null;
    }
}
