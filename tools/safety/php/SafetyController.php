<?php

namespace Kodmob\Safety;

use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use App\Modules\Auth\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Kişinin engeli ve şikâyeti (oturumu olan herkes, Üye de):
 *
 *   GET    /blocks                     engellediklerim { items }
 *   POST   /blocks      { username }   engelle
 *   DELETE /blocks/{username}          engeli kaldır
 *   POST   /reports     { type, id | username, reason, note }   şikâyet (türler açık araçlardan; Reports::subject)
 */
final class SafetyController extends Controller
{
    public function blocks(Request $request): JsonResponse
    {
        return $this->noStore(['items' => Blocks::list((int) $this->user($request)->id)]);
    }

    public function block(Request $request): JsonResponse
    {
        $input = self::blockSchema()->validate($this->input($request));
        Blocks::block((int) $this->user($request)->id, (string) $input['username']);

        return $this->noStore(['items' => Blocks::list((int) $this->user($request)->id)]);
    }

    public static function blockSchema(): Schema
    {
        return Schema::object(['username' => Field::string('Kişinin kullanıcı adını yazın.')->max(40)->describe('Engellenecek kişinin kullanıcı adı (@ ile ya da @ olmadan).')]);
    }

    public function unblock(Request $request, string $username): JsonResponse
    {
        Blocks::unblock((int) $this->user($request)->id, $username);

        return $this->noStore(['items' => Blocks::list((int) $this->user($request)->id)]);
    }

    public function report(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $input = self::reportSchema()->validate($this->input($request));
        $id = (int) $input['id'];
        // Profil şikâyeti kullanıcı adıyla gelir (sayfada kimlik yok).
        if ($input['type'] === 'user' && $id === 0 && $input['username'] !== '') {
            $id = (int) DB::table('users')->where('username', mb_strtolower(ltrim(trim((string) $input['username']), '@')))->value('id');
        }
        $report = Reports::create((int) $user->id, (string) $input['type'], $id, (string) $input['reason'], (string) $input['note']);

        return $this->noStore(['id' => $report], 201);
    }

    public static function reportSchema(): Schema
    {
        return Schema::object([
            // Türler açık araçlara göre değişir (Reports::subject); geçerliliği serviste.
            'type' => Field::string('Bu içerik şikâyet edilemez.')->max(30)->pattern('/^[a-z_]+$/')->describe('Şikâyet edilen: user (profil); araçlar açıkken message, post, comment.'),
            'id' => Field::integer()->optional()->min(0)->default(0)->describe('Şikâyet edilen kaydın kimliği.'),
            'username' => Field::string()->optional()->max(40)->default('')->describe('Profil şikâyetinde kişinin kullanıcı adı (id yerine).'),
            'reason' => Field::enum(static fn () => array_keys(Reports::REASONS), 'Bir neden seçin.')->describe('spam, abuse, inappropriate, other'),
            'note' => Field::string()->optional()->multiline()->cut(500)->default('')->describe('İsteğe bağlı açıklama.'),
        ]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new DomainException('km_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401);
    }
}
