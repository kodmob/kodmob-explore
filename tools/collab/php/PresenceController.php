<?php

namespace Kodmob\Collab;

use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Kim burada (Kodmob\Collab\Presence; modül kapalıyken uçlar yok).
 *
 *   POST /presence        { room, tab, field? } → { others: [{ id, name, field, since }], interval, topic }
 *   POST /presence/leave  { room, tab }          → 204
 */
final class PresenceController extends Controller
{
    public function beat(Request $request): array
    {
        $body = self::schema()->validate($this->input($request));

        return Presence::beat($request->user(), $body['room'], $body['tab'], (string) $body['field']);
    }

    public function leave(Request $request): Response
    {
        $body = self::schema()->validate($this->input($request));
        Presence::leave($request->user(), $body['room'], $body['tab']);

        return $this->noContent();
    }

    public static function schema(): Schema
    {
        return Schema::object([
            'room' => Field::string('Oda adı geçersiz.')->pattern('/^[a-z0-9:_.-]{1,120}$/i')->describe('Panel adresinin anahtarı (ör. editor:projects:12).'),
            'tab' => Field::string('Sekme kimliği geçersiz.')->pattern('/^[a-z0-9]{4,24}$/i')->describe('Tarayıcı sekmesinin rastgele kimliği (aynı kişinin sekmeleri ayrı).'),
            'field' => Field::string()->optional()->max(80)->default('')->describe('Odaklanılan alanın kimliği (düzenleyicide); yoksa boş.'),
        ]);
    }
}
