<?php

namespace Kodmob\Members;

use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Üyenin güvenliği (mesajlar ve sosyal ortak; oturum `km_member` çerezinde):
 *
 *   GET    /members/blocks                     engellediklerim { items }
 *   POST   /members/blocks      { username }   engelle
 *   DELETE /members/blocks/{username}          engeli kaldır
 *   POST   /members/reports     { type, id | username, reason, note }   şikâyet (MemberReports; türler modüllerden)
 */
final class MemberSafetyController extends Controller
{
    public function blocks(Request $request): JsonResponse
    {
        return $this->noStore(['items' => MemberBlocks::list($this->member($request))]);
    }

    public function block(Request $request): JsonResponse
    {
        $input = self::blockSchema()->validate($this->input($request));
        MemberBlocks::block($this->member($request), (string) $input['username']);

        return $this->noStore(['ok' => true]);
    }

    public static function blockSchema(): Schema
    {
        return Schema::object(['username' => Field::string('Üyeyi seçin.')->max(40)->describe('Engellenecek üyenin kullanıcı adı.')]);
    }

    public function unblock(Request $request, string $username): JsonResponse
    {
        MemberBlocks::unblock($this->member($request), $username);

        return $this->noStore(['ok' => true]);
    }

    public function report(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $input = self::reportSchema()->validate($this->input($request));
        $id = (int) $input['id'];
        // Profil şikâyeti kullanıcı adıyla gelir (sayfada kimlik yok).
        if ($input['type'] === 'member' && $id === 0 && $input['username'] !== '') {
            $id = (int) DB::table('members')->where('username', mb_strtolower(ltrim((string) $input['username'], '@')))->value('id');
        }
        $report = MemberReports::create($member, (string) $input['type'], $id, (string) $input['reason'], (string) $input['note']);

        return $this->noStore(['id' => $report], 201);
    }

    public static function reportSchema(): Schema
    {
        return Schema::object([
            // Türler açık modüllere göre değişir (MemberReports::subject); geçerliliği serviste.
            'type' => Field::string('Bu içerik şikâyet edilemez.')->max(30)->pattern('/^[a-z_]+$/')->describe('Şikâyet edilen: message, member (sosyal açıkken post, comment).'),
            'id' => Field::integer()->optional()->min(0)->default(0)->describe('Şikâyet edilen kaydın kimliği.'),
            'username' => Field::string()->optional()->max(40)->default('')->describe('Profil şikâyetinde üyenin kullanıcı adı (id yerine).'),
            'reason' => Field::enum(static fn () => array_keys(MemberReports::REASONS), 'Bir neden seçin.')->describe('spam, abuse, inappropriate, other'),
            'note' => Field::string()->optional()->multiline()->cut(500)->default('')->describe('İsteğe bağlı açıklama.'),
        ]);
    }

    private function member(Request $request): int
    {
        return (int) (Members::current($request)['id'] ?? throw new DomainException('km_member_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401));
    }
}
