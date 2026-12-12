<?php

namespace Kodmob\Messages;

use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Http\CursorQuery;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use App\Modules\Auth\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Kişiler arası mesajlar (araç `messages`; oturumu olan herkes, Üye de). Yanıtlar saklanmaz (no-store).
 *
 *   GET    /messages                   konuşmalarım { items, next, unread, safety } (imleçle; "Daha fazla" `?cursor=<next>`)
 *   GET    /messages/unread            { unread } okunmamışı olan konuşma sayısı
 *   POST   /messages        { to, body }   kullanıcı adına yaz (konuşma yoksa açılır) → { conversation, message }
 *   GET    /messages/{id}?before=&after=   { conversation, messages, more } (açık konuşma yoklaması `after` ile)
 *   POST   /messages/{id}   { body }   konuşmaya yaz → { message }
 *   DELETE /messages/{id}              sohbeti sil (yalnızca kendi görünümünden)
 *
 * `safety`: Engelleme ve şikâyet paketi açık mı (app'te engel ve şikâyet düğmeleri; uçları `/blocks`, `/reports`).
 */
final class MessagesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $id = (int) $this->user($request)->id;

        return $this->noStore(Conversations::list($id, CursorQuery::fromRequest($request, 30)) + ['unread' => Conversations::unreadCount($id), 'safety' => Conversations::safety()]);
    }

    public function unread(Request $request): JsonResponse
    {
        return $this->noStore(['unread' => Conversations::unreadCount((int) $this->user($request)->id)]);
    }

    public function start(Request $request): JsonResponse
    {
        $input = self::startSchema()->validate($this->input($request));

        return $this->noStore(Conversations::startWith($this->user($request), (string) $input['to'], (string) $input['body']), 201);
    }

    public static function startSchema(): Schema
    {
        return Schema::object([
            'to' => Field::string('Kime yazacağınızı seçin.')->max(41)->describe('Alıcının kullanıcı adı (@ ile ya da @ olmadan).'),
            'body' => self::bodyField(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->noStore(Conversations::show((int) $this->user($request)->id, $id, max(0, (int) $request->query('before', 0)), max(0, (int) $request->query('after', 0))));
    }

    public function send(Request $request, int $id): JsonResponse
    {
        $input = self::sendSchema()->validate($this->input($request));

        return $this->noStore(['message' => Conversations::send($this->user($request), $id, (string) $input['body'])], 201);
    }

    public static function sendSchema(): Schema
    {
        return Schema::object(['body' => self::bodyField()]);
    }

    public function clear(Request $request, int $id): JsonResponse
    {
        Conversations::clear((int) $this->user($request)->id, $id);

        return $this->noStore(['ok' => true]);
    }

    private static function bodyField(): Field
    {
        // Uzunluk ve temizlik serviste (Conversations::guard; satır sonları kalır).
        return Field::string('Mesajınızı yazın.')->multiline()->max(Conversations::MAX_LENGTH + 200)->describe('Düz metin, en çok 2000 karakter.');
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new DomainException('km_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401);
    }
}
