<?php

namespace Kodmob\Messages;

use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kodmob\Members\Members;

/**
 * Üyeler arası mesajlar (araç `messages`; oturum `km_member` çerezinde). Yanıtlar saklanmaz (no-store).
 *
 *   GET    /members/messages                   konuşmalarım { items, unread }
 *   GET    /members/messages/unread            { unread } okunmamışı olan konuşma sayısı (yoklama, 60 sn)
 *   POST   /members/messages        { to, body }   kullanıcı adına yaz (konuşma yoksa açılır) → { conversation, message }
 *   GET    /members/messages/{id}?before=&after=   { conversation, messages, more } (açık konuşma yoklaması `after` ile)
 *   POST   /members/messages/{id}   { body }   konuşmaya yaz → { message }
 *   DELETE /members/messages/{id}              sohbeti sil (yalnızca kendi görünümünden)
 */
final class MessagesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $id = $this->member($request);

        return $this->noStore(['items' => Conversations::list($id), 'unread' => Conversations::unreadCount($id)]);
    }

    public function unread(Request $request): JsonResponse
    {
        return $this->noStore(['unread' => Conversations::unreadCount($this->member($request))]);
    }

    public function start(Request $request): JsonResponse
    {
        $member = $this->current($request);
        $input = self::startSchema()->validate($this->input($request));

        return $this->noStore(Conversations::startWith($member, (string) $input['to'], (string) $input['body']), 201);
    }

    public static function startSchema(): Schema
    {
        return Schema::object([
            'to' => Field::string('Kime yazacağınızı seçin.')->max(40)->describe('Alıcının kullanıcı adı (@ olmadan da olur).'),
            'body' => self::bodyField(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->noStore(Conversations::show($this->member($request), $id, max(0, (int) $request->query('before', 0)), max(0, (int) $request->query('after', 0))));
    }

    public function send(Request $request, int $id): JsonResponse
    {
        $member = $this->current($request);
        $input = self::sendSchema()->validate($this->input($request));

        return $this->noStore(['message' => Conversations::send($member, $id, (string) $input['body'])], 201);
    }

    public static function sendSchema(): Schema
    {
        return Schema::object(['body' => self::bodyField()]);
    }

    public function clear(Request $request, int $id): JsonResponse
    {
        Conversations::clear($this->member($request), $id);

        return $this->noStore(['ok' => true]);
    }

    private static function bodyField(): Field
    {
        // Uzunluk ve temizlik serviste (Conversations::guard; satır sonları kalır).
        return Field::string('Mesajınızı yazın.')->multiline()->max(Conversations::MAX_LENGTH + 200)->describe('Düz metin, en çok 2000 karakter.');
    }

    /** @return array<string,mixed> oturumdaki üye; yoksa 401 */
    private function current(Request $request): array
    {
        return Members::current($request) ?? throw new DomainException('km_member_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401);
    }

    private function member(Request $request): int
    {
        return (int) $this->current($request)['id'];
    }
}
